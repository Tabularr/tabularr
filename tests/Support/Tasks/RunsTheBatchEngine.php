<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\WorkerBatchProgressListenerFactory;
use DI\Container;
use DI\ContainerBuilder;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Library\LiveFileCounts;

/**
 * Runs a task through the batch engine over the application's container, a migrated database, and real
 * files in a library of one folder, as a worker runs a job.
 */
trait RunsTheBatchEngine
{
    use CreatesTemporaryDirectories;

    private const int JOB = 7;

    private string $root = '';
    private string $shows = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private SpyLogger $logger;
    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->openLibrary();
        putenv('TASK_ID=batch-engine-test');
        putenv('TASK_JOB_ID=' . self::JOB);
    }

    protected function tearDown(): void
    {
        LiveFileCounts::assertKeptWhereCounted($this->db);
        $this->container = null;
        $this->db?->close();
        $this->db = null;
        putenv('TASK_ID');
        putenv('TASK_JOB_ID');
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /** @param list<string> $files */
    private function library(array $files): void
    {
        foreach ($files as $file) {
            $this->write($file);
        }
        $this->scan();
        $this->db()->exec("INSERT INTO jobs (id, task_key, status, worker_pid, started_at) VALUES (" . self::JOB . ", 'moved-files-test', 'running', " . getmypid() . ', CURRENT_TIMESTAMP)');
    }

    private function write(string $file): void
    {
        $path = $this->shows . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, random_bytes(70_000));
        touch($path, time() - 86400);
    }

    /** @param array<string, mixed> $options */
    private function runTask(AbstractBatchProcessor $task, array $options = []): void
    {
        $runOptions = $this->service(Config::class)->runOptions();
        $runOptions->beginRun($options + ['run_all' => !isset($options['directories']), 'check_file_use' => false, 'ask_connections_to_rescan' => false]);
        $listener = $this->service(WorkerBatchProgressListenerFactory::class)->create(self::createStub(TaskProgressReporter::class), self::JOB, 'moved-files-test', null);
        ob_start();
        try {
            $this->service(BatchProcessorFactory::class)->create($task, $listener)->run(self::JOB);
        } finally {
            ob_end_clean();
        }
    }

    private function scan(): void
    {
        $runOptions = $this->service(Config::class)->runOptions();
        $before = clone $runOptions;
        $runOptions->beginRun(['run_all' => true, 'directories' => [], 'files' => []]);
        $result = $this->service(LibraryScanner::class)->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach ((new \ReflectionClass($before))->getProperties() as $property) {
            if (!$property->isReadOnly() && !$property->isStatic()) {
                $property->setValue($runOptions, $property->getValue($before));
            }
        }
    }

    private function idOf(string $file): int
    {
        return (int) $this->db()->querySingle("SELECT id FROM media_files WHERE deleted_at IS NULL AND file_path = '" . $this->shows . '/' . $file . "'");
    }

    /** @return array<string, string> What the run's list says of each file, by its path below the library. */
    private function listed(): array
    {
        $rows = $this->db()->query('SELECT COALESCE(mf.file_path, jf.file_path) AS path, l.state AS state, r.summary AS reason, jf.report_json AS report
            FROM runtime.job_listed_files l LEFT JOIN media_files mf ON mf.id = l.media_file_id LEFT JOIN runtime.job_files jf ON jf.id = l.job_file_id
            LEFT JOIN runtime.job_file_reasons r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
            WHERE l.job_id = ' . self::JOB . ' ORDER BY l.seq');
        self::assertNotFalse($rows);
        $listed = [];
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $report = Json::decodeObjectOrEmpty(RowCast::string($row['report'] ?? null));
            $state = JobFileState::from(RowCast::int($row['state'] ?? null));
            $reason = RowCast::string($row['reason'] ?? null);
            $path = substr(RowCast::string($row['path'] ?? null), strlen($this->shows) + 1);
            self::assertArrayNotHasKey($path, $listed, 'The run lists each file once.');
            $listed[$path] = match ($state) {
                JobFileState::Skipped, JobFileState::Unchanged => $reason !== '' ? $reason : RowCast::string($report['summary'] ?? null),
                JobFileState::Queued                           => 'not reached',
                default                                        => 'done',
            };
        }

        return $listed;
    }

    private function reports(): string
    {
        $reports = [];
        $rows = $this->db()->query('SELECT report_json FROM runtime.job_files WHERE job_id = ' . self::JOB);
        while ($rows !== false && is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $reports[] = RowCast::string($row['report_json'] ?? null);
        }

        return implode("\n", $reports);
    }

    private function db(): SqliteConnection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        self::assertNotNull($this->container);
        $service = $this->container->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('batch-engine'));
        $this->shows = $this->root . '/Shows';
        mkdir($this->shows);
        mkdir($this->root . '/trash');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0, 'library_read_only' => false],
            'libraries'      => [],
            'connections'    => [],
        ], JSON_THROW_ON_ERROR) . "\n");
        $this->logger = new SpyLogger();
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, $this->logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            $this->logger,
            new RuntimeDatabase($this->logger, $this->root),
            new CacheSchema($this->logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'library', 'Library')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->shows . "', 'series', 1)");
        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_merge(
            Definitions\BackupDefinitions::definitions(),
            Definitions\ConnectionsDefinitions::definitions(),
            Definitions\CoreDefinitions::definitions(),
            Definitions\MediaInfoDefinitions::definitions(),
            Definitions\LibraryDefinitions::definitions(),
            Definitions\MediaServerDefinitions::definitions(),
            Definitions\MetadataProviderDefinitions::definitions(),
            Definitions\MediaProcessingDefinitions::definitions(),
            Definitions\RealtimeDefinitions::definitions(),
            Definitions\TasksDefinitions::definitions(),
            Definitions\UpdatesDefinitions::definitions(),
            Definitions\WebDefinitions::definitions(),
            Definitions\MediaManagerDefinitions::definitions(),
        ));
        $builder->addDefinitions([
            MainDatabase::class       => $main,
            Config::class             => new Config([], $this->root . '/config.json'),
            LoggerInterface::class    => $this->logger,
            RuntimeDatabase::class    => new RuntimeDatabase($this->logger, $this->root),
            CacheSchema::class        => new CacheSchema($this->logger),
            LibraryRegistry::class    => FixedLibraryRegistry::withPaths([new LibraryPath($this->shows, 'series', 1, null, false)]),
            ConnectionRegistry::class => StubConnectionRegistry::empty(),
        ]);
        $this->container = $builder->build();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Batch\Processors;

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
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Scanner\LibraryScanner;
use App\Library\Services\ProcessedFileLineageService;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\WorkerBatchProgressListenerFactory;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A run lists its files when it starts, and a file can move before the run reaches it. The run then
 * finds it by its ID in the library and works on it where it is, and leaves out a file that is none
 * of its files any more, with a reason that says where it went. See docs/TASK_ENGINE.md "A file that
 * moves before the run reaches it".
 *
 * Each test runs the batch engine over the application's container, a migrated database, and real
 * files, and moves files while the run works on another one, as a second run or Sonarr does.
 */
final class MovedFilesOfARunTest extends TestCase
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
        putenv('TASK_ID=moved-files-test');
        putenv('TASK_JOB_ID=' . self::JOB);
    }

    protected function tearDown(): void
    {
        $this->container = null;
        $this->db?->close();
        $this->db = null;
        putenv('TASK_ID');
        putenv('TASK_JOB_ID');
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /**
     * The rename of a title folder moves the rows of its files in place. The run worked on the
     * first file before it and finds the others at the new folder, in a batch of one and in a
     * batch of the whole title, in a real run and in a dry run.
     */
    #[TestWith([BatchMode::SINGLE, false])]
    #[TestWith([BatchMode::SINGLE, true])]
    #[TestWith([BatchMode::TITLE, false])]
    #[TestWith([BatchMode::TITLE, true])]
    #[TestWith([BatchMode::SEASON, false])]
    #[TestWith([BatchMode::ALL, false])]
    public function testFilesWhoseTitleFolderWasRenamedAreWorkedOnAtTheNewFolder(string $mode, bool $dryRun): void
    {
        $this->library(['Show (2020)/Season 01/Show - S01E01.mkv', 'Show (2020)/Season 01/Show - S01E02.mkv', 'Show (2020)/Season 01/Show - S01E03.mkv']);
        $task = $this->task(function (string $path): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                $this->renameFolder('Show (2020)', 'Show (2020) {tvdb-5}');
            }
        });

        $this->runTask($task, ['batch_mode' => $mode, 'dry_run' => $dryRun]);

        self::assertSame(
            ['Show (2020)/Season 01/Show - S01E01.mkv', 'Show (2020) {tvdb-5}/Season 01/Show - S01E02.mkv', 'Show (2020) {tvdb-5}/Season 01/Show - S01E03.mkv'],
            $task->worked,
        );
        self::assertSame([
            'Show (2020) {tvdb-5}/Season 01/Show - S01E01.mkv' => 'done',
            'Show (2020) {tvdb-5}/Season 01/Show - S01E02.mkv' => 'done',
            'Show (2020) {tvdb-5}/Season 01/Show - S01E03.mkv' => 'done',
        ], $this->listed());
    }

    /** A rename of one file makes a new row for it, and the run's list shows the file there, once. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testARenamedFileIsWorkedOnUnderItsNewName(bool $withEvent): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = $this->task(fn(string $path) => str_ends_with($path, 'S01E01.mkv') ? $this->renameFile('Show (2020)/S01E02.mkv', 'Show (2020)/Show - S01E02.mkv', $withEvent) : null);

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv', 'Show (2020)/Show - S01E02.mkv'], $task->worked);
        self::assertSame(['Show (2020)/S01E01.mkv' => 'done', 'Show (2020)/Show - S01E02.mkv' => 'done'], $this->listed());
    }

    /** Sonarr renamed the folder, and a scan has seen it. */
    public function testAFolderSonarrRenamedIsFollowedOnceAScanKnowsIt(): void
    {
        $this->library(['Show (2020)/Season 01/Show - S01E01.mkv', 'Show (2020)/Season 01/Show - S01E02.mkv']);
        $task = $this->task(function (string $path): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                rename($this->shows . '/Show (2020)', $this->shows . '/Show [tvdb-5]');
                $this->scan();
            }
        });

        $this->runTask($task);

        self::assertSame(['Show (2020)/Season 01/Show - S01E01.mkv', 'Show [tvdb-5]/Season 01/Show - S01E02.mkv'], $task->worked);
        self::assertSame('done', $this->listed()['Show [tvdb-5]/Season 01/Show - S01E02.mkv'] ?? null);
    }

    /** The file is there when the run looks at it and gone when the run has its claim. */
    public function testAFileThatMovesWhileTheRunWaitsForItsClaimIsWorkedOnAtItsNewPlace(): void
    {
        $this->library(['Show (2020)/S01E01.mkv']);
        $task = $this->task(function (string $path): void {
            if (str_starts_with($path, 'Show (2020)/')) {
                $this->renameFolder('Show (2020)', 'Show');
            }
        }, beforeClaim: true);

        $this->runTask($task);

        self::assertSame(['Show/S01E01.mkv'], $task->worked);
        self::assertSame(['Show/S01E01.mkv' => 'done'], $this->listed());
        self::assertSame(0, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.job_listed_files WHERE state = 1'), 'No claim is left behind.');
    }

    /** A file that something renames each time the run looks at it ends as gone rather than never. */
    public function testAFileThatIsRenamedForEverIsLeft(): void
    {
        $this->library(['Show 0/S01E01.mkv']);
        $turn = 0;
        $task = $this->task(function () use (&$turn): void {
            $this->renameFolder('Show ' . $turn, 'Show ' . ++$turn);
        }, beforeClaim: true);

        $this->runTask($task);

        self::assertSame([], $task->worked);
        self::assertSame([FileReport::REASON_GONE_BEFORE_CHANGE], array_values($this->listed()));
    }

    /** The run's list holds the file's new version too, so the old entry is left out. */
    public function testAFileWhoseNewVersionTheRunListsIsWorkedOnOnce(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02 new.mkv', 'Show (2020)/S01E02.mkv']);
        $old = $this->idOf('Show (2020)/S01E02.mkv');
        $new = $this->idOf('Show (2020)/S01E02 new.mkv');
        $task = $this->task(function (string $path) use ($old, $new): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                unlink($this->shows . '/Show (2020)/S01E02.mkv');
                $this->db()->exec("UPDATE media_files SET deleted_at = CURRENT_TIMESTAMP, deleted_reason = 'processed' WHERE id = $old");
                self::assertTrue($this->service(MediaFileEventRepository::class)->record($old, $new, null, 'other', 'changed')->isSuccess());
            }
        });

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02 new.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_LISTED_ALREADY, $this->listed()['Show (2020)/S01E02.mkv']);
    }

    /** Two files of the list became one, as a join outside this run makes them, and it is worked on once. */
    public function testTwoFilesThatBecameOneAreWorkedOnOnce(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv', 'Show (2020)/S01E03.mkv']);
        $task = $this->task(function (string $path): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                $this->renameFile('Show (2020)/S01E02.mkv', 'Show (2020)/both.mkv', true);
                unlink($this->shows . '/Show (2020)/S01E03.mkv');
                $third = $this->idOf('Show (2020)/S01E03.mkv');
                $this->db()->exec("UPDATE media_files SET deleted_at = CURRENT_TIMESTAMP, deleted_reason = 'processed' WHERE id = $third");
                self::assertTrue($this->service(MediaFileEventRepository::class)->record($third, $this->idOf('Show (2020)/both.mkv'), null, 'other', 'changed')->isSuccess());
            }
        });

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv', 'Show (2020)/both.mkv'], $task->worked);
    }

    /** A file in the trash is no file to work on, though another version of its episode is there. */
    public function testAFileThatWentToTheTrashIsLeftOut(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = $this->task(function (string $path): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                unlink($this->shows . '/Show (2020)/S01E02.mkv');
                $this->db()->exec("UPDATE media_files SET deleted_at = CURRENT_TIMESTAMP, deleted_reason = 'trashed' WHERE file_path LIKE '%S01E02.mkv'");
                $this->write('Show (2020)/S01E02 other.mkv');
                $this->scan();
            }
        });

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_IN_TRASH, $this->listed()['Show (2020)/S01E02.mkv']);
    }

    /** A run on one folder does not go after a file that was moved out of it. */
    public function testAFileMovedOutOfTheRunsFolderIsLeftOutWithItsNewPlace(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv', 'Other (2021)/S01E01.mkv']);
        $task = $this->task(fn(string $path) => str_ends_with($path, 'S01E01.mkv') ? $this->renameFile('Show (2020)/S01E02.mkv', 'Other (2021)/S01E02.mkv', true) : null);

        $this->runTask($task, ['directories' => [$this->shows . '/Show (2020)']]);

        self::assertSame(['Show (2020)/S01E01.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_LEFT_FOLDERS, $this->listed()['Show (2020)/S01E02.mkv']);
        self::assertStringContainsString('The file is now at ' . $this->shows . '/Other (2021)/S01E02.mkv.', $this->reports());
    }

    /** The folder a run was given is the same folder when something renames it where it is. */
    public function testARunOnATitleFolderFollowsTheFolderItself(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = $this->task(fn(string $path) => $path === 'Show (2020)/S01E01.mkv' ? $this->renameFolder('Show (2020)', 'Show [2020]') : null);

        $this->runTask($task, ['directories' => [$this->shows . '/Show (2020)']]);

        self::assertSame(['Show (2020)/S01E01.mkv', 'Show [2020]/S01E02.mkv'], $task->worked);
    }

    /** A conversion by another run made a file this task does not take. */
    public function testAFileThatBecameAnotherKindIsLeftOut(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = $this->task(fn(string $path) => str_ends_with($path, 'S01E01.mkv') ? $this->renameFile('Show (2020)/S01E02.mkv', 'Show (2020)/S01E02.mp4', true) : null);

        $this->runTask($task, ['include_extensions' => ['mkv']]);

        self::assertSame(['Show (2020)/S01E01.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_OTHER_KIND, $this->listed()['Show (2020)/S01E02.mkv']);
    }

    /** A file that is gone, with no record of where it went, reads as it always did. */
    public function testAFileThatIsReallyGoneReadsAsNotFound(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = $this->task(fn(string $path) => str_ends_with($path, 'S01E01.mkv') ? unlink($this->shows . '/Show (2020)/S01E02.mkv') : null);

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_NOT_FOUND, $this->listed()['Show (2020)/S01E02.mkv']);
    }

    /** A task that takes files out of the library leaves the file that replaced the one it was given. */
    public function testATaskThatRemovesFilesLeavesANewVersionAlone(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = new RemovingMovedFilesTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), $this->shows, function (string $path): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                unlink($this->shows . '/Show (2020)/S01E02.mkv');
                $this->write('Show (2020)/S01E02 2160p.mkv');
                $this->scan();
            }
        });

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_REPLACED, $this->listed()['Show (2020)/S01E02.mkv']);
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

    /** @param \Closure(string): mixed $onFile */
    private function task(\Closure $onFile, bool $beforeClaim = false): MovedFilesTask
    {
        return new MovedFilesTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), $this->shows, $onFile, $beforeClaim);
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

    /** Renames a title folder as a task of Tabularr does, which moves the stored paths in place. */
    private function renameFolder(string $from, string $to): void
    {
        self::assertTrue(rename($this->shows . '/' . $from, $this->shows . '/' . $to));
        $move = MediaLocationMove::fromInput($this->shows . '/' . $from, $this->shows . '/' . $to)->getValue();
        self::assertInstanceOf(MediaLocationMove::class, $move);
        $written = $this->service(MediaWriteTransaction::class)->run(fn(): Result => $this->service(MediaLocationMoveRepository::class)->rewrite($move));
        self::assertTrue($written instanceof Result && $written->isSuccess());
    }

    /** Renames one file as a task of Tabularr does, which ends its row and makes a new one. */
    private function renameFile(string $from, string $to, bool $withEvent): void
    {
        $old = $this->idOf($from);
        self::assertTrue(rename($this->shows . '/' . $from, $this->shows . '/' . $to));
        $moved = $this->service(ProcessedFileLineageService::class)->recordFileMoved($old, $this->shows . '/' . $to);
        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        if ($withEvent) {
            self::assertTrue($this->service(MediaFileEventRepository::class)->record($old, $this->idOf($to), null, 'other', 'changed')->isSuccess());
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
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('moved-files'));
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

/** A task that claims each file and then says it changed it, with a hook for what happens meanwhile. */
#[Task(key: 'moved-files-test', label: 'Test Task', writesFiles: true)]
class MovedFilesTask extends AbstractBatchProcessor
{
    /** @var list<string> The files it worked on, below the library. */
    public array $worked = [];

    /** @param \Closure(string): mixed $onFile */
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly string $shows,
        private readonly \Closure $onFile,
        private readonly bool $beforeClaim = false,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = substr($taskRunFile->getRealPath(), strlen($this->shows) + 1);
        if ($this->beforeClaim) {
            ($this->onFile)($path);
        }
        if ($this->runOptions->isDryRun()) {
            $this->worked[] = $path;
            ($this->onFile)($path);

            return Result::successWithObject(ProcessOutcome::wouldChange()->withReport(FileReport::summary('Would change')));
        }
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $this->worked[] = $path;
        if (!$this->beforeClaim) {
            ($this->onFile)($path);
        }

        return Result::successWithObject((new ProcessOutcomeBuilder())->recordMetadataChange(MetadataChangeFact::titleFolderRenamed('test'))->report(FileReport::summary('Changed'))->build());
    }
}

/** The same task as one that takes its files out of the library. */
#[Task(key: 'moved-files-test', label: 'Test Task', writesFiles: true, removesFiles: true)]
final class RemovingMovedFilesTask extends MovedFilesTask {}

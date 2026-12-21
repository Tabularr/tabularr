<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Services;

use App\Config\AppDataRoot;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Two processes that start together on a new database, as the web workers, the background runner,
 * and a command-line run of one start do, import the copy of the libraries and the connections
 * once: one imports it, and the other waits for it and then finds the libraries there.
 *
 * Each process is a child that asks LibrariesAndConnectionsStart to import the copy at the same
 * moment, while this test holds the database's write lock, so both have read that the database is
 * empty before either can write. The test lets the database go after both had time to reach the
 * import.
 */
final class NewDatabaseImportsTheCopyOnceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** How long the test holds the database's write lock once both children were told to go. */
    private const int HOLD_MICROSECONDS = 1_500_000;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('new-database-import-once'));
        foreach (['databases', 'trash', 'Movies', 'Shows'] as $folder) {
            mkdir($this->root . '/' . $folder);
        }
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 5,
            'global_config'  => ['db_dir' => $this->root . '/databases', 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
        ], JSON_THROW_ON_ERROR) . "\n");
        file_put_contents($this->root . '/' . LibrariesAndConnectionsCopy::FILE_NAME, json_encode([
            'format'      => LibrariesAndConnectionsCopy::FORMAT,
            'connections' => [
                'radarr' => ['name' => 'Radarr', 'type' => 'radarr', 'enabled' => true, 'address' => '127.0.0.1', 'port' => 9, 'api_key' => 'test-key'],
                'plex'   => ['name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => '127.0.0.1', 'port' => 9, 'api_key' => 'test-key'],
            ],
            'libraries'   => [
                ['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => $this->root . '/Movies', 'media_type' => 'movie']]],
                ['id' => 'shows', 'name' => 'Shows', 'paths' => [['path' => $this->root . '/Shows', 'media_type' => 'series']]],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->migrate();
    }

    public function testOneOfTwoProcessesImportsTheCopyAndTheOtherFindsTheLibraries(): void
    {
        $children = [$this->startChild('first'), $this->startChild('second')];
        $waitUntil = microtime(true) + 60;
        while ((!is_file($this->root . '/ready-first') || !is_file($this->root . '/ready-second')) && microtime(true) < $waitUntil) {
            usleep(10_000);
        }
        self::assertFileExists($this->root . '/ready-first');
        self::assertFileExists($this->root . '/ready-second');

        $holder = new SqliteConnection($this->databasePath());
        (new SqliteConnectionFactory())->configure($holder, self::createStub(LoggerInterface::class));
        self::assertTrue($holder->exec('BEGIN IMMEDIATE'), $holder->lastErrorMsg());
        touch($this->root . '/go');
        usleep(self::HOLD_MICROSECONDS);
        self::assertTrue($holder->exec('ROLLBACK'), $holder->lastErrorMsg());
        $holder->close();

        $answers = array_map($this->awaitChild(...), $children);

        self::assertSame(1, count(array_filter($answers, static fn(array $answer): bool => $answer['imported'])), 'how many processes imported the copy: ' . json_encode($answers));
        self::assertSame(['movies', 'shows'], $this->column('SELECT config_key FROM libraries WHERE deleted_at IS NULL ORDER BY config_key'));
        self::assertSame(['plex', 'radarr'], $this->column('SELECT config_key FROM connections WHERE deleted_at IS NULL ORDER BY config_key'));
        $copy = json_decode((string) file_get_contents($this->root . '/' . LibrariesAndConnectionsCopy::FILE_NAME), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($copy);
        self::assertIsArray($copy['libraries'] ?? null);
        self::assertSame(['movies', 'shows'], array_column($copy['libraries'], 'id'));
    }

    /** Builds the new database at the current schema, as the first process of a start does. */
    private function migrate(): void
    {
        $logger = new SpyLogger();
        $db = new SqliteConnection($this->databasePath());
        (new SqliteConnectionFactory())->configure($db, self::createStub(LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $main->method('getDatabasePath')->willReturn($this->databasePath());
        $runtime = new RuntimeDatabase($logger, $this->root . '/databases');
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            $logger,
            $runtime,
            new CacheSchema($logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $db->close();
        unset($runtime);
        gc_collect_cycles();
    }

    /** @return array{resource, array<int, resource>} */
    private function startChild(string $name): array
    {
        $environment = ProcessEnvironment::forChild([AppDataRoot::ENV_VAR => $this->root, MainDatabase::PATH_ENVIRONMENT_VARIABLE => $this->databasePath()]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/Support/Library/new-database-import-child.php', $name],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        fclose($pipes[0]);

        return [$process, $pipes];
    }

    /**
     * @param array{resource, array<int, resource>} $child
     * @return array{imported: bool, message: string}
     */
    private function awaitChild(array $child): array
    {
        [$process, $pipes] = $child;
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        self::assertSame(0, $code, $output . $errors);
        $answer = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer, $output . $errors);
        self::assertIsBool($answer['imported'] ?? null);
        self::assertIsString($answer['message'] ?? null);

        return ['imported' => $answer['imported'], 'message' => $answer['message']];
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $db = new SqliteConnection($this->databasePath(), SQLITE3_OPEN_READONLY);
        $result = $db->query($sql);
        self::assertNotFalse($result);
        $values = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = RowCast::string($row[0]);
        }
        $result->finalize();
        $db->close();

        return $values;
    }

    private function databasePath(): string
    {
        return $this->root . '/databases/tabularr.db';
    }
}

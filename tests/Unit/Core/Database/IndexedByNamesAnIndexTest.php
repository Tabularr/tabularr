<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every index a statement names with `INDEXED BY` is one the schema builds, on a fresh install and
 * on a runtime.db walked through every runtime step from its floor, because SQLite refuses a
 * statement whose `INDEXED BY` names an index that is not there: it does not fall back to another
 * plan, so a renamed or dropped index fails its statement outright, as the sweep of a canceled
 * run's claim rows would fail and leave the rows behind.
 *
 * The names are read from the string literals of every class under `src/`, so a comment that
 * mentions `INDEXED BY` is not read, and an index named by a variable is held by the test of its
 * own statement.
 */
final class IndexedByNamesAnIndexTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Literals that hold `INDEXED BY` and the start of an index name to test a clause by, not to
     * name an index in a statement, each with the class that tests by it.
     */
    private const array PREFIX_TESTS = [
        // FolderGroupQueryBuilder reads whether a clause names either of the two group_dir indexes.
        'idx_media_files_group_dir' => 'Web/Query/FolderGroupQueryBuilder.php',
    ];

    public function testEveryIndexAStatementNamesIsBuiltOnAFreshInstall(): void
    {
        $named = self::namedIndexes();
        self::assertContains('idx_job_listed_files_path', array_keys($named), 'the sweep of a canceled run names this index');
        self::assertContains('idx_job_files_job', array_keys($named), 'the sweep of a canceled run names this index');

        $dir = $this->createTemporaryDirectory('indexed-by-fresh');
        $db = $this->freshInstall($dir);
        $built = self::builtIndexes($db);
        $db->close();

        $missing = [];
        foreach ($named as $index => $files) {
            if (!isset($built[strtolower($index)]) && array_keys($files) !== [self::PREFIX_TESTS[$index] ?? '']) {
                $missing[] = $index . ' (' . implode(', ', array_keys($files)) . ')';
            }
        }
        self::assertSame([], $missing, 'Each of these is named by INDEXED BY but built by no schema step.');
    }

    /**
     * A runtime.db read off an install at the floor and walked through every runtime step holds
     * each runtime index a statement names, and the sweep of a canceled run's claim rows, which
     * names two of them, runs there.
     */
    public function testEveryRuntimeIndexAStatementNamesIsBuiltByTheRuntimeSteps(): void
    {
        $freshDir = $this->createTemporaryDirectory('indexed-by-runtime-fresh');
        $fresh = $this->freshInstall($freshDir);
        $runtimeBuilt = self::builtIndexes($fresh, 'runtime');
        $fresh->close();

        $dir = $this->createTemporaryDirectory('indexed-by-runtime-walked');
        $seed = new SqliteConnection($dir . '/runtime.db');
        $sql = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/Schema/runtime-v9.sql');
        self::assertIsString($sql);
        self::assertTrue($seed->exec($sql), $seed->lastErrorMsg());
        self::assertTrue($seed->exec('PRAGMA user_version = ' . RuntimeSchemaMigrator::MIN_SUPPORTED_VERSION));
        $seed->close();
        $main = new SqliteConnection($dir . '/main.db');
        $main->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, filename TEXT, file_path TEXT)');
        self::assertTrue((new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($main)->isSuccess());
        self::assertSame(RuntimeSchemaMigrator::SCHEMA_VERSION, (int) $main->querySingle('PRAGMA runtime.user_version'));
        $walked = self::builtIndexes($main, 'runtime');

        $missing = [];
        foreach (array_keys(self::namedIndexes()) as $index) {
            if (isset($runtimeBuilt[strtolower($index)]) && !isset($walked[strtolower($index)])) {
                $missing[] = $index;
            }
        }
        self::assertSame([], $missing, 'Each of these is built on a fresh install but not by the runtime steps.');

        foreach ([
            'DELETE FROM "runtime"."job_listed_files" INDEXED BY idx_job_listed_files_path
              WHERE job_id = 1 AND media_file_id = 0 AND state = 1 AND job_file_id IN (
                  SELECT id FROM "runtime"."job_files" INDEXED BY idx_job_files_job WHERE job_id = 1 AND media_file_id = 0 AND status = 1
              )',
            'DELETE FROM "runtime"."job_files" INDEXED BY idx_job_files_job WHERE job_id = 1 AND media_file_id = 0 AND status = 1',
        ] as $sweep) {
            self::assertTrue($main->exec($sweep), $main->lastErrorMsg());
        }
        $main->close();
    }

    /**
     * Each index name a string literal under `src/` names with `INDEXED BY`, with the files that name it.
     *
     * @return array<string, array<string, true>>
     */
    private static function namedIndexes(): array
    {
        $root = dirname(__DIR__, 4) . '/src';
        $named = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (stripos($code, 'INDEXED BY') === false) {
                continue;
            }
            foreach (token_get_all($code) as $token) {
                if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    continue;
                }
                if (preg_match_all('/INDEXED\s+BY\s+"?([A-Za-z_][A-Za-z0-9_]*)/i', $token[1], $matches) > 0) {
                    foreach ($matches[1] as $index) {
                        $named[$index][strtr(substr($file->getPathname(), strlen($root) + 1), '\\', '/')] = true;
                    }
                }
            }
        }
        ksort($named);

        return $named;
    }

    /**
     * The indexes of every attached database, or of one schema, by lowercased name.
     *
     * @return array<string, true>
     */
    private static function builtIndexes(SqliteConnection $db, ?string $only = null): array
    {
        $schemas = [];
        $list = $db->query('PRAGMA database_list');
        self::assertNotFalse($list);
        while (($row = $list->fetchArray(SQLITE3_ASSOC)) !== false) {
            $schemas[] = RowCast::string($row['name'] ?? null);
        }
        $list->finalize();
        $built = [];
        foreach ($only !== null ? [$only] : $schemas as $schema) {
            $indexes = $db->query('SELECT name FROM "' . $schema . "\".sqlite_master WHERE type = 'index'");
            self::assertNotFalse($indexes);
            while (($row = $indexes->fetchArray(SQLITE3_ASSOC)) !== false) {
                $built[strtolower(RowCast::string($row['name'] ?? null))] = true;
            }
            $indexes->finalize();
        }

        return $built;
    }

    /** A main database, its runtime.db, and its cache, as a fresh install builds them. */
    private function freshInstall(string $dir): SqliteConnection
    {
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            $logger,
            new RuntimeDatabase($logger, $dir),
            new CacheSchema($logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();

        return $main->getDb();
    }
}

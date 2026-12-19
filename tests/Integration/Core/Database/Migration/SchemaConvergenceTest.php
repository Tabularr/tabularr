<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Convergence harness for the SchemaMigrator decomposition
 * (docs/DATABASE.md "Schema and migrations").
 *
 * The comparison is on the normalized `sqlite_master` contents. The set of tables,
 * every column (name/type/notnull/default/pk via PRAGMA table_xinfo, so generated and
 * hidden columns count too), and every index/trigger/view's normalized SQL. Column
 * *physical order* is deliberately NOT compared (a fresh CREATE lists a column inline
 * while a migration appends it, so cid order legitimately differs while the set is
 * identical; the app addresses every column by name).
 *
 * It asserts fresh-creation is deterministic and that a real database at the migration
 * floor converges to {@see CurrentSchema}::create().
 */
final class SchemaConvergenceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Locks the dump mechanics: two independent fresh migrations must produce an
     * identical schema. If this ever fails, the migration is non-deterministic and
     * the convergence assertion below cannot be trusted.
     */
    public function testTwoFreshMigrationsConverge(): void
    {
        $freshA = $this->migrateAndDump(static function (SqliteConnection $db): void {
            // no seed. Pristine empty file
        });
        $freshB = $this->migrateAndDump(static function (SqliteConnection $db): void {
            // no seed. Pristine empty file
        });

        $this->assertSchemaEquals($freshA, $freshB, 'fresh-A', 'fresh-B');
    }

    /**
     * The extracted {@see CurrentSchema}::create() must produce, on a fresh DB, the
     * exact schema the monolithic migrate() produces on a fresh DB. This proves the
     * "current shape" carve-out is complete (no column/index/seed left behind).
     */
    public function testCurrentSchemaCreateMatchesMonolithFresh(): void
    {
        $monolith = $this->migrateAndDump(static function (SqliteConnection $db): void {
            // no seed. Pristine empty file, monolith migrate()
        });

        $viaCurrentSchema = $this->buildTemp(function (SqliteConnection $db, MainDatabase $library): void {
            $ddl = new SchemaDdlOperations($library, self::createStub(LoggerInterface::class));
            (new CurrentSchema($library, $ddl))->create();
        });

        $this->assertSchemaEquals($monolith, $viaCurrentSchema, 'monolith-fresh', 'CurrentSchema::create');
    }

    /**
     * A real v81 database, the migration floor, walked forward by every remaining step and
     * the final ensure() sweep, ends up identical in normalized `sqlite_master` to a freshly
     * created database.
     *
     * The v81 schema was read off an install that had itself been migrated through every
     * earlier step, so it carries appended columns and the column order a real upgrade meets.
     * This is what proves the steps and CurrentSchema do not drift from the floor.
     */
    public function testTheV81FloorConvergesWithFresh(): void
    {
        $fresh = $this->migrateAndDump(static function (SqliteConnection $db): void {
            // no seed. Pristine empty file → fresh current shape
        });

        $migrated = $this->buildTemp(function (SqliteConnection $db, MainDatabase $library): void {
            MigrationV81Fixture::load($db);

            $warnings = $this->migrateCapturingWarnings($library);

            self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $db->querySingle('PRAGMA user_version'));
            self::assertSame([], $warnings);
        });

        $this->assertSchemaEquals($fresh, $migrated, 'fresh', 'migrated-from-v81');
    }

    /**
     * The satellite tables V88 rebuilt carry the same CREATE TABLE text as a fresh build.
     *
     * The column comparison above cannot see a table constraint, so a rebuild that kept a
     * `service` CHECK or lost a foreign key would still pass it.
     */
    public function testTheV81FloorBuildsTheSatelliteTablesAsFreshDoes(): void
    {
        $fresh = $this->createMainDatabase($this->createTemporaryDirectory('schema-convergence'));
        $this->createSchemaMigrator($fresh)->migrate();

        $migrated = $this->createMainDatabase($this->createTemporaryDirectory('schema-convergence'));
        MigrationV81Fixture::load($migrated->getDb());
        $this->createSchemaMigrator($migrated)->migrate();

        $sql = "SELECT name, sql FROM sqlite_master WHERE type = 'table'
                 AND (name LIKE 'mediamanager\\_%' ESCAPE '\\' OR name LIKE 'mediaserver\\_%' ESCAPE '\\')
                 AND name <> 'mediamanager_title_absences' ORDER BY name";
        $tables = ['fresh' => [], 'migrated' => []];
        foreach (['fresh' => $fresh, 'migrated' => $migrated] as $label => $library) {
            $result = $library->getDb()->query($sql);
            self::assertNotFalse($result);
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                /** @var array{name: string, sql: string} $row */
                $tables[$label][$row['name']] = $this->normalizeTableSql($row['sql']);
            }
            $result->finalize();
        }

        self::assertCount(19, $tables['fresh']);
        self::assertSame($tables['fresh'], $tables['migrated']);
    }

    /**
     * The job and task tables V94 rebuilt carry the same CREATE TABLE text as a fresh build,
     * so their foreign keys and delete actions match too.
     */
    public function testTheV81FloorBuildsTheJobTablesAsFreshDoes(): void
    {
        $fresh = $this->createMainDatabase($this->createTemporaryDirectory('schema-convergence'));
        $this->createSchemaMigrator($fresh)->migrate();

        $migrated = $this->createMainDatabase($this->createTemporaryDirectory('schema-convergence'));
        MigrationV81Fixture::load($migrated->getDb());
        $this->createSchemaMigrator($migrated)->migrate();

        $sql = "SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name IN (
                 'jobs', 'schedules', 'job_preset_snapshots', 'job_path_locks', 'media_file_events',
                 'task_processed_files', 'staged_outputs', 'job_settings') ORDER BY name";
        $tables = ['fresh' => [], 'migrated' => []];
        foreach (['fresh' => $fresh, 'migrated' => $migrated] as $label => $library) {
            $result = $library->getDb()->query($sql);
            self::assertNotFalse($result);
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                /** @var array{name: string, sql: string} $row */
                $tables[$label][$row['name']] = $this->normalizeTableSql($row['sql']);
            }
            $result->finalize();
        }

        self::assertCount(8, $tables['fresh']);
        self::assertSame($tables['fresh'], $tables['migrated']);
    }

    /**
     * The tag tables V99 added or rebuilt carry the same CREATE TABLE text as a fresh build,
     * so their checks, the key's letter case rule and the foreign keys match too. The rebuilt
     * `tag_mappings` still has `tag_mapping_titles` pointing at it.
     */
    public function testTheV81FloorBuildsTheTagSyncTablesAsFreshDoes(): void
    {
        $fresh = $this->createMainDatabase($this->createTemporaryDirectory('schema-convergence'));
        $this->createSchemaMigrator($fresh)->migrate();

        $migrated = $this->createMainDatabase($this->createTemporaryDirectory('schema-convergence'));
        MigrationV81Fixture::load($migrated->getDb());
        $this->createSchemaMigrator($migrated)->migrate();

        $sql = "SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name IN (
                 'tags', 'tag_groups', 'tag_mappings', 'tag_mapping_titles', 'tag_sync_connections',
                 'tag_remote_skips', 'tag_mapping_exclusions') ORDER BY name";
        $tables = ['fresh' => [], 'migrated' => []];
        foreach (['fresh' => $fresh, 'migrated' => $migrated] as $label => $library) {
            $result = $library->getDb()->query($sql);
            self::assertNotFalse($result);
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                /** @var array{name: string, sql: string} $row */
                $tables[$label][$row['name']] = $this->normalizeTableSql($row['sql']);
            }
            $result->finalize();
        }

        self::assertCount(7, $tables['fresh']);
        self::assertSame($tables['fresh'], $tables['migrated']);
        self::assertStringContainsString('REFERENCES tag_mappings(id)', $tables['migrated']['tag_mapping_titles']);
    }

    /**
     * Normalizes CREATE TABLE text for comparison: no quotes, one space, no space around
     * punctuation, and no `IF NOT EXISTS`.
     */
    private function normalizeTableSql(string $sql): string
    {
        $sql = str_replace(['"', 'IF NOT EXISTS '], '', $sql);
        $sql = (string) preg_replace('/\s+/', ' ', $sql);

        return trim((string) preg_replace('/\s*([(),])\s*/', '$1', $sql));
    }

    /**
     * Runs `migrate()` with PHP's diagnostics captured rather than raised.
     *
     * A warning that escaped would fail the run, because `phpunit.xml.dist` sets
     * `failOnWarning="true"` and Infection injects it too (docs/TESTING.md "Mutation testing
     * traps", trap 6), so the capture asserts there is none.
     *
     * @return list<string> the warning messages raised during the migration, in order
     */
    private function migrateCapturingWarnings(MainDatabase $library): array
    {
        // `error_reporting(E_ALL)` FIRST, and it is the whole reason the mask below
        // means anything. PHPUnit runs each test at 245. A mask that contains neither
        // E_WARNING (2) nor E_USER_WARNING. So a handler installed without restoring
        // E_ALL reads every diagnostic as suppressed and records none of them.
        $previousLevel = error_reporting(E_ALL);
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            // `@`-suppressed diagnostics still reach a custom handler. MigrationState's
            // atomic write suppresses its own `rename()` warning and falls back, and the development
            // host's temp directory denies that rename. Recording it would make the
            // assertion a test of the machine rather than of the migration.
            if ((error_reporting() & $severity) !== 0) {
                $warnings[] = $message;
            }

            return true;
        }, E_ALL);

        try {
            $this->createSchemaMigrator($library)->migrate();
        } finally {
            restore_error_handler();
            error_reporting($previousLevel);
        }

        return $warnings;
    }

    /**
     * Builds a temp DB, applies the optional seed BEFORE migrating, runs the full
     * migrate(), and returns its normalized schema dump.
     *
     * @param callable(SqliteConnection): void $seed
     * @return array{tables: array<string, array<string, string>>, objects: array<string, string>}
     */
    private function migrateAndDump(callable $seed): array
    {
        return $this->buildTemp(function (SqliteConnection $db, MainDatabase $library) use ($seed): void {
            $seed($db);
            $this->createSchemaMigrator($library)->migrate();
        });
    }

    /**
     * Creates a fresh temp DB, runs the given schema-building work against its
     * connection, and returns the normalized schema dump.
     *
     * @param callable(SqliteConnection, MainDatabase): void $work
     * @return array{tables: array<string, array<string, string>>, objects: array<string, string>}
     */
    private function buildTemp(callable $work): array
    {
        $dir = $this->createTemporaryDirectory('schema-convergence');

        $library = $this->createMainDatabase($dir);
        $db = $library->getDb();

        $work($db, $library);

        return $this->dumpSchema($db);
    }

    /**
     * Normalizes a database's schema into a comparable structure:
     * - tables: table name => map of column name => normalized definition (from
     * table_xinfo, keyed and sorted by name so physical cid order is ignored).
     * - objects: index/trigger/view name => normalized CREATE SQL.
     *
     * @return array{tables: array<string, array<string, string>>, objects: array<string, string>}
     */
    private function dumpSchema(SqliteConnection $db): array
    {
        $tables = [];
        foreach ($this->tableNames($db) as $table) {
            $tables[$table] = $this->columnDefinitions($db, $table);
        }
        ksort($tables);

        $objects = [];
        $result = $db->query(
            "SELECT type, name, sql FROM sqlite_master
             WHERE type IN ('index', 'trigger', 'view')
               AND sql IS NOT NULL
               AND name NOT LIKE 'sqlite_%'",
        );
        self::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{type: string, name: string, sql: string} $row */
            $objects[$row['type'] . ':' . $row['name']] = $this->normalizeSql($row['sql']);
        }
        ksort($objects);

        return ['tables' => $tables, 'objects' => $objects];
    }

    /**
     * @param array{tables: array<string, array<string, string>>, objects: array<string, string>} $a
     * @param array{tables: array<string, array<string, string>>, objects: array<string, string>} $b
     */
    private function assertSchemaEquals(array $a, array $b, string $labelA, string $labelB): void
    {
        // Compare the table SETS first for a readable failure before drowning in columns.
        self::assertSame(
            array_keys($a['tables']),
            array_keys($b['tables']),
            sprintf('Table set differs between %s and %s.', $labelA, $labelB),
        );

        foreach ($a['tables'] as $table => $columns) {
            // Column name set (order-insensitive. The map is keyed and sorted by name).
            self::assertSame(
                array_keys($columns),
                array_keys($b['tables'][$table]),
                sprintf('Column set of "%s" differs between %s and %s.', $table, $labelA, $labelB),
            );
            // Per-column definition (type/notnull/default/pk/hidden).
            self::assertSame(
                $columns,
                $b['tables'][$table],
                sprintf('Column definitions of "%s" differ between %s and %s.', $table, $labelA, $labelB),
            );
        }

        self::assertSame(
            array_keys($a['objects']),
            array_keys($b['objects']),
            sprintf('Index/trigger/view set differs between %s and %s.', $labelA, $labelB),
        );

        foreach ($a['objects'] as $name => $sql) {
            self::assertSame(
                $sql,
                $b['objects'][$name],
                sprintf('Definition of "%s" differs between %s and %s.', $name, $labelA, $labelB),
            );
        }
    }

    /**
     * Column name => normalized definition, keyed and sorted by name so physical cid
     * order does not affect the comparison. table_xinfo (not table_info) so
     * generated/hidden columns are included.
     *
     * @return array<string, string>
     */
    private function columnDefinitions(SqliteConnection $db, string $table): array
    {
        $result = $db->query(sprintf('PRAGMA table_xinfo(%s)', $table));
        self::assertNotFalse($result);

        $definitions = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{name: string, type: string, notnull: int, dflt_value: string|null, pk: int, hidden: int} $row */
            $definitions[$row['name']] = sprintf(
                '%s|notnull=%d|default=%s|pk=%d|hidden=%d',
                strtoupper((string) $row['type']),
                (int) $row['notnull'],
                $row['dflt_value'] ?? '<none>',
                (int) $row['pk'],
                (int) $row['hidden'],
            );
        }

        ksort($definitions);

        return $definitions;
    }

    /**
     * @return list<string>
     */
    private function tableNames(SqliteConnection $db): array
    {
        $result = $db->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
        );
        self::assertNotFalse($result);

        $names = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{name: string} $row */
            $names[] = $row['name'];
        }

        return $names;
    }

    /**
     * Collapses whitespace and drops identifier quotes. SQLite reads `"name"` and `name` as
     * one identifier, and an index an older step created unquoted is the same index a fresh
     * build creates quoted.
     */
    private function normalizeSql(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', str_replace('"', '', $sql)));
    }

    private function createSchemaMigrator(MainDatabase $library): SchemaMigrator
    {
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), dirname($library->getDatabasePath()));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        // SchemaMigrator builds its own SchemaDdlOperations + CurrentSchema from this
        // MainDatabase, so they share its connection.
        return new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $library, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock());
    }

    private function createMainDatabase(string $dir): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}

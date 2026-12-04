<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * {@see RuntimeSchemaMigrator} walks runtime.db from its floor to the current version, builds
 * a fresh one directly, and refuses one below the floor.
 */
final class RuntimeSchemaMigratorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testStepsBridgeEveryVersionFromTheFloorToCurrent(): void
    {
        $targets = array_map(
            static fn(RuntimeMigrationStep $step): int => $step->targetVersion(),
            RuntimeSchemaMigrator::migrationSteps(),
        );

        self::assertSame(
            range(RuntimeSchemaMigrator::MIN_SUPPORTED_VERSION + 1, RuntimeSchemaMigrator::SCHEMA_VERSION),
            $targets,
            'One step per version above the floor, in order, and none outside the band.',
        );
    }

    /**
     * A real v9 runtime.db, walked forward, ends up with the same tables, columns and indexes
     * as a fresh one. The fixture was read off an install at the main schema floor.
     */
    public function testTheV9FloorConvergesWithFresh(): void
    {
        $fresh = $this->attachAndDump(static function (string $path): void {});

        $migrated = $this->attachAndDump(static function (string $path): void {
            $db = new SqliteConnection($path);
            $sql = file_get_contents(dirname(__DIR__, 4) . '/Fixtures/Schema/runtime-v9.sql');
            self::assertIsString($sql);
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
            self::assertTrue($db->exec('PRAGMA user_version = ' . RuntimeSchemaMigrator::MIN_SUPPORTED_VERSION));
            $db->close();
        });

        self::assertSame($fresh, $migrated);
    }

    /** R36 gives every delivery stored before it its own message id, so none is sent under its row id. */
    public function testEveryDeliveryStoredAtV35GainsItsOwnMessageId(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-v35');
        $old = new SqliteConnection($dir . '/runtime.db');
        self::assertTrue($old->exec('CREATE TABLE notification_deliveries (
            id INTEGER PRIMARY KEY AUTOINCREMENT, event_id TEXT NOT NULL, event_kind TEXT NOT NULL, target_id INTEGER NOT NULL,
            body_json TEXT NOT NULL, state TEXT NOT NULL DEFAULT \'pending\', attempts INTEGER NOT NULL DEFAULT 0,
            next_attempt_at TEXT, last_status INTEGER, last_error TEXT, duration_ms INTEGER, created_at TEXT NOT NULL,
            finished_at TEXT, claimed_pid INTEGER, claim_token TEXT, claimed_at TEXT, UNIQUE (event_id, target_id))'));
        self::assertTrue($old->exec("CREATE TABLE job_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, file_path TEXT,
            new_media_file_id INTEGER, output_media_file_ids_json TEXT, status TEXT NOT NULL DEFAULT 'queued', matched INTEGER,
            effect TEXT, resolved_at TEXT, report_json TEXT, trash_files_json TEXT, data_group_id INTEGER, data_json TEXT,
            raw_output TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)"));
        foreach (['a', 'b'] as $event) {
            self::assertTrue($old->exec("INSERT INTO notification_deliveries (event_id, event_kind, target_id, body_json, created_at) VALUES ('" . $event . "', 'test', 1, '{}', '2026-11-03 00:00:00')"));
        }
        self::assertTrue($old->exec('PRAGMA user_version = 35'));
        $old->close();

        $main = new SqliteConnection($dir . '/main.db');
        $attached = (new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($main);

        self::assertTrue($attached->isSuccess(), $attached->getMessage());
        $ids = [];
        $rows = $main->query('SELECT message_id, failing_since FROM runtime.notification_deliveries');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $id = RowCast::string($row['message_id'] ?? null);
            self::assertMatchesRegularExpression('/^msg_[0-9a-f]{32}$/', $id);
            self::assertNull($row['failing_since']);
            $ids[] = $id;
        }
        self::assertCount(2, array_unique($ids));
        $main->close();
    }

    public function testAPopulatedRuntimeDatabaseBelowTheFloorIsRefusedAndLeftUnchanged(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-too-old');
        $old = new SqliteConnection($dir . '/runtime.db');
        self::assertTrue($old->exec('CREATE TABLE job_files (id INTEGER PRIMARY KEY)'));
        self::assertTrue($old->exec('PRAGMA user_version = ' . (RuntimeSchemaMigrator::MIN_SUPPORTED_VERSION - 1)));
        $old->close();

        $main = new SqliteConnection($dir . '/main.db');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('delete runtime.db'));

        $result = (new RuntimeDatabase($logger, $dir))->ensureAttached($main);

        self::assertTrue($result->isFailure());
        self::assertSame(RuntimeSchemaMigrator::MIN_SUPPORTED_VERSION - 1, (int) $main->querySingle('PRAGMA runtime.user_version'));
        self::assertSame(0, (int) $main->querySingle(
            "SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE name = 'events'",
        ), 'Nothing is created in a refused runtime.db.');
        $main->close();
    }

    public function testAFreshRuntimeDatabaseIsBuiltAndStampedCurrent(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-fresh');
        $main = new SqliteConnection($dir . '/main.db');

        self::assertTrue((new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($main)->isSuccess());

        self::assertSame(RuntimeSchemaMigrator::SCHEMA_VERSION, (int) $main->querySingle('PRAGMA runtime.user_version'));
        self::assertSame(1, (int) $main->querySingle(
            "SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE name = 'job_files'",
        ));
        self::assertSame(0, (int) $main->querySingle(
            "SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE name = 'job_settings'",
        ), 'The run settings live in the main database.');
        $main->close();
    }

    /**
     * A fresh runtime.db over a library that already holds files records each library and
     * connection that serves it as filled when the connection holds a title of it, so losing
     * runtime.db never makes a plain scan read every library again. A connection that holds no
     * title of a library it serves is left unfilled, so the next plain scan fills it.
     */
    public function testAFreshRuntimeDatabaseRecordsEachConnectionThatHoldsATitleOfALibraryAsFilled(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-fresh-fills');
        $main = new SqliteConnection($dir . '/main.db');
        LibraryFillFixture::create($main);

        self::assertTrue((new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($main)->isSuccess());

        self::assertSame([[1, 1]], LibraryFillFixture::rows($main, 'mediaserver_library_fills'), 'Plex holds a title of Movies; Jellyfin and the empty library hold none');
        self::assertSame([[1, 3]], LibraryFillFixture::rows($main, 'mediamanager_library_fills'), 'Radarr holds a title of Movies');
        $main->close();
    }

    /**
     * Prepares runtime.db through `$seed`, attaches it through {@see RuntimeDatabase}, and
     * returns every table's columns and every index's SQL with whitespace and quotes folded.
     *
     * @param callable(string): void $seed
     * @return array<string, string>
     */
    private function attachAndDump(callable $seed): array
    {
        $dir = $this->createTemporaryDirectory('runtime-convergence');
        $seed($dir . '/runtime.db');

        $main = new SqliteConnection($dir . '/main.db');
        $main->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, filename TEXT, file_path TEXT)');
        self::assertTrue((new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($main)->isSuccess());
        self::assertSame(RuntimeSchemaMigrator::SCHEMA_VERSION, (int) $main->querySingle('PRAGMA runtime.user_version'));

        $dump = [];
        $objects = $main->query("SELECT type, name FROM \"runtime\".sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name");
        self::assertNotFalse($objects);
        $rows = [];
        while (($row = $objects->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::string($row['type'] ?? null), RowCast::string($row['name'] ?? null)];
        }
        $objects->finalize();

        foreach ($rows as [$type, $name]) {
            if ($type === 'table') {
                $columns = [];
                $info = $main->query('PRAGMA "runtime".table_info("' . $name . '")');
                self::assertNotFalse($info);
                while (($column = $info->fetchArray(SQLITE3_ASSOC)) !== false) {
                    $columns[RowCast::string($column['name'] ?? null)] = sprintf(
                        '%s|%d|%s|%d',
                        strtoupper(RowCast::string($column['type'] ?? null)),
                        RowCast::int($column['notnull'] ?? null),
                        RowCast::nullableString($column['dflt_value'] ?? null) ?? '<none>',
                        RowCast::int($column['pk'] ?? null),
                    );
                }
                $info->finalize();
                ksort($columns);
                $dump['table:' . $name] = implode(',', array_map(
                    static fn(string $key, string $value): string => $key . '=' . $value,
                    array_keys($columns),
                    $columns,
                ));
                continue;
            }

            $sql = $main->querySingle("SELECT sql FROM \"runtime\".sqlite_master WHERE type = 'index' AND name = '" . $name . "'");
            $dump['index:' . $name] = trim((string) preg_replace('/\s+/', ' ', str_replace('"', '', is_string($sql) ? $sql : '')));
        }
        $main->close();

        return $dump;
    }
}

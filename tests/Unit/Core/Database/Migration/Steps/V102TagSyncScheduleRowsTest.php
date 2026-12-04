<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V102TagSyncScheduleRows;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;

/**
 * V102 moves an own schedule's interval from `tag_sync_connections` onto a schedule row keyed
 * by the connection, and drops the column. The v101 shape comes from the v81 fixture walked
 * through the real steps before V102.
 */
final class V102TagSyncScheduleRowsTest extends TestCase
{
    private const string NOW = '2026-09-27 00:00:00';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() < 102) {
                self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
            }
        }

        $this->exec("INSERT INTO connections (id, type, name, config_key) VALUES
            (1, 'sonarr', 'Sonarr Main', 'sonarr_main'),
            (2, 'sonarr', 'Sonarr Anime', 'sonarr_anime'),
            (3, 'radarr', 'Radarr Main', 'radarr_main')");
        foreach ([[1, 'own', 90], [2, 'own', 1440], [3, 'with_app', 360]] as [$id, $schedule, $minutes]) {
            $this->exec(sprintf(
                "INSERT INTO tag_sync_connections
                    (connection_id, sync_kind, direction_kind, schedule_kind, interval_minutes, scope_kind,
                     filters_json, clean_separators, title_case, keep_short_upper, random_colors, random_icons,
                     link_same_names, remote_delete_kind, last_run_at, last_error, created_at, updated_at)
                 VALUES (%d, 'automatic', 'pull', '%s', %d, 'all', '[]', 1, 1, 1, 0, 0, 1, 'archive',
                         '%s', 'Timed out.', '%s', '%s')",
                $id,
                $schedule,
                $minutes,
                self::NOW,
                self::NOW,
                self::NOW,
            ));
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredAndTwo(): void
    {
        self::assertSame(102, (new V102TagSyncScheduleRows())->targetVersion());
    }

    public function testEachOwnScheduleBecomesARowAndTheColumnGoes(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(
            'title-tag-sync:1|Sync Title Tags: Sonarr Main|system|system-title-tag-reconcile|{"connection_ids":[1]}|90|minutes|1,'
            . 'title-tag-sync:2|Sync Title Tags: Sonarr Anime|system|system-title-tag-reconcile|{"connection_ids":[2]}|1|days|1',
            $this->rows("SELECT system_key, schedule_name, kind, task_id, options_json, interval_value, interval_unit, enabled
                           FROM schedules WHERE system_key LIKE 'title-tag-sync:%' ORDER BY system_key"),
        );
        self::assertSame(
            '1|automatic|own|Timed out.,2|automatic|own|Timed out.,3|automatic|with_app|Timed out.',
            $this->rows('SELECT connection_id, sync_kind, schedule_kind, last_error FROM tag_sync_connections ORDER BY connection_id'),
        );
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM pragma_table_info('tag_sync_connections') WHERE name = 'interval_minutes'"));
        self::assertSame(1, $this->db->querySingle(
            "SELECT COUNT(*) FROM schedules WHERE system_key = 'title-tag-sync:1' AND next_due_at > '" . self::NOW . "'",
        ));
    }

    public function testTheRebuiltTableKeepsItsChecksAndItsForeignKey(): void
    {
        self::assertTrue($this->apply()->isSuccess());

        self::assertFalse(@$this->db->exec("UPDATE tag_sync_connections SET sync_kind = 'sometimes' WHERE connection_id = 1"));
        self::assertFalse(@$this->db->exec(
            "INSERT INTO tag_sync_connections
                (connection_id, sync_kind, direction_kind, schedule_kind, scope_kind, filters_json, clean_separators,
                 title_case, keep_short_upper, random_colors, random_icons, link_same_names, remote_delete_kind,
                 created_at, updated_at)
             VALUES (99, 'off', 'pull', 'with_app', 'all', '[]', 0, 0, 1, 0, 0, 1, 'archive', 'now', 'now')",
        ));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM pragma_foreign_key_check'));
    }

    public function testApplyingTwiceChangesNothing(): void
    {
        self::assertTrue($this->apply()->isSuccess());
        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(2, $this->db->querySingle("SELECT COUNT(*) FROM schedules WHERE system_key LIKE 'title-tag-sync:%'"));
    }

    public function testARowAlreadyThereIsNotAddedTwice(): void
    {
        $this->exec("INSERT INTO schedules (schedule_name, kind, system_key, task_id, interval_value, interval_unit, next_due_at)
            VALUES ('Kept', 'system', 'title-tag-sync:1', 'system-title-tag-reconcile', 3, 'hours', '" . self::NOW . "')");

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(
            'Kept|3|hours',
            $this->rows("SELECT schedule_name, interval_value, interval_unit FROM schedules WHERE system_key = 'title-tag-sync:1'"),
        );
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        return $this->applyStep(new V102TagSyncScheduleRows());
    }

    /** @return Result<null> */
    private function applyStep(MigrationStep $step): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return $step->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    private function rows(string $sql): string
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $out[] = implode('|', array_map(
                static fn(mixed $value): string => $value === null ? '-' : (is_scalar($value) ? (string) $value : '?'),
                array_values($row),
            ));
        }
        $result->finalize();

        return implode(',', $out);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}

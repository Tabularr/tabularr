<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * v101 to v102: a connection's own tag sync schedule is a row in `schedules`.
 *
 * The row keeps the interval, the pause and the next run, and Settings, Schedules and the
 * connection's tag sync settings both edit it, as the backup schedule is edited from two pages.
 * So `tag_sync_connections.interval_minutes` goes, and a connection saved with its own schedule
 * gets its row here, keyed `title-tag-sync:<connection id>`, before the column is dropped. The
 * table is rebuilt rather than altered, because the column carries a CHECK. See
 * docs/TITLE_TAG_SYNC.md "Identity and catalog".
 */
final class V102TagSyncScheduleRows implements MigrationStep
{
    private const string CATEGORY = self::class;

    public const string TAG_SYNC_CONNECTIONS_DDL = <<<'SQL'
CREATE TABLE tag_sync_connections_v102 (
    connection_id INTEGER PRIMARY KEY,
    sync_kind TEXT NOT NULL CHECK (sync_kind IN ('off', 'review', 'automatic')),
    direction_kind TEXT NOT NULL CHECK (direction_kind IN ('pull', 'both')),
    schedule_kind TEXT NOT NULL CHECK (schedule_kind IN ('with_app', 'own')),
    scope_kind TEXT NOT NULL CHECK (scope_kind IN ('all', 'except', 'only')),
    filters_json TEXT NOT NULL,
    clean_separators INTEGER NOT NULL,
    title_case INTEGER NOT NULL,
    keep_short_upper INTEGER NOT NULL,
    random_colors INTEGER NOT NULL,
    random_icons INTEGER NOT NULL,
    link_same_names INTEGER NOT NULL,
    remote_delete_kind TEXT NOT NULL CHECK (remote_delete_kind IN ('archive', 'keep', 'delete')),
    last_run_at TEXT,
    last_error TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (connection_id) REFERENCES connections(id)
)
SQL;

    /** The columns the rebuild keeps, in table order. */
    private const string KEPT_COLUMNS = 'connection_id, sync_kind, direction_kind, schedule_kind, scope_kind,
        filters_json, clean_separators, title_case, keep_short_upper, random_colors, random_icons,
        link_same_names, remote_delete_kind, last_run_at, last_error, created_at, updated_at';

    /**
     * One row per connection saved with its own schedule, in the shape the Title Tags settings
     * write: a whole number of days or hours when the interval divides evenly, else minutes,
     * first due one interval from now.
     */
    private const string SCHEDULE_ROWS = <<<'SQL'
INSERT INTO schedules
    (schedule_name, kind, system_key, task_id, options_json, target_paths_json,
     interval_value, interval_unit, anchor_time, enabled, next_due_at, created_at, updated_at)
SELECT 'Sync Title Tags: ' || c.name, 'system', 'title-tag-sync:' || s.connection_id,
       'system-title-tag-reconcile', json_object('connection_ids', json_array(s.connection_id)), '[]',
       CASE WHEN s.interval_minutes % 1440 = 0 THEN s.interval_minutes / 1440
            WHEN s.interval_minutes % 60 = 0 THEN s.interval_minutes / 60
            ELSE s.interval_minutes END,
       CASE WHEN s.interval_minutes % 1440 = 0 THEN 'days'
            WHEN s.interval_minutes % 60 = 0 THEN 'hours'
            ELSE 'minutes' END,
       NULL, 1, strftime('%Y-%m-%d %H:%M:%S', 'now', '+' || s.interval_minutes || ' minutes'),
       CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
  FROM tag_sync_connections s
  JOIN connections c ON c.id = s.connection_id
 WHERE s.schedule_kind = 'own'
   AND NOT EXISTS (SELECT 1 FROM schedules WHERE system_key = 'title-tag-sync:' || s.connection_id)
SQL;

    public function targetVersion(): int
    {
        return 102;
    }

    public function describe(): string
    {
        return 'Moving a connection\'s own tag sync interval onto its schedule row';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('tag_sync_connections', 'interval_minutes')) {
            return Result::success('The tag sync interval already lives on the schedule rows.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $scheduled = $db->exec(self::SCHEDULE_ROWS);
        $carried = $scheduled ? $db->changes() : 0;
        $rebuilt = $scheduled
            && $db->exec('DROP TABLE IF EXISTS tag_sync_connections_v102')
            && $db->exec(self::TAG_SYNC_CONNECTIONS_DDL)
            && $db->exec('INSERT INTO tag_sync_connections_v102 (' . self::KEPT_COLUMNS . ')
                          SELECT ' . self::KEPT_COLUMNS . ' FROM tag_sync_connections')
            && $db->exec('DROP TABLE tag_sync_connections')
            && $db->exec('ALTER TABLE tag_sync_connections_v102 RENAME TO tag_sync_connections');
        if (!$rebuilt) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not move the tag sync interval onto the schedules: ' . $error)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->info(sprintf('Moved the tag sync interval onto the schedules; %s carried.', CountFormatter::withNoun($carried, 'own schedule', 'own schedules')), LogCategory::forClass(self::CATEGORY));

        return Result::success('Tag sync interval moved onto the schedules.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}

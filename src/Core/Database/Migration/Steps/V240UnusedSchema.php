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

/**
 * v239 to v240: two columns, six indexes, and the settings rows no reader uses go.
 *
 * `media_items.processing_enabled` held 1 in every row. `ui_presets.is_default` held 0 in every
 * row, because no page sets it, and Settings, Media Table names the default preset. No query plans
 * with the indexes, and another index serves each statement they were made for. Four setting keys
 * are named by no code. Four more were retired by a settings migration that set its marker after
 * it read them, so only a row that migration already marked deleted goes.
 */
final class V240UnusedSchema implements MigrationStep
{
    /** Setting keys that no code names. */
    public const array UNNAMED_SETTINGS = [
        'task_dashboard.review_mode',
        'ui.table_keep_rows_in_place',
        'tasks.migration.option_ownership_v1',
        'tasks.migration.pinned_metadata_task_options_v1',
    ];

    /** Setting keys a settings migration reads once and then marks deleted. */
    public const array RETIRED_SETTINGS = [
        'library.scan_notify_media_servers',
        'library.watch_notify_media_servers',
        'ui.media_manager_update_on_file_ops',
        'ui.media_server_notify_on_file_ops',
    ];

    /** Indexes no query plans with. idx_ui_presets_kind_default goes with its column. */
    public const array INDEXES = [
        'idx_ui_presets_kind_default',
        'idx_ui_presets_kind_hidden',
        'idx_schedules_enabled_due',
        'idx_login_attempts_ip_time',
        'idx_mediamanager_tags_name',
        'idx_mediamanager_titles_remote_updated_at',
        'idx_mediainfo_audio_tracks_media_file_id',
    ];

    /** @var array<string, string> Each dropped column by its table. */
    private const array COLUMNS = [
        'media_items' => 'processing_enabled',
        'ui_presets'  => 'is_default',
    ];

    public function targetVersion(): int
    {
        return 240;
    }

    public function describe(): string
    {
        return 'Dropping the columns, indexes, and settings rows nothing reads';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (self::INDEXES as $index) {
            /* sql-identifier: the index comes from the literal INDEXES list */
            if ($db->exec('DROP INDEX IF EXISTS ' . $index) === false) {
                return Result::databaseFailure('Could not drop ' . $index . ': ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        foreach (self::COLUMNS as $table => $column) {
            /* sql-identifier: table and column come from the literal COLUMNS map */
            if ($ddl->columnExists($table, $column) && $db->exec('ALTER TABLE ' . $table . ' DROP COLUMN ' . $column) === false) {
                return Result::databaseFailure('Could not drop ' . $table . '.' . $column . ': ' . $db->lastErrorMsg())->withCategory($category);
            }
        }

        $deleted = $this->deleteSettings($db, self::UNNAMED_SETTINGS, '');
        if ($deleted->isSuccess()) {
            $deleted = $this->deleteSettings($db, self::RETIRED_SETTINGS, ' AND deleted_at IS NOT NULL');
        }

        return $deleted->isFailure()
            ? $deleted->withCategory($category)
            : Result::success('Dropped the columns, indexes, and settings rows nothing reads.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * @param list<string> $keys
     * @return Result<null>
     */
    private function deleteSettings(SqliteConnection $db, array $keys, string $condition): Result
    {
        /* sql-identifier: the condition is one of two literals in apply() */
        $statement = $db->prepare('DELETE FROM app_settings WHERE setting_key = :key' . $condition);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the settings delete: ' . $db->lastErrorMsg());
        }
        foreach ($keys as $key) {
            $statement->reset();
            $statement->bindValue(':key', $key, SQLITE3_TEXT);
            if ($statement->execute() === false) {
                $message = $db->lastErrorMsg();
                $statement->close();

                return Result::databaseFailure('Could not delete the setting ' . $key . ': ' . $message);
            }
        }
        $statement->close();

        return Result::success();
    }
}

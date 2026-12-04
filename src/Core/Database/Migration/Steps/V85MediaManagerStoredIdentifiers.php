<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v84 to v85: stored identifiers that named Servarr name the media manager role.
 *
 * Two settings keys, two task options, three metadata change kinds and two statistics keys
 * are rewritten wherever the main database stores them, in one transaction. `runtime.db`
 * holds run history only and keeps the old spellings. See
 * docs/MEDIA_MANAGERS.md "The satellite tables".
 *
 * A JSON column is rewritten by replacing the whole quoted token, such as `"update_servarr"`.
 * Inside a valid JSON string every quote is escaped, so an unescaped quoted token is a
 * complete key or value, and the replace leaves the rest of the payload byte for byte.
 */
final class V85MediaManagerStoredIdentifiers implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** @var array<string, string> */
    public const array SETTING_KEYS = [
        'ui.servarr_update_on_file_ops' => 'ui.media_manager_update_on_file_ops',
        'tasks.default_update_servarr'  => 'tasks.default_update_media_manager',
    ];

    /** @var array<string, string> */
    public const array TASK_OPTIONS = [
        'update_servarr'      => 'update_media_manager',
        'remove_from_servarr' => 'remove_from_media_manager',
    ];

    /** @var array<string, string> */
    public const array EVENT_TYPES = [
        'servarr_tag_added'     => 'media_manager_tag_added',
        'servarr_tag_removed'   => 'media_manager_tag_removed',
        'servarr_field_updated' => 'media_manager_field_updated',
    ];

    /** @var array<string, string> */
    public const array STATISTICS_KEYS = [
        'missing_servarr_title_count' => 'missing_media_manager_title_count',
        'servarr_coverage'            => 'media_manager_coverage',
    ];

    public function targetVersion(): int
    {
        return 85;
    }

    public function describe(): string
    {
        return 'Renaming the stored Servarr settings keys, task options, change kinds, and statistics keys to media manager';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rewritten = $this->rewriteAll($db, $ddl);
        if ($rewritten->isFailure()) {
            $db->exec('ROLLBACK');
            return $rewritten;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Stored media manager identifiers renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function rewriteAll(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        $settings = $this->renameValues($db, $ddl, 'app_settings', 'setting_key', self::SETTING_KEYS, true);
        if ($settings->isFailure()) {
            return $settings;
        }

        $events = $this->renameValues($db, $ddl, 'media_file_events', 'event_type', self::EVENT_TYPES, false);
        if ($events->isFailure()) {
            return $events;
        }

        $jsonColumns = [
            ['system_backups', 'config_settings_json', self::SETTING_KEYS],
            ['task_presets', 'options_json', self::TASK_OPTIONS],
            ['schedules', 'options_json', self::TASK_OPTIONS],
            ['job_preset_snapshots', 'options_json', self::TASK_OPTIONS],
            ['jobs', 'options_json', self::TASK_OPTIONS],
            ['jobs', 'plan_json', self::TASK_OPTIONS],
            ['libraries', 'statistics', self::STATISTICS_KEYS],
        ];
        foreach ($jsonColumns as [$table, $column, $map]) {
            $json = $this->renameJsonTokens($db, $ddl, $table, $column, $map);
            if ($json->isFailure()) {
                return $json;
            }
        }

        return Result::success('All stored identifiers renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Renames whole column values. A unique column replaces a row already holding the new
     * value, so the value the old key stored is the one that survives.
     *
     * @param array<string, string> $map
     * @return Result<null>
     */
    private function renameValues(
        SqliteConnection $db,
        SchemaDdlOperations $ddl,
        string $table,
        string $column,
        array $map,
        bool $unique,
    ): Result {
        if (!$ddl->columnExists($table, $column)) {
            return Result::success($table . '.' . $column . ' absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $statement = $db->prepare(
            'UPDATE' . ($unique ? ' OR REPLACE ' : ' ') . SqlIdentifier::quote($table)
            . ' SET ' . SqlIdentifier::quote($column) . ' = :new WHERE ' . SqlIdentifier::quote($column) . ' = :old',
        );
        if ($statement === false) {
            return Result::databaseFailure(
                'Could not prepare the rename for ' . $table . '.' . $column . ': ' . $db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach ($map as $old => $new) {
            $statement->reset();
            $statement->bindValue(':old', $old, SQLITE3_TEXT);
            $statement->bindValue(':new', $new, SQLITE3_TEXT);
            if ($statement->execute() === false) {
                $statement->close();
                return Result::databaseFailure(
                    'Could not rename ' . $old . ' in ' . $table . '.' . $column . ': ' . $db->lastErrorMsg(),
                )->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $statement->close();

        return Result::success($table . '.' . $column . ' renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Replaces each quoted old token with the quoted new token inside a JSON column.
     *
     * @param array<string, string> $map
     * @return Result<null>
     */
    private function renameJsonTokens(
        SqliteConnection $db,
        SchemaDdlOperations $ddl,
        string $table,
        string $column,
        array $map,
    ): Result {
        if (!$ddl->columnExists($table, $column)) {
            return Result::success($table . '.' . $column . ' absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $quotedColumn = SqlIdentifier::quote($column);
        $statement = $db->prepare(
            'UPDATE ' . SqlIdentifier::quote($table)
            . ' SET ' . $quotedColumn . ' = replace(' . $quotedColumn . ', :old, :new)'
            . ' WHERE instr(' . $quotedColumn . ', :needle) > 0',
        );
        if ($statement === false) {
            return Result::databaseFailure(
                'Could not prepare the JSON rename for ' . $table . '.' . $column . ': ' . $db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        foreach ($map as $old => $new) {
            $statement->reset();
            $statement->bindValue(':old', '"' . $old . '"', SQLITE3_TEXT);
            $statement->bindValue(':new', '"' . $new . '"', SQLITE3_TEXT);
            $statement->bindValue(':needle', '"' . $old . '"', SQLITE3_TEXT);
            if ($statement->execute() === false) {
                $statement->close();
                return Result::databaseFailure(
                    'Could not rename ' . $old . ' in ' . $table . '.' . $column . ': ' . $db->lastErrorMsg(),
                )->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $statement->close();

        return Result::success($table . '.' . $column . ' renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}

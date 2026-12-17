<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * v342 to v343: the Auto-accept Output switch becomes Finished Output, which takes three values,
 * Always Wait, Wait When Unsure, and Install.
 *
 * On was Install and off was Always Wait, so every stored value keeps what it did: the setting
 * `tasks.default_auto_accept` becomes `tasks.default_finished_output`, and each preset, schedule,
 * run, and preset a run kept that holds `auto_accept` holds `finished_output` in its place, as
 * does the default a run recorded. The finished runs are included, because Retry and Run for Real
 * launch a new run with their options. No second key is left for the old switch, so a stored value
 * the step cannot read as on or off stays out of the options, and the run takes the task's default.
 *
 * One transaction covers it all, and a second run finds no old key and changes nothing.
 */
final class V343FinishedOutputValues implements MigrationStep
{
    public const string OLD_SETTING = 'tasks.default_auto_accept';
    public const string NEW_SETTING = 'tasks.default_finished_output';
    public const string OLD_OPTION = 'auto_accept';
    public const string NEW_OPTION = 'finished_output';

    private const string INSTALL = 'install';
    private const string ALWAYS_WAIT = 'always-wait';

    /** The tables that store a task's options in `options_json`. */
    private const array OPTION_TABLES = ['task_presets', 'schedules', 'jobs', 'job_preset_snapshots'];

    /** A JSON or setting value that reads as off, lowercased and trimmed. */
    private const string OFF = "('0', 'false', 'off', 'no', '')";

    /**
     * A task's options from a file written before this version, with `auto_accept` read as the
     * step reads a stored one. An import of a settings file or of a preset JSON string calls it.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function options(array $options): array
    {
        if (!array_key_exists(self::OLD_OPTION, $options)) {
            return $options;
        }
        $old = $options[self::OLD_OPTION];
        unset($options[self::OLD_OPTION]);
        if (!array_key_exists(self::NEW_OPTION, $options) && (is_bool($old) || is_int($old) || is_string($old))) {
            $options[self::NEW_OPTION] = Cast::toBool($old, true) ? self::INSTALL : self::ALWAYS_WAIT;
        }

        return $options;
    }

    /**
     * A setting from a file written before this version, as the step moves a stored one: the old
     * switch becomes the new setting with its value, and every other setting stays as it is.
     *
     * @return array{string, string}
     */
    public static function setting(string $key, string $value): array
    {
        if ($key !== self::OLD_SETTING) {
            return [$key, $value];
        }

        return [self::NEW_SETTING, Cast::toBool($value, true) ? self::INSTALL : self::ALWAYS_WAIT];
    }

    public function targetVersion(): int
    {
        return 343;
    }

    public function describe(): string
    {
        return 'Giving Finished Output the value each saved Auto-accept Output switch had';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $runner = new SqliteStatementRunner($db, $logger);
        $statements = [];
        if ($ddl->columnExists('app_settings', 'setting_key')) {
            // A row of the new setting, which no install has yet, keeps its value, and the old row goes.
            $statements[] = "UPDATE app_settings
                SET setting_key = '" . self::NEW_SETTING . "',
                    setting_value = CASE WHEN lower(trim(setting_value)) IN " . self::OFF . " THEN '" . self::ALWAYS_WAIT . "' ELSE '" . self::INSTALL . "' END
                WHERE setting_key = '" . self::OLD_SETTING . "'
                  AND NOT EXISTS (SELECT 1 FROM app_settings n WHERE n.setting_key = '" . self::NEW_SETTING . "')";
            $statements[] = "DELETE FROM app_settings WHERE setting_key = '" . self::OLD_SETTING . "'";
        }
        foreach (self::OPTION_TABLES as $table) {
            if ($ddl->columnExists($table, 'options_json')) {
                $statements[] = self::moved($table, 'options_json', '$.' . self::OLD_OPTION, '$.' . self::NEW_OPTION);
            }
        }
        if ($ddl->columnExists('job_settings', 'settings_json')) {
            $statements[] = self::movedDefault();
        }
        foreach ($statements as $sql) {
            $done = $runner->execute($sql, [], 'Move a saved Auto-accept Output value to Finished Output', $category);
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not move the saved Auto-accept Output values: ' . $done->getMessage())->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('Saved Auto-accept Output values are Finished Output values.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Moves the value at `$old` of the JSON in `$column` to `$new` as Install or Always Wait, and
     * removes `$old`. A value that is neither on nor off, such as a list, is removed alone.
     */
    private static function moved(string $table, string $column, string $old, string $new): string
    {
        $value = "lower(trim(CAST(json_extract({$column}, '{$old}') AS TEXT)))";

        return "UPDATE {$table} SET {$column} = CASE
                    WHEN json_type({$column}, '{$old}') IN ('true', 'false', 'integer', 'real', 'text') AND json_type({$column}, '{$new}') IS NULL
                    THEN json_set(json_remove({$column}, '{$old}'), '{$new}', CASE WHEN {$value} IN " . self::OFF . " THEN '" . self::ALWAYS_WAIT . "' ELSE '" . self::INSTALL . "' END)
                    ELSE json_remove({$column}, '{$old}') END
                 WHERE json_valid({$column}) AND json_type({$column}) = 'object' AND json_type({$column}, '{$old}') IS NOT NULL";
    }

    /**
     * Moves the default a run recorded for the old switch, `{"auto_accept": {"value": …, …}}`,
     * to the new key with its value read as Install or Always Wait.
     */
    private static function movedDefault(): string
    {
        $old = '$.' . self::OLD_OPTION;
        $new = '$.' . self::NEW_OPTION;
        $value = "lower(trim(CAST(json_extract(settings_json, '{$old}.value') AS TEXT)))";

        return "UPDATE job_settings SET settings_json = CASE
                    WHEN json_type(settings_json, '{$old}') = 'object' AND json_type(settings_json, '{$new}') IS NULL
                    THEN json_set(json_remove(settings_json, '{$old}'), '{$new}', json_set(json_extract(settings_json, '{$old}'), '$.value', CASE WHEN {$value} IN " . self::OFF . " THEN '" . self::ALWAYS_WAIT . "' ELSE '" . self::INSTALL . "' END))
                    ELSE json_remove(settings_json, '{$old}') END
                 WHERE json_valid(settings_json) AND json_type(settings_json) = 'object' AND json_type(settings_json, '{$old}') IS NOT NULL";
    }
}

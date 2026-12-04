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
 * v136 to v137: Rename Files in Media Manager stores `long_names` in place of `shorten_long_paths`.
 *
 * A run, preset, schedule or run record that had the checkbox on gets `fit_windows_paths`,
 * which shortens to the app's Windows path limit as the checkbox did. One that had it off
 * loses the key, so the run follows the Long names setting. A value counts as on when PHP's
 * `Cast::toBool()` reads it as true. See docs/NAME_AND_PATH_LIMITS.md "Task options".
 */
final class V137LongNamesOption implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The key of Rename Files in Media Manager. */
    private const string TASK_KEY = 'cff71ed8';

    /** The tables that store launch options, each in `options_json`. */
    private const array OPTION_TABLES = ['task_presets', 'jobs', 'job_preset_snapshots', 'schedules'];

    /** Whether the JSON value at path `%2$s` of column `%1$s` is one `Cast::toBool()` reads as true. */
    private const string IS_ON = "(json_type(%1\$s, '%2\$s') = 'true'
            OR (json_type(%1\$s, '%2\$s') IN ('integer', 'real') AND json_extract(%1\$s, '%2\$s') != 0)
            OR (json_type(%1\$s, '%2\$s') = 'text' AND lower(trim(json_extract(%1\$s, '%2\$s'))) IN ('1', 'true', 'yes', 'on')))";

    /** The column `%1$s` with `long_names` set to `%3$s` when the checkbox was on and the old key removed. */
    private const string REWRITE = "json_remove(CASE
            WHEN json_type(%1\$s, '$.long_names') IS NULL AND %2\$s THEN json_set(%1\$s, '$.long_names', %3\$s)
            ELSE %1\$s END, '$.shorten_long_paths')";

    public function targetVersion(): int
    {
        return 137;
    }

    public function describe(): string
    {
        return 'Storing the Long names choice of Rename Files in Media Manager in place of its checkbox';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rewritten = 0;
        foreach (self::OPTION_TABLES as $table) {
            $changed = $this->rewrite(
                $db,
                'UPDATE ' . $table . ' SET options_json = '
                . sprintf(self::REWRITE, 'options_json', sprintf(self::IS_ON, 'options_json', '$.shorten_long_paths'), "'fit_windows_paths'")
                . " WHERE task_key = :task AND json_valid(options_json)
                    AND json_type(options_json, '$.shorten_long_paths') IS NOT NULL",
                $table,
            );
            if ($changed->isFailure()) {
                $db->exec('ROLLBACK');
                return $changed;
            }
            $rewritten += $changed->getValue();
        }

        $records = $this->rewrite(
            $db,
            'UPDATE job_settings SET settings_json = '
            . sprintf(
                self::REWRITE,
                'settings_json',
                sprintf(self::IS_ON, 'settings_json', '$.shorten_long_paths.value'),
                "json_object('value', 'fit_windows_paths', 'source', json_extract(settings_json, '$.shorten_long_paths.source'))",
            )
            . " WHERE job_id IN (SELECT id FROM jobs WHERE task_key = :task) AND json_valid(settings_json)
                AND json_type(settings_json, '$.shorten_long_paths') IS NOT NULL",
            'job_settings',
        );
        if ($records->isFailure()) {
            $db->exec('ROLLBACK');
            return $records;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->info(sprintf('Rewrote %d stored launch options and %d run records to the Long names choice.', $rewritten, $records->getValue()), LogCategory::forClass(self::CATEGORY));
        return Result::success('Rename Files in Media Manager stores the Long names choice.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Runs one rewrite for the task and returns how many rows it changed.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteConnection $db, string $sql, string $table): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the rewrite of ' . $table . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $statement->bindValue(':task', self::TASK_KEY, SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not rewrite ' . $table . ': ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        return Result::successWithInt($changed, 'Rewrote ' . $table . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}

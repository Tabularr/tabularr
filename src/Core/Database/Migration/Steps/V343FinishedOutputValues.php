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
 * On was Install and off was Always Wait, so the setting `tasks.default_auto_accept` becomes
 * `tasks.default_finished_output` with the value it had. A setting holds no task options, so the
 * step moves it. The saved options of presets, schedules, and runs, and the defaults a run
 * recorded, keep `auto_accept` as they stored it, because Finished Output declares it as its
 * earlier name and {@see \App\Tasks\Execution\SavedTaskOptions} reads it as Install or Always
 * Wait when they are loaded.
 *
 * One transaction covers it, and a second run finds no old setting and changes nothing.
 */
final class V343FinishedOutputValues implements MigrationStep
{
    public const string OLD_SETTING = 'tasks.default_auto_accept';
    public const string NEW_SETTING = 'tasks.default_finished_output';

    private const string INSTALL = 'install';
    private const string ALWAYS_WAIT = 'always-wait';

    /** A setting value that reads as off, lowercased and trimmed. */
    private const string OFF = "('0', 'false', 'off', 'no', '')";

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
        return 'Giving the Finished Output setting the value the Auto-accept Output setting had';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists('app_settings', 'setting_key')) {
            return Result::success('No settings table holds the Auto-accept Output setting.', LogLevel::Debug)->withCategory($category);
        }
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $runner = new SqliteStatementRunner($db, $logger);
        $statements = [
            // A row of the new setting, which no install has yet, keeps its value, and the old row goes.
            "UPDATE app_settings
                SET setting_key = '" . self::NEW_SETTING . "',
                    setting_value = CASE WHEN lower(trim(setting_value)) IN " . self::OFF . " THEN '" . self::ALWAYS_WAIT . "' ELSE '" . self::INSTALL . "' END
                WHERE setting_key = '" . self::OLD_SETTING . "'
                  AND NOT EXISTS (SELECT 1 FROM app_settings n WHERE n.setting_key = '" . self::NEW_SETTING . "')",
            "DELETE FROM app_settings WHERE setting_key = '" . self::OLD_SETTING . "'",
        ];
        foreach ($statements as $sql) {
            $done = $runner->execute($sql, [], 'Move the Auto-accept Output setting to Finished Output', $category);
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not move the Auto-accept Output setting: ' . $done->getMessage())->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('The Auto-accept Output setting is the Finished Output setting.', LogLevel::Debug)->withCategory($category);
    }
}

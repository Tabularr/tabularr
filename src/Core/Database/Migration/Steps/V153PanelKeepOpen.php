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
 * v152 to v153: the library drawer's Keep Open, `ui.library_drawer_keep_open`, folds into the
 * media panel's, `ui.media_panel_sheet_keep_open`, since the drawer and the sheet are one lower
 * part with one pin.
 *
 * The pin is on when either was. A live library row that PHP's `Cast::toBool()` reads as true
 * turns the panel's row on, and with no panel row the library row becomes it. The old row goes
 * either way.
 */
final class V153PanelKeepOpen implements MigrationStep
{
    private const string OLD_KEY = 'ui.library_drawer_keep_open';

    private const string NEW_KEY = 'ui.media_panel_sheet_keep_open';

    public function targetVersion(): int
    {
        return 153;
    }

    public function describe(): string
    {
        return 'Folding the library drawer\'s Keep Open into the media panel\'s';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $statements = [
            "UPDATE app_settings SET setting_value = '1', deleted_at = NULL, updated_at = CURRENT_TIMESTAMP
             WHERE setting_key = :new_key
               AND EXISTS (SELECT 1 FROM app_settings
                           WHERE setting_key = :old_key AND deleted_at IS NULL
                             AND lower(trim(setting_value)) IN ('1', 'true', 'yes', 'on'))",
            // `setting_key` is unique across deleted rows too, so the rename runs only when no
            // row of the new key exists in any state.
            'UPDATE app_settings SET setting_key = :new_key, updated_at = CURRENT_TIMESTAMP
             WHERE setting_key = :old_key
               AND NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = :new_key)',
            'DELETE FROM app_settings WHERE setting_key = :old_key',
        ];
        $changed = 0;
        foreach ($statements as $sql) {
            $ran = $this->run($db, $sql);
            if ($ran->isFailure()) {
                $db->exec('ROLLBACK');
                return $ran;
            }
            $changed += (int) $ran->getValue();
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        $logger->info(sprintf('Folded the library drawer\'s Keep Open into the media panel\'s, %d row changes.', $changed), LogCategory::forClass(self::class));
        return Result::success('The media panel has one Keep Open.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs one statement over both keys and returns how many rows it changed.
     *
     * @return Result<int>
     */
    private function run(SqliteConnection $db, string $sql): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the Keep Open migration: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $statement->bindValue(':old_key', self::OLD_KEY, SQLITE3_TEXT);
        $statement->bindValue(':new_key', self::NEW_KEY, SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not migrate the library drawer\'s Keep Open: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        return Result::successWithInt($changed, 'Migrated the library drawer\'s Keep Open.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

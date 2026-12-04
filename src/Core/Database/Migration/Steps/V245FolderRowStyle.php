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
 * v244 to v245: Dim Folder Rows, `ui.dim_folder_rows`, becomes Folder Row Style,
 * `ui.folder_row_style`, a choice of four looks.
 *
 * A stored value PHP's settings reader reads as true becomes `dim`, and any other becomes
 * `normal`, so each installation keeps the look it had. A row already under the new key wins,
 * and the old row goes either way.
 */
final class V245FolderRowStyle implements MigrationStep
{
    public const string OLD_KEY = 'ui.dim_folder_rows';

    public const string NEW_KEY = 'ui.folder_row_style';

    public function targetVersion(): int
    {
        return 245;
    }

    public function describe(): string
    {
        return 'Turning Dim Folder Rows into Folder Row Style';
    }

    /**
     * The key and value a settings bundle row takes on this installation. A bundle written
     * before v245 names Dim Folder Rows, which becomes the style it stood for.
     *
     * @return array{string, string}
     */
    public static function currentSetting(string $key, string $value): array
    {
        if ($key !== self::OLD_KEY) {
            return [$key, $value];
        }

        return [self::NEW_KEY, self::isOn($value) ? 'dim' : 'normal'];
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $statements = [
            // `setting_key` is unique across deleted rows too, so the rename runs only when no
            // row of the new key exists in any state.
            "UPDATE app_settings
             SET setting_key = :new_key,
                 setting_value = CASE WHEN lower(trim(setting_value)) IN ('1', 'true', 'yes', 'on') THEN 'dim' ELSE 'normal' END,
                 updated_at = CURRENT_TIMESTAMP
             WHERE setting_key = :old_key
               AND NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = :new_key)",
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

        $logger->info(sprintf('Turned Dim Folder Rows into Folder Row Style, %d row changes.', $changed), LogCategory::forClass(self::class));
        return Result::success('Folder rows keep the look they had.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether a stored switch reads as on, as the settings reader reads it. */
    private static function isOn(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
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
            return Result::databaseFailure('Could not prepare the Folder Row Style migration: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $statement->bindValue(':old_key', self::OLD_KEY, SQLITE3_TEXT);
        $statement->bindValue(':new_key', self::NEW_KEY, SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not migrate Dim Folder Rows: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        return Result::successWithInt($changed, 'Migrated Dim Folder Rows.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

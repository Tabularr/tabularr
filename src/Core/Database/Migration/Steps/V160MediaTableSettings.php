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
 * v159 to v160: the library page's settings move from `media_browser.*` to `media_table.*`,
 * because the page is called Media Table.
 *
 * Every row under the old prefix takes the new one, deleted rows included, so the unique
 * `setting_key` index never holds both. A row whose new key already exists is dropped.
 */
final class V160MediaTableSettings implements MigrationStep
{
    public const string OLD_PREFIX = 'media_browser.';

    public const string NEW_PREFIX = 'media_table.';

    public function targetVersion(): int
    {
        return 160;
    }

    public function describe(): string
    {
        return 'Moving the Media Table settings to their own name';
    }

    /**
     * The key a setting has since v160. A settings bundle written before the move carries the
     * old key, and its import reads it through here.
     */
    public static function currentKey(string $key): string
    {
        return str_starts_with($key, self::OLD_PREFIX)
            ? self::NEW_PREFIX . substr($key, strlen(self::OLD_PREFIX))
            : $key;
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $statements = [
            'DELETE FROM app_settings
             WHERE substr(setting_key, 1, :old_length) = :old_prefix
               AND EXISTS (SELECT 1 FROM app_settings AS moved
                           WHERE moved.setting_key = :new_prefix || substr(app_settings.setting_key, :old_length + 1))',
            'UPDATE app_settings
             SET setting_key = :new_prefix || substr(setting_key, :old_length + 1), updated_at = CURRENT_TIMESTAMP
             WHERE substr(setting_key, 1, :old_length) = :old_prefix',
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

        $logger->info(sprintf('Moved the Media Table settings to their own name, %d row changes.', $changed), LogCategory::forClass(self::class));
        return Result::success('The Media Table settings carry its name.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs one statement over the two prefixes and returns how many rows it changed.
     *
     * @return Result<int>
     */
    private function run(SqliteConnection $db, string $sql): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the Media Table settings migration: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $statement->bindValue(':old_prefix', self::OLD_PREFIX, SQLITE3_TEXT);
        $statement->bindValue(':new_prefix', self::NEW_PREFIX, SQLITE3_TEXT);
        $statement->bindValue(':old_length', strlen(self::OLD_PREFIX), SQLITE3_INTEGER);
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not move the Media Table settings: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        return Result::successWithInt($changed, 'Moved the Media Table settings.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

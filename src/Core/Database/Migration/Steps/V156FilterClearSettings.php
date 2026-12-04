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
 * v155 to v156: the Clear Filters settings give way to the jump rules of
 * docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings".
 *
 * Two keys are renamed with their values, because "on" meant leaving the folder and the library
 * in both spellings. The four retired keys and the old spellings are deleted in every state.
 */
final class V156FilterClearSettings implements MigrationStep
{
    /** Old key to new key. */
    private const array RENAMES = [
        'ui.top_search_clear_filters' => 'ui.top_search_all_libraries',
        'path_nav.clear_filters_on_tag' => 'ui.tags_all_libraries',
    ];

    private const array RETIRED = [
        'path_nav.clear_filters_on_new_path',
        'path_nav.clear_filters_on_recent_path',
        'path_nav.clear_filters_on_favorite_path',
        'path_nav.clear_filters_on_switch_library',
    ];

    public function targetVersion(): int
    {
        return 156;
    }

    public function describe(): string
    {
        return 'Replacing the Clear Filters settings with the jump rules';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $changed = 0;
        foreach (self::RENAMES as $oldKey => $newKey) {
            // `setting_key` is unique across deleted rows too, so the rename runs only when no
            // row of the new key exists in any state.
            $ran = $this->run(
                $db,
                'UPDATE app_settings SET setting_key = :new_key, updated_at = CURRENT_TIMESTAMP
                 WHERE setting_key = :old_key
                   AND NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = :new_key)',
                [':old_key' => $oldKey, ':new_key' => $newKey],
            );
            if ($ran->isFailure()) {
                $db->exec('ROLLBACK');
                return $ran;
            }
            $changed += (int) $ran->getValue();
        }

        foreach ([...array_keys(self::RENAMES), ...self::RETIRED] as $key) {
            $ran = $this->run($db, 'DELETE FROM app_settings WHERE setting_key = :old_key', [':old_key' => $key]);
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

        $logger->info(sprintf('Replaced the Clear Filters settings with the jump rules, %d row changes.', $changed), LogCategory::forClass(self::class));
        return Result::success('The Clear Filters settings follow the jump rules.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs one statement with its key bindings and returns how many rows it changed.
     *
     * @param array<string, string> $keys
     * @return Result<int>
     */
    private function run(SqliteConnection $db, string $sql, array $keys): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the Clear Filters migration: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($keys as $name => $key) {
            $statement->bindValue($name, $key, SQLITE3_TEXT);
        }
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not migrate the Clear Filters settings: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        return Result::successWithInt($changed, 'Migrated the Clear Filters settings.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

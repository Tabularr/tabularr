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
 * v151 to v152: the Tdarr toggle `tasks.file_use.tdarr_enabled` becomes the choice
 * `tasks.file_use.processing_scope`.
 *
 * On becomes `queued`, which defers what the toggle deferred, and off becomes `off`. A value
 * counts as on when PHP's `Cast::toBool()` reads it as true. An existing `processing_scope`
 * row wins, and the old row goes either way. See docs/FILE_USE.md "Encoder queues".
 */
final class V152EncoderQueueScope implements MigrationStep
{
    private const string OLD_KEY = 'tasks.file_use.tdarr_enabled';

    private const string NEW_KEY = 'tasks.file_use.processing_scope';

    public function targetVersion(): int
    {
        return 152;
    }

    public function describe(): string
    {
        return 'Storing the encoder queue check as a choice in place of the Tdarr toggle';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        // `setting_key` is unique across deleted rows too, so the rename runs only when no
        // row of the new key exists in any state.
        $renamed = $this->run(
            $db,
            "UPDATE app_settings SET setting_key = :new_key,
                setting_value = CASE WHEN lower(trim(setting_value)) IN ('1', 'true', 'yes', 'on') THEN 'queued' ELSE 'off' END,
                updated_at = CURRENT_TIMESTAMP
             WHERE setting_key = :old_key
               AND NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = :new_key)",
        );
        if ($renamed->isFailure()) {
            $db->exec('ROLLBACK');
            return $renamed;
        }

        $dropped = $this->run($db, 'DELETE FROM app_settings WHERE setting_key = :old_key');
        if ($dropped->isFailure()) {
            $db->exec('ROLLBACK');
            return $dropped;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        $logger->info(sprintf('Moved %d Tdarr toggle row to the encoder queue check.', $renamed->getValue()), LogCategory::forClass(self::class));
        return Result::success('The encoder queue check is a stored choice.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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
            return Result::databaseFailure('Could not prepare the encoder queue check migration: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $statement->bindValue(':old_key', self::OLD_KEY, SQLITE3_TEXT);
        if (str_contains($sql, ':new_key')) {
            $statement->bindValue(':new_key', self::NEW_KEY, SQLITE3_TEXT);
        }
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not migrate the Tdarr toggle: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        return Result::successWithInt($changed, 'Migrated the Tdarr toggle.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

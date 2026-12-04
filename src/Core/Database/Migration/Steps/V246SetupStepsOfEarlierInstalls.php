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
 * v245 to v246: an installation with a library and no saved setup steps has every step saved.
 *
 * Setup marks a step on its rail only once the person saved it there, and an installation set
 * up before Setup kept that list has none, so every step read Not Set Up. Each step now shows
 * what its settings hold. An installation with no library was never set up, so it shows no
 * step set, as a new one does. A list in any state, deleted included, stays as it is.
 */
final class V246SetupStepsOfEarlierInstalls implements MigrationStep
{
    public const string KEY = 'setup.saved_steps';

    /** Every step but Summary, in rail order, as the list stood at v246. */
    public const string EVERY_STEP = '["welcome","connections","libraries","security","safety","automation","first-scan"]';

    public function targetVersion(): int
    {
        return 246;
    }

    public function describe(): string
    {
        return 'Counting every setup step as saved on an installation set up earlier with a library';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // The unique index on `setting_key` comes with the closing schema sweep, after the
        // steps, so the insert looks for a row in any state itself. A library is what the
        // first run sets up, so without one the Get Started notice and Setup agree.
        $statement = $db->prepare(
            "INSERT INTO app_settings (setting_key, setting_value, created_at, updated_at)
             SELECT :setting_key, :setting_value, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
             WHERE NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = :setting_key)
               AND EXISTS (SELECT 1 FROM libraries WHERE kind = 'library' AND deleted_at IS NULL)",
        );
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the saved setup steps: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $statement->bindValue(':setting_key', self::KEY, SQLITE3_TEXT);
        $statement->bindValue(':setting_value', self::EVERY_STEP, SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not save the setup steps: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        $logger->info(sprintf('Saved every setup step where an earlier setup added a library, %d row changes.', $changed), LogCategory::forClass(self::class));
        return Result::success('Setup shows each step as its settings stand.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

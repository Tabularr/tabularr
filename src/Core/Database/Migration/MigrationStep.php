<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * One versioned, forward-only migration of the main library database.
 *
 * The runner in {@see \App\Core\Database\Migration\SchemaMigrator} applies, in ascending
 * order, every step whose {@see targetVersion()} exceeds the database's current
 * `PRAGMA user_version`, stamping the version after each one so a crash resumes at the next
 * step rather than replaying from the start.
 *
 * A step performs only its incremental change. It stamps no `user_version` and attaches no
 * sibling database, because the runner owns both. It reports success or failure as a
 * {@see Result}, and a failure tells the runner not to stamp, so the next boot retries the
 * step. Every step is therefore idempotent.
 */
interface MigrationStep
{
    /**
     * The schema version this step brings the database to. The runner applies the step only
     * when the database's current `user_version` is below this, and stamps this value on
     * success.
     */
    public function targetVersion(): int;

    /**
     * The name of the step, which says what Tabularr is doing while the step runs.
     *
     * The Updating the Database page shows it after "Step N of M:" while the step runs, and
     * after "Failed while" when the step failed, and the runner's error line quotes it. It
     * starts with the -ing form of a verb, such as "Recording which new subtitles a person
     * ignored", so it reads as what Tabularr is doing rather than as a request to the person,
     * and it has no closing period. `MigrationStepNamesTest` holds every step to that form.
     */
    public function describe(): string;

    /**
     * Applies the step against the given connection. It is idempotent, and it stamps no
     * `user_version` and attaches no sibling database, because the runner owns both.
     *
     * @return Result<null> success, or a `*Failure()` that tells the runner to skip
     *                      stamping so the next boot retries.
     */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result;
}

<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * One versioned, forward-only migration of runtime.db, run by {@see RuntimeSchemaMigrator}.
 *
 * A step performs only its incremental change against the attached `runtime` schema and is
 * idempotent. It stamps no `runtime.user_version`, because the runner stamps its target after
 * it succeeds, and a failure leaves the version where it was so the next boot retries.
 */
interface RuntimeMigrationStep
{
    /** The runtime schema version this step brings runtime.db to. */
    public function targetVersion(): int;

    /**
     * The name of the step, which says what Tabularr is doing while the step runs.
     *
     * The runner's error line quotes it, and it reads like the names of the steps of the main
     * database, which the Updating the Database page shows: it starts with the -ing form of a
     * verb, such as "Recording the files a scan could not read", and it has no closing period.
     * `MigrationStepNamesTest` holds every step to that form.
     */
    public function describe(): string;

    /**
     * Applies the step through the main connection that has runtime.db attached.
     *
     * @return Result<null>
     */
    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result;
}

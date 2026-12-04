<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/**
 * Adds `track_revert_json` to `runtime.job_files`, the old track properties an in-place edit
 * changed, which File History's Restore writes back.
 */
final class R37JobFileTrackReverts implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 37;
    }

    public function describe(): string
    {
        return 'Keeping the track properties an in-place edit changed';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->addColumnIfMissing($main, 'job_files', 'track_revert_json', 'TEXT')) {
            return Result::databaseFailure('Could not add runtime.job_files.track_revert_json: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * Moves `runtime.job_settings` into the main database's `job_settings`, and names the JSON
 * column `job_files.trash_files_json`.
 *
 * A staged output's Accept reads the options its staging run recorded, so the record is not
 * losable and belongs beside its job. V94 creates the main table. The copy commits before the
 * runtime table is dropped, because the two files do not commit atomically, and a copy that
 * runs again skips the rows it already moved. A record whose job is gone is not copied. The
 * step fails and retries on the next boot while the main database is still below V94.
 */
final class R18JobSettingsToMain implements RuntimeMigrationStep
{
    private const string CATEGORY = self::class;

    public function targetVersion(): int
    {
        return 18;
    }

    public function describe(): string
    {
        return 'Moving the run settings into the main database';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $runtimeTable = (int) $main->querySingle(
            "SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'job_settings'",
        );
        if ($runtimeTable === 1) {
            $moved = $this->moveSettings($main, $logger);
            if ($moved->isFailure()) {
                return $moved;
            }
        }

        if ($ddl->columnExists($main, 'job_files', 'trash_files')
            && !$main->exec('ALTER TABLE "runtime"."job_files" RENAME COLUMN trash_files TO trash_files_json')) {
            return Result::databaseFailure('Could not rename job_files.trash_files: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Run settings moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * A main database with no `jobs` table has no job a record could belong to, so nothing
     * is copied from it.
     *
     * @return Result<null>
     */
    private function moveSettings(SqliteConnection $main, LoggerInterface $logger): Result
    {
        $mainTables = (int) $main->querySingle(
            "SELECT COUNT(*) FROM \"main\".sqlite_master WHERE type = 'table' AND name IN ('jobs', 'job_settings')",
        );
        $hasJobs = (int) $main->querySingle(
            "SELECT COUNT(*) FROM \"main\".sqlite_master WHERE type = 'table' AND name = 'jobs'",
        ) === 1;
        if (!$hasJobs) {
            if (!$main->exec('DROP TABLE "runtime"."job_settings"')) {
                return Result::databaseFailure('Could not drop runtime.job_settings: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }

            return Result::success('No jobs to keep run settings for.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($mainTables !== 2) {
            return Result::databaseFailure('The main database has no job_settings table yet, so the run settings stay in runtime.db until it is migrated.')
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if (!$main->exec('INSERT OR IGNORE INTO "main"."job_settings" (job_id, settings_json, created_at)
                SELECT s.job_id, s.settings_json, s.created_at FROM "runtime"."job_settings" s
                 WHERE EXISTS (SELECT 1 FROM "main"."jobs" j WHERE j.id = s.job_id)')) {
            return Result::databaseFailure('Could not copy the run settings: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $copied = $main->changes();

        if (!$main->exec('DROP TABLE "runtime"."job_settings"')) {
            return Result::databaseFailure('Could not drop runtime.job_settings: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->verbose(sprintf('Moved %s into the main database.', CountFormatter::withNoun($copied, 'run settings record', 'run settings records')), LogCategory::forClass(self::CATEGORY));

        return Result::success('Run settings copied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}

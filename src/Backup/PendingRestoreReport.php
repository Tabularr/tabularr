<?php

declare(strict_types=1);

namespace App\Backup;

use App\Core\Database\LandedRestoreFile;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Scheduling\ScheduleRealigner;

/**
 * Finishes the reporting half of a restore that had to be split across a restart.
 *
 * This is a boot step. On Windows a restore cannot replace the database while the app is
 * running, so the incoming file is parked and {@see SqliteFileSwap::applyPending()} swaps
 * it in from {@see MainDatabase}'s constructor. The response the user saw therefore said
 * the restore was staged and the app restarting, and it could not say what landed, because
 * nothing had. This runs on the boot that landed it and produces the report the in-place
 * path produces inline.
 *
 * It is the sibling of {@see PendingConfigRestore} and runs immediately after it, for a
 * reason beyond symmetry: applying the backup's config writes the `libraries` and
 * `connections` tables, and the report counts those. A report produced first shows the
 * pre-restore library set beside restored media rows, which is the mismatch this area of
 * the code exists to end.
 *
 * The file is the handshake. `applyPending()` renames the parked report into
 * {@see SqliteFileSwap::applicableReportPath()} only when the swap succeeded, so the
 * existence of that file is the fact this class cannot establish for itself: the restored
 * database is the live one. A swap refused again leaves the report parked under its other
 * name and this does nothing, which keeps the app from announcing a restore that has not
 * happened.
 *
 * Realigning the schedules belongs here too. The restored `schedules` rows carry due times
 * from backup time, all of them in the past. The in-place path pushes them forward in the
 * request that performed the restore, and on this path there is no such request, so without
 * this the scheduler's first tick after the restart fires every one of them. See
 * {@see ScheduleRealigner} for what that costs and for the bug report that named it. Every
 * thread and process of that boot waits here until it is done, so the background runner never
 * reads the schedules before. {@see LandedRestoreFile} says how.
 */
class PendingRestoreReport
{
    public function __construct(
        private readonly MainDatabase      $mainDatabase,
        private readonly RestoreReportService $restoreReportService,
        private readonly ScheduleRealigner    $scheduleRealigner,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
    ) {}

    /**
     * Promote a waiting report, if there is one.
     *
     * @return Result<bool> whether a report was promoted. A failure here is logged and is
     *                      never fatal, because the database restore already succeeded and
     *                      a boot must not be refused over a dialog.
     */
    public function promoteIfPending(): Result
    {
        $dbPath = $this->mainDatabase->getDatabasePath();

        return LandedRestoreFile::apply($dbPath, SqliteFileSwap::applicableReportPath($dbPath), $this->promote(...))
            // The overwhelming majority of boots. One is_file() on the hot path.
            ?? Result::successWithBool(false, 'Nothing waiting.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<bool> */
    private function promote(string $raw): Result
    {
        $payload = Json::decodeValue($raw, $jsonError);
        if (!is_array($payload)) {
            $this->logger->error('The pending restore report is invalid: ' . ($jsonError ?? 'Expected an object.'), LogCategory::forClass(self::class));
            return Result::successWithBool(false, 'Waiting report was not readable.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<string, mixed> $payload */
        $outcome = RestoreOutcome::fromArray($payload);

        /** @var list<string> $notes */
        $notes = [];
        $realigned = $this->scheduleRealigner->realignOverdue()->log($this->resultHandler, __METHOD__);
        if ($realigned->isFailure()) {
            $notes[] = 'Scheduled tasks could not be realigned after the restore, so one run of each may '
                . 'start shortly.';
        }

        $stored = $this->restoreReportService
            ->store($outcome->landedWith($realigned->isSuccess() ? $realigned->getValue() : [], $notes))
            ->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return Result::successWithBool(false, 'The restore report could not be stored.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool(
            true,
            'The restore that was waiting at boot is applied; its report is ready.',
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }
}

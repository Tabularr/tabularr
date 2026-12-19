<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Scheduling\Models\ScheduleCadence;

/**
 * Brings the weekly Optimize Databases schedule forward after an upgrade that left free
 * space inside the database file.
 *
 * A rebuilding migration copies a table, drops the original and renames. The file grows by
 * the new table, the old one's pages go on the freelist, and only a `VACUUM` returns them
 * to the disk. V72 did that on the reference library, taking the file from 5.86 GB to
 * 7.43 GB with 1.46 GB free inside it. The upgrade is correct and nothing leaked, but the
 * weekly schedule can be up to seven days out, and a week at 7 GB is a week of a user
 * looking at a number that has no explanation on the disk.
 *
 * It moves the schedule to the next time its own time of day comes round, which is the first
 * night after the upgrade at 00:30 as seeded, rather than waiting for the next Monday. That is
 * the quiet window the row was given, so this does not violate {@see ScheduleSeeder}'s rule
 * that a VACUUM is never chained onto an upgrade, a scan, a purge or a large ingest. The lock
 * still lands at the time of day the user put it, and the backup at 01:00 waits in the queue
 * for it, as it does every Monday. Only the wait changes, and the run after it
 * is on the schedule's own days again. The Schedules page says why that one run is not on a
 * Monday.
 *
 * It never enables a disabled row, never runs a task and never pushes a schedule later.
 * A user who turned the schedule off has said what they want, and the repository's own
 * statement is what makes the direction one-way.
 */
class DatabaseOptimizeExpediter
{
    /** The seeded schedule this acts on. It is the only one a rebuilt table concerns. */
    private const string SYSTEM_KEY = 'database-optimize';

    public function __construct(
        private readonly ScheduleRepository $scheduleRepository,
        private readonly ResultHandler      $resultHandler,
        private readonly ByteFormatter      $byteFormatter,
        private readonly LoggerInterface    $logger,
        private readonly ScheduleClock      $scheduleClock,
    ) {}

    /**
     * Acts on the free space a schema upgrade just made, if there is enough of it.
     *
     * @param int $freedBytes What the upgrade added to the freelist, from
     *                        {@see \App\Core\Database\Migration\SchemaMigrator::upgradeFreedBytes()}.
     * @return Result<bool> True when the schedule moved.
     */
    public function expediteAfterUpgrade(int $freedBytes): Result
    {
        if ($freedBytes < SettingsRegistry::MIGRATION_OPTIMIZE_EXPEDITE_MIN_BYTES) {
            return $this->notMoved('The upgrade freed too little to bring a VACUUM forward for.');
        }

        // Asked before it is read, because a missing row is the ordinary state on an install
        // whose scheduler has not run yet, and getBySystemKey() reports that as a failure with
        // a warning. A boot is not the place to log one for something that is not wrong.
        $existsResult = $this->scheduleRepository->existsBySystemKey(self::SYSTEM_KEY)
            ->log($this->resultHandler, __METHOD__);
        if ($existsResult->isFailure()) {
            return $existsResult;
        }
        if (!$existsResult->getValue()) {
            return $this->notMoved(NameMark::fromStars('There is no *Optimize Databases* schedule to bring forward yet.'));
        }

        $scheduleResult = $this->scheduleRepository->getBySystemKey(self::SYSTEM_KEY)
            ->log($this->resultHandler, __METHOD__);
        if ($scheduleResult->isFailure()) {
            return $scheduleResult;
        }

        $schedule = $scheduleResult->getValue();
        if (!$schedule->enabled) {
            return $this->notMoved(NameMark::fromStars('The *Optimize Databases* schedule is disabled.'));
        }

        // One day at the row's own anchor time, which is the next occurrence of the time of day
        // the schedule already runs at. The row's cadence is left alone: this writes
        // next_due_at and nothing else, so the run after this one is on its own weekday again.
        $nextSlot = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, $schedule->anchorTime);
        $nextDueAt = $nextSlot->nextDueUtcAfter($this->scheduleClock->now());

        $moveResult = $this->scheduleRepository->bringNextDueForward($schedule->id, $nextDueAt)
            ->log($this->resultHandler, __METHOD__);
        if ($moveResult->isFailure()) {
            return $moveResult;
        }

        if ($moveResult->getValue()) {
            $this->logger->verbose(sprintf(
                NameMark::fromStars('A schema upgrade left %s free inside the database, so *Optimize Databases* is ')
                . 'due at %s UTC instead of on its next regular day.',
                $this->byteFormatter->format($freedBytes),
                $nextDueAt,
            ), LogCategory::forClass(self::class));
        }

        return $moveResult;
    }

    /**
     * A success that changed nothing, with the reason in the message.
     *
     * @return Result<bool>
     */
    private function notMoved(string $message): Result
    {
        /** @var Result<bool> $result */
        $result = Result::successWithBool(false, $message, LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));

        return $result;
    }
}

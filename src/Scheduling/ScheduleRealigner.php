<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Scheduling\Models\Schedule;

/**
 * Push every already-due schedule forward to its next occurrence from now, without running
 * it.
 *
 * It exists because a restore is not an outage. `schedules.next_due_at` lives in
 * `tabularr.db`, so restoring a backup replaces the whole due-time ledger with the one
 * current when the backup was taken. Every row in it is then in the past, and a three-day-old
 * backup lands every system schedule three days overdue.
 *
 * {@see SchedulingDuty} reads that ledger on its next tick, at most 30 seconds later, and it
 * is built to catch up: an overdue schedule fires once and realigns. That is right for a
 * machine switched off over the weekend and wrong here. Nothing was missed, because the
 * clock did not move and the ledger did. The result, reported in production on 2026-08-14,
 * is that the first thing the app does after restoring a backup is take a database backup,
 * because `database-backup` is one of the overdue rows and its output appears on the page
 * the restore was started from. `library-scan`, `scan-and-update`, `deep-scan-and-update`,
 * `maintenance` and `update-check` all fire in the same tick, and the backup is merely the
 * visible one. This class never enumerates them. It realigns whatever the ledger holds,
 * which is why adding a schedule needs no change here.
 *
 * A restore therefore realigns rather than catching up. That is the rule the settings-bundle
 * importer follows, recomputing next_due_at on import. See
 * {@see \App\Backup\SettingsBundle\SettingsBundleService::exportSchedules()}. The database restore
 * needs to do the same thing to the ledger it replaces wholesale.
 *
 * Leaving it to the scheduler costs a full library scan and a full 5.9 GB backup, on a
 * machine a minute past a restore with nothing new to scan. The work is not merely early.
 * It is work the backup proves was done.
 *
 * The next-occurrence math is not reimplemented here.
 * {@see \App\Scheduling\Models\ScheduleCadence} owns it, as everywhere else, and this class
 * decides only which rows to ask it about.
 */
class ScheduleRealigner
{
    public function __construct(
        private readonly ScheduleRepository $scheduleRepository,
        private readonly ResultHandler      $resultHandler,
        private readonly LoggerInterface    $logger,
        private readonly ScheduleClock      $scheduleClock,
    ) {}

    /**
     * Realign every schedule whose recorded due time has already passed.
     *
     * A disabled row is realigned too. A disabled schedule cannot fire, but it can be
     * switched on, and one carrying a due time from three days ago fires the instant it is.
     * That is the same surprise, a tick later rather than a tick after the restore.
     *
     * @return Result<list<string>> the names of the schedules that were moved, in table
     *                              order, so a caller can say which ones rather than only
     *                              how many
     */
    public function realignOverdue(): Result
    {
        $listed = $this->scheduleRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            // A restored database can be a schema behind, in which case `schedules` may not
            // have the shape this build reads. That is not fatal. The restore succeeded,
            // and the caller reports this as a note rather than as a failed restore.
            return Result::databaseFailure(
                'Could not read the schedules to realign them: ' . $listed->getMessage(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        $now = $this->scheduleClock->now();
        $nowTs = time();
        $realigned = [];

        /** @var Schedule $schedule */
        foreach ($listed->getValue() as $schedule) {
            $dueTs = DbClock::parse($schedule->nextDueAt);
            // An unparseable due time is realigned as well. The scheduler skips such a row
            // forever, so writing a real one is a repair.
            if ($dueTs !== null && $dueTs > $nowTs) {
                continue;
            }

            $nextDue = $schedule->cadence()->nextDueUtcAfter($now);
            $advanced = $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue)
                ->log($this->resultHandler, __METHOD__);
            if ($advanced->isFailure()) {
                // One row that would not move is not a reason to leave the rest overdue.
                $this->logger->warning(
                    'Could not realign "' . LogText::name($schedule->scheduleName) . '": ' . $advanced->getMessage(),
                    LogCategory::forClass(self::class),
                );
                continue;
            }

            $realigned[] = $schedule->scheduleName;
        }

        if ($realigned !== []) {
            $this->logger->verbose(
                'Realigned ' . CountFormatter::withNoun(count($realigned), 'overdue schedule', 'overdue schedules') . ' so the restore does not '
                . 'set off the work they missed: ' . implode(', ', $realigned) . '.',
                LogCategory::forClass(self::class),
            );
        }

        /** @var Result<list<string>> $result */
        $result = Result::successWithArray(
            $realigned,
            'Realigned ' . CountFormatter::withNoun(count($realigned), 'overdue schedule', 'overdue schedules') . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));

        return $result;
    }
}

<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\RunnerStartupWait;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Scheduling\Models\Schedule;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Jobs\TaskJobRepository;
use DateTimeImmutable;

/**
 * The scheduling half of the background runner. It enqueues and never executes: when a
 * schedule is due it fires the schedule's task through the normal task engine, going
 * through {@see ScheduledTaskLauncher} to TaskHandler::launch, and a short-lived
 * task-worker subprocess does the heavy work. One pass reads a few rows and compares
 * timestamps, so it never accumulates memory.
 *
 * {@see \App\Core\Background\BackgroundRunner} owns the loop, the leader lease and the
 * recycle caps. What is left here is the tick, and it does four things.
 *
 * It catches up once and skips an overlap. An overdue schedule fires once, and its next run
 * is the next of its own days after now. When its previous run is still active the tick is
 * skipped and next_due_at still advances, so a wedged job never causes a storm of launches.
 *
 * It delays the catch-up for a missed schedule. An occurrence whose due time predates this
 * process's boot by more than {@see SettingsRegistry::SCHEDULE_MISSED_GRACE_SECONDS} was
 * missed while the app was down, and its make-up run is held for
 * {@see SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS}, dropped when the next
 * regular run is imminent, and skipped when the user has turned
 * `schedules.run_missed_on_startup` off. An occurrence falling due after boot, or inside the
 * grace before it, is not missed. One inside the grace before the first runner of a new launch
 * of the server started waits for the end of the startup wait, and every other one fires at
 * once. An occurrence from before the schedule existed was never one of its runs and is never
 * made up. See {@see fireDueOrHold()} for why the hold of a missed one is kept in memory rather
 * than written to next_due_at.
 *
 * It fires an occurrence once. {@see fireDue()} claims the occurrence by moving next_due_at
 * on from the value it read before it launches anything, so a runner that replaced this
 * one, or starts after this one died mid-launch, finds the occurrence taken.
 *
 * It resumes the queue. Each tick first reconciles orphaned jobs and drains the queue
 * through {@see TaskHandler::resumePendingJobs()}, so a pending job left by a reboot is
 * picked up without a web request or a due schedule. That is still enqueuing, because the
 * drain only spawns worker subprocesses.
 *
 * It releases idle memory. Each tick offers the web tier a chance to hand its caches back
 * through {@see IdleMemoryReleaser}. This loop is the only part of the app that is both
 * always alive and outside the web workers, which is what observing their idleness
 * requires.
 */
class SchedulingDuty implements BackgroundDuty
{
    /** How often a pass actually does anything. The host may call tick() more often. */
    private const int TICK_SECONDS = 30;

    /** How long a schedule whose run has no memory to start in waits before it is asked about again. */
    private const int ASK_FOR_MEMORY_SECONDS = 60;

    private ?float $lastTickAt = null;
    private bool $seeded = false;

    /**
     * Schedule ids whose "held" breadcrumb has already been written by this process.
     *
     * The hold spans an hour of 30-second passes. A line per held schedule per pass would
     * be the same flood the rate-limiter branch above stays silent to avoid.
     *
     * @var array<int, true>
     */
    private array $heldSchedulesLogged = [];

    /** When this process started, which divides a missed occurrence from a due one. */
    private readonly int $bootTs;

    private readonly float $bootMonotonicAt;

    /**
     * $bootTs exists for the tests, which need to place a schedule on either side of the
     * boot instant. The runner never passes it. PHP-DI's reflection autowiring skips an
     * optional parameter outright, so leaving it last and optional keeps the container from
     * having to know about it. Config above is required for the opposite reason, so that it
     * is injected.
     */
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly ScheduleRepository    $scheduleRepository,
        private readonly ScheduleSeeder        $scheduleSeeder,
        private readonly ScheduledTaskLauncher $scheduleLauncher,
        private readonly TaskJobRepository     $taskJobRepository,
        private readonly TaskHandler           $taskHandler,
        private readonly IdleMemoryReleaser    $idleMemoryReleaser,
        private readonly TitleTagSyncScheduleSkips $tagSyncSkips,
        private readonly Config                $config,
        private readonly ResultHandler         $resultHandler,
        private readonly LoggerInterface       $logger,
        private readonly AutomaticScheduleInterval $automaticInterval,
        private readonly ScanScheduleSkips $scanSkips,
        private readonly RecentChangesScheduleSkips $recentChangesSkips,
        private readonly DetailedMediaInfoScheduleSkips $detailedMediaInfoSkips,
        private readonly ScheduleClock         $scheduleClock,
        private readonly ConfigSettingsHydrator $hydrator,
        private readonly RemovedTaskSchedules  $removedTasks,
        private readonly UnschedulableTaskSchedules $unschedulable,
        private readonly RunnerStartupWait     $startupWait,
        ?int                                   $bootTs = null,
    ) {
        $this->bootTs = $bootTs ?? time();
        $this->bootMonotonicAt = $this->monotonicClock->now();
    }

    public function name(): string
    {
        return 'scheduling';
    }

    public function secondsUntilNextTick(): int
    {
        if ($this->lastTickAt === null) {
            return 0;
        }

        return (int) ceil(max(0, self::TICK_SECONDS - ($this->monotonicClock->now() - $this->lastTickAt)));
    }

    /**
     * One scheduling pass. It resumes any pending work, then fires every enabled schedule
     * that is due now. It is rate-limited to {@see TICK_SECONDS}. The host paces the loop
     * for whichever duty needs it soonest, so this one is called more often than it needs
     * to run and declines.
     *
     * @return Result<null>
     */
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            // This returns a Success with an empty message, deliberately silent. The watch
            // duty paces the host at about one pass per second, so this branch is taken 29
            // times out of 30 and says only that the rate limiter works. Logging it costs
            // about 86,000 lines a day and buries the breadcrumbs that do say something.
            // "Pass complete." below, once per TICK_SECONDS, is this duty's liveness flag,
            // and because the host is single-threaded it is the whole runner's.
            return Result::success();
        }
        $this->lastTickAt = $this->monotonicClock->now();

        // Ensure the built-in system schedules exist. The seed is idempotent and never
        // overwrites. It runs on the first pass alone, because repeating it every 30
        // seconds would be a write path for nothing.
        if (!$this->seeded) {
            $this->seeded = true;
            $this->scheduleSeeder->ensureSystemSchedules()->log($this->resultHandler, __METHOD__);
        }

        $this->taskHandler->resumePendingJobs();

        // Hand the web tier's caches back once nobody is using the app. This lives in the
        // tick rather than in a task for two reasons. A 30-minute idle valve needs a
        // cadence in minutes, while Prune History and Logs runs once a day. And a task firing
        // every few minutes would write about 300 job rows a day into the task history for
        // work that is a no-op almost every time. It does not break the rule that the
        // scheduler enqueues and never executes, because that rule is about task work and
        // this is reconciliation of the same kind as the resumePendingJobs() call above.
        // Everything expensive sits behind two cheap short-circuits, the setting and then
        // one presence query.
        $this->idleMemoryReleaser->releaseIfIdle()->log($this->resultHandler, __METHOD__);

        $listResult = $this->scheduleRepository->listEnabled()->log($this->resultHandler, __METHOD__);
        if ($listResult->isFailure()) {
            return Result::success('Schedule list unavailable this pass.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The runner is one long process, and the due times below are read in
        // general.timezone, which a page may have saved since it started.
        $this->hydrator->hydrate($this->config)->log($this->resultHandler, __METHOD__);

        $now = $this->scheduleClock->now();
        $nowTs = $now->getTimestamp();

        // The setting governs schedules missed before this process existed, and every one of
        // those is fired or realigned within an hour of boot, so a later change has nothing
        // left to affect.
        $catchUpMissed = $this->config->settingBool('schedules.run_missed_on_startup');

        foreach ($listResult->getValue() as $schedule) {
            if ($this->turnOffIfUnschedulable($schedule)) {
                continue;
            }
            $dueTs = DbClock::parse($schedule->nextDueAt);
            if ($dueTs !== null && $dueTs > $nowTs) {
                $this->realignIfSetBack($schedule, $now, $dueTs - $nowTs);
                continue; // not due yet
            }
            if ($dueTs === null) {
                continue;
            }
            $this->fireDueOrHold($schedule, $now, $dueTs, $catchUpMissed);
        }

        return Result::success('Pass complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Turn off a person's schedule whose task can no longer run on one, and say so once as a
     * warning, which the Events page lists. It answers whether it did, so the pass leaves the
     * schedule alone. The row stays, because a person made it, and the Schedules page shows why
     * it is off. A schedule that cannot be turned off is still never launched, because
     * {@see ScheduledTaskLauncher} refuses it.
     */
    private function turnOffIfUnschedulable(Schedule $schedule): bool
    {
        $reason = $this->unschedulable->turnedOffReason($schedule);
        if ($reason === '') {
            return false;
        }
        $turnedOff = $this->scheduleRepository->setEnabled($schedule->id, false)->log($this->resultHandler, __METHOD__);
        if ($turnedOff->isSuccess()) {
            $this->logger->warning(sprintf('The schedule "%s" is turned off. %s', LogText::name($schedule->scheduleName), $reason), LogCategory::forClass(self::class));
        }

        return true;
    }

    /** Nothing is held between passes: no child process, no open handle. */
    public function shutdown(): void {}

    /**
     * Decide what a due schedule gets: fire now, hold, or realign without running.
     *
     * A schedule is missed when its due time predates this process's boot by more than
     * {@see SettingsRegistry::SCHEDULE_MISSED_GRACE_SECONDS}. A runner that was up would
     * have fired it within one tick, so the only way to still be holding one is that nothing
     * was running when the moment arrived. A due time inside the grace fell into a gap the
     * app made itself, such as a recycle or a restart, and is not missed. One that fell in the
     * grace before the first runner of this launch of the server started, as a restart or an
     * update just after a schedule's time leaves it, is queued now to start when the startup
     * wait ends, {@see SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS} after that start,
     * because nothing Tabularr starts by itself runs in the first minutes after it starts, and
     * the queued run shows on the Tasks page when it starts. One that a recycle within the
     * launch passed fires at once, as if the runner had been there. A due time after boot means
     * the app was there, so it fires as it always does.
     *
     * One other thing leaves a past due time and is not a miss, and
     * {@see \App\Web\Controllers\ScheduleController::restartCadenceIfOverdue()} handles it.
     * `enabled` and `next_due_at` are independent columns, so a schedule switched off for a
     * week comes back a week overdue, with the app up throughout and simply not running.
     * That controller re-times such a row the moment it is enabled, which is what keeps the
     * reading here honest. Without it a re-enabled schedule would be held for an hour and
     * told it was missed while the app was down.
     *
     * The hold is deliberately not written to next_due_at. Persisting it would survive a
     * restart, which sounds tidier and is the wrong behavior. During development the app
     * restarts every few minutes, and an in-memory hold that re-arms each time is what
     * stops an overnight backlog firing into a machine someone is working on. The visible
     * cost is a row that reads overdue on the Schedules page for up to an hour, which that
     * page explains.
     */
    private function fireDueOrHold(
        Schedule          $schedule,
        DateTimeImmutable $now,
        int               $dueTs,
        bool              $catchUpMissed,
    ): void {
        // Derived rather than passed alongside $now, because they are the same instant and
        // two adjacent int parameters holding different instants invite an argument swap no
        // type checker would catch.
        $nowTs = $now->getTimestamp();

        $launchStartTs = $this->launchStartTs();
        if ($dueTs < $launchStartTs && $dueTs >= $launchStartTs - SettingsRegistry::SCHEDULE_MISSED_GRACE_SECONDS) {
            $this->fireDue($schedule, $now, startDelaySeconds: $this->startupWait->secondsLeft());
            return;
        }
        if ($dueTs >= $this->bootTs - SettingsRegistry::SCHEDULE_MISSED_GRACE_SECONDS) {
            $this->fireDue($schedule, $now);
            return;
        }

        // setTimestamp() keeps $now's timezone, so the cadence math below runs in the same
        // zone as every other call. An anchored day cadence is bound to the wall clock.
        $freshDue = $schedule->cadence()->nextDueAfter($now->setTimestamp($this->bootTs));
        if ($freshDue->getTimestamp() <= $nowTs) {
            // A regular occurrence has come round since boot. This is no longer a make-up
            // run for the missed one, it is due, which is what keeps a fast user cadence
            // such as every 15 minutes running on time rather than frozen for an hour.
            $this->fireDue($schedule, $now);
            return;
        }

        // A due time from before the row was made is none of its runs. A restore, an import,
        // and the schema step that moved the seeded schedules each work out a due time from
        // now, so this holds only for a row that reached the table some other way, such as a
        // backup restored by copying the file while Tabularr was stopped.
        $createdTs = DbClock::parse($schedule->createdAt);
        if ($createdTs !== null && $dueTs < $createdTs) {
            $this->realign($schedule, $now, 'was due before it existed, so there is nothing to make up');
            return;
        }

        if (!$catchUpMissed) {
            $this->realign($schedule, $now, 'missed while offline — catch-up is turned off');
            return;
        }

        $releaseTs = $this->bootTs + SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS;
        if (($this->monotonicClock->now() - $this->bootMonotonicAt) < SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS) {
            $this->logHeldOnce($schedule, $releaseTs);
            return;
        }

        // The hold is over. Running the make-up now and again on cadence a few minutes
        // later would be the same work twice, so inside the dedup window the catch-up is
        // dropped and the schedule resumes on its own clock.
        $secondsToRegular = $schedule->cadence()->nextDueAfter($now)->getTimestamp() - $nowTs;
        if ($secondsToRegular <= SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DEDUP_WINDOW_SECONDS) {
            $this->realign($schedule, $now, sprintf(
                'missed while offline — skipping catch-up, next regular run is in %d min',
                (int) round($secondsToRegular / 60),
            ));
            return;
        }

        $this->logger->verbose(sprintf(
            'Running missed schedule "%s" now (was due %s UTC, held %d min after startup).',
            LogText::name($schedule->scheduleName),
            $schedule->nextDueAt,
            (int) round(SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS / 60),
        ), LogCategory::forClass(self::class));
        $this->fireDue($schedule, $now, ScheduledTaskLauncher::TRIGGER_CATCHUP);
    }

    /**
     * Advance next_due_at without running anything, for a missed occurrence that gets no
     * make-up run. Unlike the overlap skip this is not a deferral. The run is dropped and
     * the schedule is back on its regular clock.
     */
    private function realign(Schedule $schedule, DateTimeImmutable $now, string $reason): void
    {
        $nextDue = $schedule->cadence()->nextDueUtcAfter($now);
        $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue)->log($this->resultHandler, __METHOD__);
        $this->logger->verbose(sprintf(
            '"%s" %s. Next run %s UTC.',
            LogText::name($schedule->scheduleName),
            $reason,
            $nextDue,
        ), LogCategory::forClass(self::class));
    }

    /**
     * Moves a due time that lies farther ahead than the schedule's own next run.
     *
     * Every due time is computed from the clock when it is written, so it lies at most the
     * longest gap between two runs ahead, or on a start date still to come, and a daylight
     * saving change adds an hour. A wall clock that ran ahead and was set right leaves it
     * farther away, and the schedule would run nothing until the clock reached it, a year later
     * after a clock that was a year ahead. The next run from now is the time it would have had.
     * An Automatic schedule is measured by the interval it would take now.
     *
     * The cheap bound comes first, because this runs for every schedule on every pass, and only
     * a due time past it is compared with the calendar, which a start date ahead passes.
     */
    private function realignIfSetBack(Schedule $schedule, DateTimeImmutable $now, int $secondsAway): void
    {
        $slack = SettingsRegistry::SCHEDULE_CLOCK_SET_BACK_SLACK_SECONDS;
        if ($secondsAway <= $schedule->cadence()->longestGapMinutes() * 60 + $slack) {
            return;
        }
        $derived = null;
        if ($schedule->isAutomatic()) {
            $resolved = $this->automaticInterval->resolve($schedule)->log($this->resultHandler, __METHOD__);
            if ($resolved->isFailure()) {
                return;
            }
            $derived = $schedule->automaticCadence($resolved->getValue()->asInt());
        }
        $next = ($derived ?? $schedule->cadence())->nextDueAfter($now);
        if ($now->getTimestamp() + $secondsAway <= $next->getTimestamp() + $slack) {
            return;
        }

        $nextDue = DbClock::fromTimestamp($next->getTimestamp());
        $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derived)->log($this->resultHandler, __METHOD__);
        $this->logger->notice(sprintf(
            '"%s" was due %s UTC, farther away than its interval allows, so the clock was set back. Next run %s UTC.',
            LogText::name($schedule->scheduleName),
            $schedule->nextDueAt,
            $nextDue,
        ), LogCategory::forClass(self::class));
    }

    /**
     * A breadcrumb for a held schedule, at most once per schedule per process. The hold
     * spans about 120 passes, and this duty's log budget is why the rate-limiter branch in
     * tick() stays silent.
     */
    private function logHeldOnce(Schedule $schedule, int $releaseTs): void
    {
        if (isset($this->heldSchedulesLogged[$schedule->id])) {
            return;
        }
        $this->heldSchedulesLogged[$schedule->id] = true;

        $this->logger->verbose(sprintf(
            '"%s" was missed while Tabularr was down (due %s UTC). Holding its catch-up run until %s UTC.',
            LogText::name($schedule->scheduleName),
            $schedule->nextDueAt,
            DbClock::fromTimestamp($releaseTs),
        ), LogCategory::forClass(self::class));
    }

    /**
     * The time of day at which the first runner of this launch of the server started, which a
     * runner that a recycle started reads from {@see RunnerStartupWait} and the first runner is
     * itself. The interval since then is read on the monotonic clock, so a change of the time of
     * day since the start does not move it.
     */
    private function launchStartTs(): int
    {
        $firstStart = $this->startupWait->firstStart();
        $beforeBoot = $firstStart === null ? 0.0 : max(0.0, $this->bootMonotonicAt - $firstStart);

        return $this->bootTs - (int) round($beforeBoot);
    }

    /**
     * Fire a single due schedule, applying overlap-skip and catch-up-once. A run given
     * `$startDelaySeconds` is queued now and waits that long on its row, as a run that waits for
     * the end of the startup wait does.
     */
    private function fireDue(Schedule $schedule, DateTimeImmutable $now, string $triggerSource = ScheduledTaskLauncher::TRIGGER_SCHEDULE, int $startDelaySeconds = 0): void
    {
        // The catch-up runs once. The new due time is computed from now, so a long outage
        // collapses to a single run rather than a backlog.
        $derivedCadence = null;
        if ($schedule->isAutomatic()) {
            $resolved = $this->automaticInterval->resolve($schedule)->log($this->resultHandler, __METHOD__);
            if ($resolved->isSuccess()) {
                $derivedCadence = $schedule->automaticCadence($resolved->getValue()->asInt());
            }
        }
        $nextDue = ($derivedCadence ?? $schedule->cadence())->nextDueUtcAfter($now);

        // A schedule of a retired task never launches, and its row on the Schedules page says why.
        $removed = $this->removedTasks->reasonFor($schedule);
        if ($removed !== '') {
            $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derivedCadence)->log($this->resultHandler, __METHOD__);
            $this->logger->debug(sprintf('"%s": %s Next due %s UTC.', LogText::name($schedule->scheduleName), $removed, $nextDue), LogCategory::forClass(self::class));
            return;
        }

        // A schedule whose task needs a connection no usable one serves waits without a log
        // line, because nothing is wrong, and its row says what it needs.
        if ($this->unschedulable->connectionReason($schedule) !== '') {
            $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derivedCadence)->log($this->resultHandler, __METHOD__);
            return;
        }

        // A schedule whose preset sets an option its task refuses on a schedule waits, and its
        // row says which option, because changing the preset lets it run again.
        $optionSkip = $this->unschedulable->optionReason($schedule);
        if ($optionSkip !== '') {
            $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derivedCadence)->log($this->resultHandler, __METHOD__);
            $this->logger->verbose(sprintf('"%s": %s Next due %s UTC.', LogText::name($schedule->scheduleName), $optionSkip, $nextDue), LogCategory::forClass(self::class));
            return;
        }

        $scanSkip = $this->scanSkips->reasonFor($schedule, $now)->log($this->resultHandler, __METHOD__);
        if ($scanSkip->isSuccess() && $scanSkip->getValue() !== '') {
            $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derivedCadence)->log($this->resultHandler, __METHOD__);
            $this->logger->verbose(sprintf('"%s": %s Next due %s UTC.', LogText::name($schedule->scheduleName), $scanSkip->getValue(), $nextDue), LogCategory::forClass(self::class));
            return;
        }

        // Get Recent Changes from Managers and Servers waits while a scan reads whole libraries, and its cursors with it.
        $recentSkip = $this->recentChangesSkips->reasonFor($schedule)->log($this->resultHandler, __METHOD__);
        if ($recentSkip->isSuccess() && $recentSkip->getValue() !== '') {
            $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derivedCadence)->log($this->resultHandler, __METHOD__);
            $this->logger->debug(sprintf('"%s": %s Next due %s UTC.', LogText::name($schedule->scheduleName), $recentSkip->getValue(), $nextDue), LogCategory::forClass(self::class));
            return;
        }

        // Read Detailed MediaInfo waits while no file waits for it, while a library scan runs, and
        // while the setting leaves the detailed read out.
        $detailedSkip = $this->detailedMediaInfoSkips->reasonFor($schedule)->log($this->resultHandler, __METHOD__);
        if ($detailedSkip->isSuccess() && $detailedSkip->getValue() !== '') {
            $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derivedCadence)->log($this->resultHandler, __METHOD__);
            $this->logger->debug(sprintf('"%s": %s Next due %s UTC.', LogText::name($schedule->scheduleName), $detailedSkip->getValue(), $nextDue), LogCategory::forClass(self::class));
            return;
        }

        // A connection's own tag sync waits while its connection is disabled or deleted. The
        // row keeps its interval and pause, and no job or task log is written.
        $skipped = $this->tagSyncSkips->reasonFor($schedule)->log($this->resultHandler, __METHOD__);
        if ($skipped->isSuccess() && $skipped->getValue() !== '') {
            $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derivedCadence)->log($this->resultHandler, __METHOD__);
            $this->logger->debug(sprintf('"%s": %s Next due %s UTC.', LogText::name($schedule->scheduleName), $skipped->getValue(), $nextDue), LogCategory::forClass(self::class));
            return;
        }

        if ($this->isPreviousRunActive($schedule)) {
            $this->logger->debug(sprintf(
                'Skipping "%s" — previous run job #%d still active. Advancing next due.',
                LogText::name($schedule->scheduleName),
                $schedule->lastJobId ?? 0,
            ), LogCategory::forClass(self::class));
            $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derivedCadence)->log($this->resultHandler, __METHOD__);
            return;
        }

        // Read Detailed MediaInfo starts as soon as the server has memory for it beside the runs at
        // work, so it is asked about again in a minute rather than at its next time.
        if ($this->detailedMediaInfoSkips->waitsForMemory($schedule)) {
            $askAgain = min($nextDue, DbClock::fromTimestamp($now->getTimestamp() + self::ASK_FOR_MEMORY_SECONDS));
            $this->scheduleRepository->advanceNextDue($schedule->id, $askAgain, $derivedCadence)->log($this->resultHandler, __METHOD__);
            return;
        }

        // The claim comes before the launch. A runner that dies between the two loses this
        // occurrence, and no runner can fire it a second time.
        $claim = $this->scheduleRepository->claimOccurrence($schedule->id, $schedule->nextDueAt, $nextDue)->log($this->resultHandler, __METHOD__);
        if ($claim->isFailure()) {
            return;
        }
        if (!$claim->getValue()) {
            $this->logger->debug(sprintf(
                '"%s" was due %s UTC, and another runner has already fired or moved it.',
                LogText::name($schedule->scheduleName),
                $schedule->nextDueAt,
            ), LogCategory::forClass(self::class));
            return;
        }

        $launchResult = $this->scheduleLauncher->launch($schedule, $triggerSource, $startDelaySeconds)->log($this->resultHandler, __METHOD__);
        if ($launchResult->isFailure()) {
            // Already logged. Advancing stops a persistently failing launch firing on every
            // tick.
            $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derivedCadence)->log($this->resultHandler, __METHOD__);
            return;
        }

        $jobId = $launchResult->getValue();
        if ($jobId <= 0) {
            // The launch was a no-op, because the task engine says the work is already
            // active, so this is treated as an overlap skip.
            $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue, $derivedCadence)->log($this->resultHandler, __METHOD__);
            return;
        }

        $this->scheduleRepository->markFired($schedule->id, $nextDue, $jobId, $derivedCadence)->log($this->resultHandler, __METHOD__);
        $this->logger->debug(sprintf('Fired "%s" → job #%d (next due %s UTC).', LogText::name($schedule->scheduleName), $jobId, $nextDue), LogCategory::forClass(self::class));
    }

    /** Whether the schedule's most recent job is still queued, starting, running or canceling. */
    private function isPreviousRunActive(Schedule $schedule): bool
    {
        if ($schedule->lastJobId === null || $schedule->lastJobId <= 0) {
            return false;
        }

        $jobResult = $this->taskJobRepository->getById($schedule->lastJobId)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            // The job row is gone, pruned or deleted, so the previous run is not active.
            return false;
        }

        return JobLifecycle::isUnfinishedStatus($jobResult->getValue()->status);
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Config\SettingsRegistry;
use App\Core\Events\EventFlusher;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\VisibleText;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\RunStopWrites;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Jobs\TaskJobLifecycleRepository;

class TaskProgressReporter
{
    private float $lastFlushAt = 0.0;
    private float $lastGlobalPublishAt = 0.0;

    /** When this run last landed its buffered events, so the first write lands them at once. */
    private ?float $lastEventFlushAt = null;
    private string $lastPublishedStatus = '';

    /** The line the task ended a canceled run with, see {@see canceledLine()}. */
    private ?string $canceledLine = null;

    /** The percent the row holds, from the last write this reporter made. */
    private int $lastWrittenPercent = 0;

    /**
     * Set when a run declares a stage checklist, cleared by the write that carries it.
     *
     * Without this the scan's checklist did not reach the row for minutes, and the reason
     * is an ordering nobody looking at either file alone would see.
     * {@see \App\Tasks\Execution\TaskWorkerService::runSingleJob()} emits `running` before
     * it calls `execute()`, on this reporter, so a task's own opening emit is no longer a
     * status change, lands inside the cadence window and is coalesced away. For most tasks
     * that costs one redundant line. For a library scan it costs the whole checklist,
     * because its next emit is the reconcile phase opening, also inside the window, and
     * after that it walks the entire tree building a file list before it can report a
     * single unit. The dashboard had nothing to show for all of it.
     *
     * A newly declared checklist is news by definition, since a run declares one once and
     * the panel is worthless until it arrives, so the next write goes out whatever the
     * cadence says. That is one forced flush per run rather than a cadence change.
     */
    private bool $forceNextFlush = false;

    /** Whether the next line states committed work, so it is written and waits for the database. */
    private bool $mustWriteNext = false;

    /**
     * Builds this run's stage checklist on demand, or null for a task that has none.
     *
     * It is a provider rather than a value, and that is what keeps the feature cheap. `emit()` is called from inside hot loops, once per file on a
     * scan, and drops most of those calls inside its cadence window. Handing it a built
     * snapshot would mean building one per file to throw nearly all of them away. Asking
     * for one only after the early return means the checklist costs as much as the
     * writes it rides along with, which is what keeps a richer monitor from also meaning a
     * slower scan.
     *
     * @var (callable(): ?\App\Core\Progress\StageSnapshot)|null
     */
    private $stageSnapshotProvider = null;

    /** The file the run is processing, written with the next flush, or null before the first. */
    private ?int $currentMediaFileId = null;

    /** The file the run's row names, so a write that would name it again is left out. */
    private ?int $writtenMediaFileId = null;

    /** The run's tally so far, written with the next flush, or null for a run that keeps none. */
    private ?TaskRunSummary $resultCounts = null;

    /** The number RunStopWrites gave the writer of a tally no flush has written yet, or null while there is none. */
    private ?int $countsHold = null;

    /** The whole a running system task last wrote through {@see systemCount()}, or -1 before it wrote one. */
    private int $systemWhole = -1;

    /** When the current file started, on the monotonic clock. */
    private float $currentMediaFileSince = 0.0;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly MercurePublisher           $mercurePublisher,
        private readonly ResultHandler              $resultHandler,
        private readonly int                        $jobId,
        private readonly string            $taskKey,
        private readonly ?int              $mediaFileId = null,
        private readonly ?EventFlusher     $eventFlusher = null,
        /** Where a tally the next flush would write waits, so a stop that ends the worker writes it, see {@see holdCountsForAStop()}. */
        private readonly ?RunStopWrites    $runStopWrites = null,
    ) {}

    /**
     * Coalesced progress emit.
     *
     * The database row, which is the polling fallback, and the live Mercure push are
     * written together on a single cadence rather than the row being written on every call.
     * A milestone always flushes immediately, meaning a status change, a terminal state or
     * 100 percent. Otherwise same-status intermediate progress is spaced to at most one
     * flush per {@see \App\Config\SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS}.
     * This makes a fast, high-volume progress callback, such as a scan reporting every
     * file, cost writes and publishes in proportion to elapsed time over the cadence rather
     * than to the item count.
     *
     * @param array<string, mixed> $extra
     */
    public function emit(string $status, int $percent, string $message, ?string $currentFile = null, string $logLevel = 'info', array $extra = []): void
    {
        // A file's name on Linux is bytes, and the row and the live update hold text.
        $message = VisibleText::validUtf8($message);
        $normalizedStatus = strtolower(trim($status));
        if ($normalizedStatus === JobLifecycle::Canceled->value) {
            $this->canceledLine = $message;
        }
        // A failed or canceled run ends at the percent it reached, which the row keeps, so
        // its closing event says the same rather than the 100 or 0 a caller passes.
        if ((JobLifecycle::tryFrom($normalizedStatus)?->isTerminal() ?? false) && !JobLifecycle::statusEndsAtFullPercent($normalizedStatus)) {
            $percent = $this->lastWrittenPercent;
        }
        $mustWrite = $this->isMilestone($normalizedStatus, $percent) || $this->mustWriteNext;
        $this->mustWriteNext = false;
        $isMilestone = $mustWrite || $this->forceNextFlush;

        // Coalesce here: a non-milestone tick inside the cadence window is dropped
        // outright, with no database write and no hub POST. The row, which is the polling
        // fallback, and the monitor still converge because every run ends with a terminal
        // milestone emit, which always flushes.
        if (!$isMilestone && !$this->intervalElapsed()) {
            return;
        }
        // Past the early return, so a run that declares a checklist and then says
        // nothing for a while cannot lose its one forced flush to a dropped tick.
        $this->forceNextFlush = false;

        $rawOutput = $this->filterRawOutput(Cast::toStringOrNull($extra['raw_output'] ?? null));
        $rawOutput = $rawOutput === null ? null : VisibleText::validUtf8($rawOutput);

        // Built here and nowhere earlier, past the early return, so a dropped tick pays
        // nothing for it. It is built once and used twice: as structure on the wire, which
        // the monitor patches rows straight from, and as JSON in the row, which the monitor
        // renders from when it is opened mid-run before any live event has arrived.
        $stagesJson = null;
        $snapshot = $this->stageSnapshot();
        if ($snapshot !== null && !$snapshot->isEmpty()) {
            $stages = $snapshot->toArray();
            $extra['stages'] = $stages;
            $encoded = Json::encodeDisplayValue($stages);
            if ($encoded === null) {
                Result::invalidJsonFailure('Could not encode task progress stages for storage.')->log($this->resultHandler, __METHOD__);
                return;
            }
            $stagesJson = $encoded;
        }

        $isTerminal = JobLifecycle::tryFrom($normalizedStatus)?->isTerminal() ?? false;
        // The counts ride the push the row's write goes with, so a running card's results and the
        // task monitor's count move with the run rather than stay at what the page was drawn with.
        $counts = $this->resultCounts?->progressCounts();
        if ($counts !== null) {
            $extra[TaskProgressEvent::RESULT_COUNTS] = $counts;
        }
        if ($this->currentMediaFileId !== null && !$isTerminal) {
            $extra['current_media_file_id'] = $this->currentMediaFileId;
        }

        // Only a milestone waits for the database. The progress between milestones is left out
        // while another connection holds the write lock, because the next write carries the
        // same row, so a scan's file does not wait for a media server step's write.
        $written = $this->taskJobLifecycleRepository->updateProgress($this->jobId, $status, $percent, $message, $rawOutput, $stagesJson, $this->currentMediaFileId, $this->resultCounts, unlessBusy: !$mustWrite)
            ->log($this->resultHandler, __METHOD__);
        if ($written->isSuccess()) {
            $this->writtenMediaFileId = $this->currentMediaFileId;
        }
        if ($written->isSuccess() && $this->countsHold !== null) {
            $this->runStopWrites?->release($this->countsHold);
            $this->countsHold = null;
        }
        $this->lastWrittenPercent = max(0, min(100, $percent));

        $now = $this->monotonicClock->now();
        $alsoGlobal = $isMilestone || ($now - $this->lastGlobalPublishAt) >= SettingsRegistry::TASK_PROGRESS_GLOBAL_PUBLISH_INTERVAL_SECONDS;

        $this->mercurePublisher->publishTaskEvent($this->jobId, TaskProgressEvent::make(
            $this->jobId,
            $status,
            $percent,
            $message,
            $currentFile,
            $this->taskKey,
            $extra,
            $this->mediaFileId,
        ), $alsoGlobal)
            ->log($this->resultHandler, __METHOD__);

        $this->lastFlushAt = $now;
        if ($alsoGlobal) {
            $this->lastGlobalPublishAt = $now;
        }
        $this->lastPublishedStatus = $normalizedStatus;

        $this->flushEventsWhenDue($now, $isTerminal);
    }

    /**
     * Lands the process's buffered events and notifications at most every
     * {@see SettingsRegistry::EVENTS_RUN_FLUSH_INTERVAL_SECONDS}, so the Events page shows a
     * run's start and its warnings while it runs. The run's first write lands them at once,
     * and a terminal write leaves them to the worker's closing flush. A warning or error that
     * an open transaction or the fault spacing held back lands on the next write.
     */
    private function flushEventsWhenDue(float $now, bool $isTerminal): void
    {
        if ($this->eventFlusher === null || $isTerminal) {
            return;
        }
        $this->eventFlusher->flushPendingFault();
        if ($this->lastEventFlushAt !== null
            && ($now - $this->lastEventFlushAt) < SettingsRegistry::EVENTS_RUN_FLUSH_INTERVAL_SECONDS) {
            return;
        }
        $this->lastEventFlushAt = $now;
        $this->eventFlusher->flushDuringRun();
    }

    /**
     * Ends the run as canceled with `$line`, its last line and its message, from inside the run, as
     * the stop of a canceled run does where the run holds what it would say, see
     * {@see \App\Tasks\Batch\Progress\RunStopWrites}. A row that has ended already keeps how it ended.
     */
    public function endCanceled(string $line): void
    {
        $this->emit(JobLifecycle::Canceled->value, 100, $line, null, 'info');
        $this->taskJobLifecycleRepository->markFinished($this->jobId, JobLifecycle::Canceled->value, $line)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The line the task ended its canceled run with, such as how many marks a restore wrote before
     * it stopped, or null where the task left the ending to the worker. The worker keeps it as the
     * run's last line and its message, because its own "canceled by the user" says less.
     */
    public function canceledLine(): ?string
    {
        return $this->canceledLine;
    }

    /**
     * Declare where this run's stage checklist comes from.
     *
     * It is optional by design. A task with no stages never calls this, and every existing
     * task keeps behaving as before, with no `extra.stages`, a null column and therefore no
     * staged monitor offered for it.
     *
     * A provider may itself return null, which means there is no news this emit and the
     * stored checklist is left alone. That is not the same as returning an empty snapshot,
     * and the difference matters at the end of a run: a producer that has finished and torn
     * down its live state must not be read as a run whose stages are all unstarted.
     *
     * @param (callable(): ?\App\Core\Progress\StageSnapshot)|null $provider
     */
    public function setStageSnapshotProvider(?callable $provider): void
    {
        $this->stageSnapshotProvider = $provider;
        // Declaring a checklist arms one forced flush. See $forceNextFlush for why the
        // cadence would otherwise swallow it for the entire opening of a scan.
        $this->forceNextFlush = $provider !== null;
    }

    /**
     * Record the file the run is processing, which the next flush writes.
     *
     * A file arms one forced flush when it is the run's first or when the file before it was
     * in flight for at least {@see SettingsRegistry::TASK_FILE_IN_FLIGHT_MIN_SECONDS}. A
     * file's start lands inside the window its own progress line opened, and a long file
     * emits nothing until it ends. A run of very fast files still rides the cadence.
     */
    public function setCurrentMediaFileId(int $mediaFileId): void
    {
        if ($mediaFileId < 1 || $mediaFileId === $this->currentMediaFileId) {
            return;
        }
        $now = $this->monotonicClock->now();
        if ($this->currentMediaFileId === null
            || ($now - $this->currentMediaFileSince) >= SettingsRegistry::TASK_FILE_IN_FLIGHT_MIN_SECONDS) {
            $this->forceNextFlush = true;
        }
        $this->currentMediaFileId = $mediaFileId;
        $this->currentMediaFileSince = $now;
    }

    /**
     * Writes the file in work to the run's row now, when the row does not name it yet, in a small
     * write of its own that publishes nothing. A checksum task asks for it as each read starts.
     */
    public function writeFileInWork(): void
    {
        if ($this->currentMediaFileId === null || $this->currentMediaFileId === $this->writtenMediaFileId) {
            return;
        }
        $written = $this->taskJobLifecycleRepository->writeFileInWork($this->jobId, $this->currentMediaFileId)->log($this->resultHandler, __METHOD__);
        if ($written->isSuccess()) {
            $this->writtenMediaFileId = $this->currentMediaFileId;
        }
    }

    /**
     * Record how much of a known whole a running system task has checked, which the Task
     * Dashboard writes under the run's results bar as "3 of 12 checked", as it writes a running
     * user task's progress. The whole is written when it changes, and the checked count rides the
     * next flush. A task that does not know its whole calls nothing, and its row reads Running.
     */
    public function systemCount(int $checked, int $whole): void
    {
        $whole = max(0, $whole);
        if ($whole !== $this->systemWhole) {
            $this->taskJobLifecycleRepository->updateResultTotal($this->jobId, $whole)->log($this->resultHandler, __METHOD__);
            $this->systemWhole = $whole;
        }
        $this->resultCounts = new TaskRunSummary($whole, min(max(0, $checked), $whole), 0, 0, 0);
        $this->holdCountsForAStop();
    }

    /** Record the run's tally so far, which the next flush writes. It never forces a flush. */
    public function setResultCounts(TaskRunSummary $counts): void
    {
        $this->resultCounts = $counts;
        $this->holdCountsForAStop();
    }

    /**
     * Holds a writer of the tally in {@see RunStopWrites} until a flush writes it, because Cancel and
     * a time limit end the worker by a signal whose handler writes only what is held there, and the
     * canceled sentence on the Task Dashboard is made from the job's counts. Without it, the files
     * the run finished since its last flush would be missing from that sentence.
     */
    private function holdCountsForAStop(): void
    {
        if ($this->runStopWrites === null || $this->countsHold !== null) {
            return;
        }
        $this->countsHold = $this->runStopWrites->hold(function (): void {
            $this->countsHold = null;
            if ($this->resultCounts !== null) {
                $this->taskJobLifecycleRepository->updateRunningCounts($this->jobId, $this->resultCounts)
                    ->log($this->resultHandler, __METHOD__);
            }
        });
    }

    /**
     * Writes the worker's start line for the task named `$label`, and makes the task's own first
     * line after it a write too.
     *
     * The task says what it does at once, such as "Removing 5,000 empty titles.", which falls in
     * the cadence window this line opens and was dropped, so a task of one long step showed the
     * start line for its whole run. The one flush it arms is spent on the next line, and the lines
     * after that are paced as before.
     */
    public function started(string $label, ?string $currentFile): void
    {
        $this->emit('running', 5, 'Worker started for ' . LogText::name($label) . '.', $currentFile, 'debug');
        $this->forceNextFlush = true;
    }

    /**
     * Makes the next line a write that waits for the database, inside the cadence window too.
     *
     * It is for a line that states work already committed, such as a purge's count after each
     * batch. Cancel Task stops the worker without a closing line, so the monitor keeps the last
     * line written, and a dropped line would say fewer rows were removed than were.
     */
    public function writeNextLine(): void
    {
        $this->mustWriteNext = true;
    }

    /**
     * Writes a line and its percent to the run's row at once, without publishing it, for a task
     * that writes it inside the transaction that commits the work the line states, such as a
     * purge's batch. The line then commits with that work, because Cancel Task stops the worker
     * without letting it write again and the monitor keeps the last line written. The emit after
     * the commit publishes it. A finished run's row is left alone.
     */
    public function writeCommittedLine(int $percent, string $message): void
    {
        $percent = max(0, min(100, $percent));
        $this->taskJobLifecycleRepository->writeCommittedLine($this->jobId, $percent, VisibleText::validUtf8($message))
            ->log($this->resultHandler, __METHOD__);
        $this->lastWrittenPercent = $percent;
    }

    /**
     * Writes the run's stage list to its row at once, without a line or a publish, so the row
     * says where the run is before the run goes on. A run with no stage list writes nothing.
     */
    public function writeStages(): void
    {
        $snapshot = $this->stageSnapshot();
        if ($snapshot === null || $snapshot->isEmpty()) {
            return;
        }
        $encoded = Json::encodeDisplayValue($snapshot->toArray());
        if ($encoded === null) {
            Result::invalidJsonFailure('Could not encode task progress stages for storage.')->log($this->resultHandler, __METHOD__);

            return;
        }
        $this->taskJobLifecycleRepository->updateStages($this->jobId, $encoded)->log($this->resultHandler, __METHOD__);
    }

    /** Publishes the next stage transition even inside the normal progress interval. */
    public function forceNextStageFlush(): void
    {
        $this->forceNextFlush = true;
    }

    /**
     * Ask the producer for its current checklist.
     *
     * Failure here must never take down the run it is describing, because a monitor is an
     * observation of the work rather than part of it. A throwing provider costs this one
     * emit's checklist and nothing else.
     */
    private function stageSnapshot(): ?StageSnapshot
    {
        if ($this->stageSnapshotProvider === null) {
            return null;
        }

        try {
            return ($this->stageSnapshotProvider)();
        } catch (\Throwable $e) {
            $this->logDirect('Stage snapshot failed: ' . $e->getMessage(), 'warning');
            return null;
        }
    }

    public function logDirect(string $message, string $level = 'error'): void
    {
        $result = match ($level) {
            'debug' => Result::success($message, LogLevel::Debug),
            'verbose' => Result::success($message, LogLevel::Verbose),
            'info' => Result::success($message),
            'warning' => Result::noOp($message, LogLevel::Warning),
            default => Result::commandFailure($message),
        };
        $result = $result->withCategory(LogCategory::forClass(self::class));
        $this->resultHandler->log($result, null);
    }

    public function isCancelRequested(): bool
    {
        $result = $this->taskJobLifecycleRepository->isCancelRequested($this->jobId)
            ->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() && $result->getValue();
    }

    /**
     * A milestone always pushes immediately. It is a terminal state, a completion, or the
     * first event of a new status such as queued becoming running.
     */
    private function isMilestone(string $normalizedStatus, int $percent): bool
    {
        if (JobLifecycle::tryFrom($normalizedStatus)?->isTerminal() || $normalizedStatus === JobLifecycle::CancelRequested->value || $percent >= 100) {
            return true;
        }

        return $normalizedStatus !== $this->lastPublishedStatus;
    }

    /**
     * Whether enough time has passed since the last flush for another coalesced
     * intermediate progress write and publish to go out.
     */
    private function intervalElapsed(): bool
    {
        return ($this->monotonicClock->now() - $this->lastFlushAt) >= SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS;
    }

    private function filterRawOutput(?string $rawOutput): ?string
    {
        if ($rawOutput === null || $rawOutput === '') {
            return null;
        }

        $filtered = array_filter(
            explode("\n", $rawOutput),
            static fn(string $line): bool => $line !== '' && !preg_match('/^\[(DEBUG|VERBOSE|ECHO)\]/', $line),
        );

        if (empty($filtered)) {
            return null;
        }

        return implode("\n", array_values($filtered));
    }

}

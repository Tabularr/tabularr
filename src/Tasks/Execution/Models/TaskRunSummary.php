<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Library\FileUse\FileUseCause;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\TaskMonitorTab;
use Override;

/**
 * Immutable per-run accounting summary a task hands back to the worker, so the worker,
 * which is the single lifecycle authority, can mark terminal status.
 *
 * It carries the canonical counts. The execution-resolution triple is
 * `evaluated` + `skipped` + `failed` == `total`, and `changed`, `matched` and
 * `wouldChange` are orthogonal effect subsets of `evaluated`. A library scan is the exception,
 * because its `changed` counts the rows it marked missing, which its files total does not.
 *
 * Terminal lifecycle derivation lives here alone. A run that reached normal finalization
 * is `Completed`, or `CompletedWithErrors` when one or more items failed.
 * `JobLifecycle::Failed` is a run-level fatal and is not derived here. It belongs to the
 * worker's separate no-summary fatal-boundary path.
 *
 * It is the counts-derived {@see TaskOutcome}: the status and closing sentence the worker
 * reads off it are the interface's two methods. {@see SystemTaskOutcome} is the other
 * implementation, for a task with no per-item accounting.
 *
 * Two optional inputs exist for the run whose numbers are honest and still misleading, and
 * both were added for the library scan.
 *
 * `$closingSentence` is a sentence the task worked out for itself, and it supersedes the
 * counts wording. A scan that could not open a directory has to say so where the user reads
 * results, and "Completed: no files were found in the selected location" is arithmetically
 * correct and wrong. The counts are not lost with it: the worker persists them
 * separately and the dashboard renders them beside this line.
 *
 * `$scopeIncomplete` says the run did not cover everything it was asked to. It is not a
 * failure, because what it could reach it handled correctly, and it is not a no-op, so it
 * does not touch {@see terminalLifecycle()}. It makes the run {@see notable()} and is what
 * {@see \App\Tasks\Execution\TaskWorkerService} reads to close the job at warning level
 * with its message preserved. That is the engine's existing completed-with-warning shape,
 * the same one {@see accomplishedNothingBecauseFilesWereBusy()} already used.
 */
final readonly class TaskRunSummary implements TaskOutcome
{
    public function __construct(
        public int $total,
        public int $evaluated,
        public int $failed,
        public int $skipped,
        public int $changed,
        public int $matched = 0,
        public int $wouldChange = 0,
        public int $scopeFileCount = 0,
        public int $deferred = 0,
        public ?string $closingSentence = null,
        public bool $scopeIncomplete = false,
        public int $readOnly = 0,
        public int $outsideLibrary = 0,
        /** @var array<string, int> */
        public array $deferredCauses = [],
        public int $runTimeLimitReachedSeconds = 0,
        public int $notReached = 0,
        public bool $repeatsAutomatically = false,
        /** @var array<string, int> Files skipped because a safety policy protects them, by its name. */
        public array $protectedBy = [],
        /** @var list<string> The files the run named and could not see, which are not among the counts. */
        public array $unseenFiles = [],
        /** What the task adds after the sentence of the counts. */
        public string $closingNote = '',
        /** Whether the task queued its deferred files again by itself. */
        public bool $deferredRetried = false,
        /** The skipped files the task monitor lists under Blocked, the read-only refusals among them. */
        public int $blockedSkipped = 0,
        /** The checked files the task monitor lists under Blocked rather than Unchanged. */
        public int $blockedChecked = 0,
        /**
         * The sentence that names the connections the run could not read, which leads every closing
         * line, so the part of it the Tasks row shows before it is cut names them.
         */
        public string $closingLead = '',
        /**
         * The task's own words for what a row stands for and what happened to a blocked row, so a
         * task whose rows are titles counts "961 series and movies" and says "not locked".
         */
        public TaskResultWording $words = new TaskResultWording(),
        /**
         * @var array<string, int> How many of the read-only refusals gave each reason, by the
         *      sentence the refused file reports, such as the library folder Tabularr cannot write to.
         */
        public array $readOnlyReasons = [],
        /** How many of a season or title run's units ended in each tab, which its sentence counts, or null for a file run. */
        public ?OutcomeTally $units = null,
        /** The unit the run reports by, which the counts of its sentence read in. */
        public ReportUnit $reportUnit = ReportUnit::File,
        /**
         * Why the run's list of files could not be written, in words a person reads, or '' when it
         * was. Such a run stops before its first file and fails with this reason as its sentence.
         */
        public string $listNotWritten = '',
        /** The checked files whose output waits in Staged Files for a person, which the task monitor lists under Staged. */
        public int $staged = 0,
        /**
         * The sentence of a run that stopped before its first file, because every file needs a tool
         * or a model that cannot run here, which names it and where to install it, or ''. Such a run
         * fails with this sentence, as a run whose list could not be written does.
         */
        public string $stoppedAtStart = '',
        /** The problem {@see $closingLead} names when it is only connections the run could not read, else null. */
        public ?OnlyConnectionOutages $leadOnlyOutages = null,
        /** The failed files that failed only because the run could not read a connection. */
        public int $failedForConnections = 0,
        /** Whether a run its time limit stopped was a dry run, whose line says what it found rather than what it changed. */
        public bool $dryRun = false,
        /** @var array<string, int> Files skipped because an output waits for them in Staged Files, by the task that made it, '' for this one. */
        public array $waitingInStagedFiles = [],
    ) {}

    /**
     * The same run counted in its units, for its sentence alone: a season or title run says "12
     * title folders renamed" where its files would count every file of those titles. The counts the
     * run stores stay file counts, so this is only ever asked for a sentence.
     */
    private function countedInUnits(): self
    {
        $units = $this->units;
        if ($units === null || !$this->reportUnit->groupsFiles()) {
            return $this;
        }
        $changed = $units->of(TaskMonitorTab::Changed);
        $blocked = $units->of(TaskMonitorTab::Blocked);

        return clone($this, [
            'total'          => $units->total(),
            'evaluated'      => $changed + $units->of(TaskMonitorTab::Unchanged) + $units->of(TaskMonitorTab::Staged) + $blocked,
            'failed'         => $units->of(TaskMonitorTab::Failed),
            'skipped'        => $units->of(TaskMonitorTab::Skipped) + $units->of(TaskMonitorTab::Deferred) + $units->pending(),
            'deferred'       => $units->of(TaskMonitorTab::Deferred),
            'changed'        => $this->changed > 0 ? $changed : 0,
            'staged'         => $units->of(TaskMonitorTab::Staged),
            'wouldChange'    => $this->changed === 0 && $this->wouldChange > 0 ? $changed : 0,
            'matched'        => $this->changed === 0 && $this->wouldChange === 0 && $this->matched > 0 ? $changed : 0,
            'blockedSkipped' => 0,
            'blockedChecked' => $blocked,
            'readOnly'       => 0,
            'readOnlyReasons' => [],
            'outsideLibrary' => 0,
            'notReached'     => $units->pending(),
            'protectedBy'    => [],
            'waitingInStagedFiles' => [],
            'units'          => null,
        ]);
    }

    /** The same run, counted in the task's own words. */
    public function inWords(TaskResultWording $words): self
    {
        return clone($this, ['words' => $words]);
    }

    /**
     * The same run, led by the sentence that names the connections it could not read, after any
     * lead it has already. `$onlyOutages` is the problem it names when it is only connections the
     * run could not read.
     */
    public function withClosingLead(string $lead, ?OnlyConnectionOutages $onlyOutages = null): self
    {
        return $lead === '' ? $this : clone($this, [
            'closingLead' => trim($this->closingLead . ' ' . $lead),
            'leadOnlyOutages' => $this->closingLead === '' ? $onlyOutages : OnlyConnectionOutages::both($this->leadOnlyOutages, $onlyOutages),
        ]);
    }

    /** The same counts under a sentence the task worked out for itself. */
    public function withClosingSentence(string $sentence): self
    {
        return clone($this, ['closingSentence' => $sentence]);
    }

    /**
     * The same run with each named file it could not see counted as failed and named in the
     * sentence. A person who typed the path learns that nothing was done with it.
     */
    public function failingUnseenFiles(): self
    {
        if ($this->unseenFiles === []) {
            return $this;
        }
        $one = count($this->unseenFiles) === 1;
        $sentence = sprintf(
            'Named %s not found: %s. %s missing or not %s, or a folder above %s is closed to this account.',
            $one ? 'file' : 'files',
            implode(', ', $this->unseenFiles),
            $one ? 'It is' : 'They are',
            $one ? 'a file' : 'files',
            $one ? 'it' : 'them',
        );

        return clone($this, [
            'total' => $this->total + count($this->unseenFiles),
            'failed' => $this->failed + count($this->unseenFiles),
            'closingSentence' => $this->total > 0 ? $sentence . ' ' . $this->terminalMessage() : $sentence,
            'unseenFiles' => [],
        ]);
    }

    /**
     * Whether {@see terminalMessage()} is the failure count sentence and nothing else. That
     * sentence repeats the counts the Task Dashboard row shows, so the row shows the run's leading
     * failure reason in its place. A sentence the task worked out for itself, the lead that names
     * the connections the run could not read, and the note a task adds after the counts each say
     * more than the counts, so a message with any of them is kept.
     */
    public function messageIsFailureCount(): bool
    {
        if ($this->listNotWritten !== '' || $this->stoppedAtStart !== '' || $this->runTimeLimitReachedSeconds > 0 || $this->closingLead !== '' || $this->closingNote !== '') {
            return false;
        }
        if ($this->closingSentence !== null && trim($this->closingSentence) !== '') {
            return false;
        }
        if ($this->units !== null && $this->reportUnit->groupsFiles()) {
            return $this->countedInUnits()->messageIsFailureCount();
        }

        return $this->failed > 0;
    }

    /**
     * Build the summary from the in-memory batch tally.
     */
    public static function fromProcessState(ProcessState $state, bool $repeatsAutomatically = false): self
    {
        return new self(
            total         : $state->getTotalItems(),
            evaluated     : $state->getTotalEvaluated(),
            failed        : $state->getTotalFailed(),
            skipped       : $state->getTotalSkipped(),
            changed       : $state->getTotalChanged(),
            matched       : $state->getTotalMatched(),
            wouldChange   : $state->getTotalWouldChange(),
            scopeFileCount: $state->getScopeFileCount(),
            deferred      : $state->getTotalDeferred(),
            readOnly      : $state->getTotalSkippedReadOnly(),
            readOnlyReasons: $state->getReadOnlyReasons(),
            outsideLibrary: $state->getTotalSkippedOutsideLibrary(),
            deferredCauses: $state->getDeferredCauses(),
            runTimeLimitReachedSeconds: $state->getRunTimeLimitReachedSeconds(),
            notReached: $state->getTotalSkippedRunTimeLimit(),
            repeatsAutomatically: $repeatsAutomatically,
            protectedBy: $state->getProtectedBy(),
            waitingInStagedFiles: $state->getWaitingInStagedFiles(),
            unseenFiles: $state->getUnseenFiles(),
            closingNote: $state->getClosingNote(),
            scopeIncomplete: $state->isScopeIncomplete(),
            deferredRetried: $state->deferredRetried(),
            blockedSkipped: $state->getTotalBlockedSkipped(),
            blockedChecked: $state->getTotalBlockedChecked(),
            closingLead: $state->getClosingLead(),
            units: $state->getUnitTally(),
            reportUnit: $state->getReportUnit(),
            listNotWritten: $state->getListNotWritten(),
            staged: $state->getTotalStaged(),
            stoppedAtStart: $state->getStoppedAtStart(),
            leadOnlyOutages: $state->leadOnlyOutages(),
            failedForConnections: $state->getTotalFailedForConnections(),
            dryRun: $state->runTimeLimitReachedInDryRun(),
        );
    }

    /**
     * Whether this run finished having accomplished nothing because it could not get at
     * the files, every candidate blocked by a file use check.
     *
     * The case this exists for is a Servarr import, or any other writer, still holding the
     * only file in scope. Every item defers and the run's counts become
     * `0 checked, 1 skipped of 1`, which is arithmetically identical to a filter that
     * matched nothing and is reported as such. It is not an error, so it is not
     * `CompletedWithErrors`. It is a run that must happen again, and saying so is the
     * whole point.
     *
     * It is deliberately narrow. A run that checked 400 files and deferred 3 did its job,
     * and the deferrals are reported as a count without coloring the run.
     */
    public function accomplishedNothingBecauseFilesWereBusy(): bool
    {
        return $this->failed === 0
            && $this->evaluated === 0
            && $this->deferred > 0;
    }

    /**
     * Whether this run finished having accomplished nothing because it was not allowed to
     * write any of the files it found.
     *
     * It is the read-only twin of {@see accomplishedNothingBecauseFilesWereBusy()} and
     * exists for the same reason. Both produce `0 checked, N skipped of N`, which is
     * arithmetically identical to a filter that matched nothing, and a user who turned the
     * setting on last month has no way to connect the two. This run will not succeed on a
     * retry, which is the one thing that separates it from a deferral.
     *
     * It is as narrow as its twin. A run that checked 400 files and skipped 3 did its job,
     * and those 3 are reported as a count inside the skip total.
     */
    public function accomplishedNothingBecauseTheLibraryIsReadOnly(): bool
    {
        return $this->failed === 0
            && $this->evaluated === 0
            && $this->readOnly > 0;
    }

    /**
     * Whether this run finished having accomplished nothing because every file it found is
     * outside every library.
     *
     * It is the third twin of {@see accomplishedNothingBecauseFilesWereBusy()}, as narrow as
     * the other two. Like read only, it reads the same way on every retry until the folder is
     * added as a library.
     */
    public function accomplishedNothingBecauseFilesAreOutsideEveryLibrary(): bool
    {
        return $this->failed === 0
            && $this->evaluated === 0
            && $this->outsideLibrary > 0;
    }

    /**
     * Whether this run finished having accomplished nothing because a title tag safety policy
     * protects the files it found. It is the fourth twin, as narrow as the other three.
     */
    public function accomplishedNothingBecauseFilesAreProtected(): bool
    {
        return $this->failed === 0
            && $this->evaluated === 0
            && $this->protectedBy !== [];
    }

    /**
     * Derived from the counts: a run that changed something, would have changed something,
     * hit an item failure, or got at nothing because every file was busy. A run that only
     * examined files is not notable. That is the no-change scan and the empty filter, which
     * a history page has nothing to say about.
     */
    #[Override]
    public function notable(): bool
    {
        return $this->runTimeLimitReachedSeconds > 0
            || $this->listNotWritten !== ''
            || $this->stoppedAtStart !== ''
            || $this->closingLead !== ''
            || $this->changed > 0
            || $this->failed > 0
            || $this->wouldChange > 0
            || $this->scopeIncomplete
            || $this->accomplishedNothingBecauseFilesWereBusy()
            || $this->accomplishedNothingBecauseTheLibraryIsReadOnly()
            || $this->accomplishedNothingBecauseFilesAreOutsideEveryLibrary()
            || $this->accomplishedNothingBecauseFilesAreProtected();
    }

    /**
     * A run over files brings no news of its own that a person acts on, so one nobody started
     * raises no desktop notification, and the Events page and the badges report it.
     */
    public function bringsNews(): bool
    {
        return false;
    }

    /**
     * Terminal lifecycle for a run that reached normal finalization:
     * `CompletedWithErrors` when any item failed or a connection the run reads could not be read,
     * else `Completed`.
     */
    public function terminalLifecycle(): JobLifecycle
    {
        if ($this->runTimeLimitReachedSeconds > 0 || $this->listNotWritten !== '' || $this->stoppedAtStart !== '') {
            return JobLifecycle::Failed;
        }
        return $this->failed > 0 || $this->closingLead !== '' ? JobLifecycle::CompletedWithErrors : JobLifecycle::Completed;
    }

    /**
     * A file that failed only because an unavailable connection could not be asked is part of that
     * one problem. Any other failed file, and a folder the run could not read, is a problem of its
     * own.
     */
    #[Override]
    public function onlyOutages(): ?OnlyConnectionOutages
    {
        return $this->terminalLifecycle() === JobLifecycle::CompletedWithErrors
            && !$this->scopeIncomplete
            && $this->failed === $this->failedForConnections
            ? $this->leadOnlyOutages
            : null;
    }

    /** The terminal lifecycle's persisted string value. */
    #[Override]
    public function terminalStatus(): string
    {
        return $this->terminalLifecycle()->value;
    }

    /**
     * Human message for markFinished() and the final progress event. The presentation
     * layer applies profile-aware wording, so this is the neutral fallback the worker uses
     * for the terminal progress event and the log footer.
     */
    #[Override]
    public function terminalMessage(): string
    {
        return $this->led($this->countsMessage());
    }

    /**
     * The sentence after {@see $closingLead}, or the whole line of a run that could read every
     * connection. A sentence that leads with it already, as the one {@see failingUnseenFiles()}
     * builds from this one, is given back as it is.
     */
    public function led(string $sentence): string
    {
        if ($this->closingLead === '' || str_starts_with($sentence, $this->closingLead)) {
            return $sentence;
        }

        return $this->closingLead . ' ' . $sentence;
    }

    /**
     * The counts a running run's progress push carries, as
     * {@see \App\Realtime\Mercure\Events\TaskProgressEvent::RESULT_COUNTS} describes them, or
     * null before the run knows how many files it has, so every path that pushes a run's
     * progress, a web run's and a command-line run's alike, sends the same counts.
     *
     * @return array{done: int, whole: int, evaluated: int, failed: int, skipped: int, changed: int, matched: int, would_change: int}|null
     */
    public function progressCounts(): ?array
    {
        if ($this->total <= 0) {
            return null;
        }

        return [
            'done'         => max(0, $this->evaluated) + max(0, $this->failed),
            'whole'        => $this->total,
            'evaluated'    => max(0, $this->evaluated),
            'failed'       => max(0, $this->failed),
            'skipped'      => max(0, $this->skipped),
            'changed'      => max(0, $this->changed),
            'matched'      => max(0, $this->matched),
            'would_change' => max(0, $this->wouldChange),
        ];
    }

    /** {@see terminalMessage()} without the sentence that names the connections the run could not read. */
    public function countsMessage(): string
    {
        if ($this->listNotWritten !== '') {
            return 'Stopped before working on any file, because the list of the run\'s files could not be saved. ' . $this->listNotWritten;
        }
        if ($this->stoppedAtStart !== '') {
            return $this->stoppedAtStart;
        }
        if ($this->runTimeLimitReachedSeconds > 0) {
            return $this->timeLimitLine();
        }
        // First, and unconditionally: a task that worked out its own sentence has said
        // what it wants said, and every branch below is a paraphrase of the counts it
        // already knows about. The library scan is why. Its stats carry things no counter
        // can express, such as a directory it could not open or a folder that vanished,
        // and until this existed the sentence it built was handed to the worker as a
        // Result message the worker never read.
        if ($this->closingSentence !== null && trim($this->closingSentence) !== '') {
            return trim($this->closingSentence);
        }
        if ($this->units !== null && $this->reportUnit->groupsFiles()) {
            $inUnits = $this->countedInUnits();
            // Every unit ended deferred, so the sentence counts the files deferred rather than the
            // units, because Retry Deferred retries files. Where some units changed a file before
            // another of theirs was deferred, it leads with those units as changed rather than say
            // that nothing was processed. A file run cannot get here, because a file that changed
            // was evaluated.
            if ($inUnits->accomplishedNothingBecauseFilesWereBusy()) {
                return $this->busySentence($this->units->alsoChanged > 0 ? $this->words->forUnit($this->reportUnit)->items($this->units->alsoChanged) . ' changed' : null);
            }

            return $inUnits->countsMessage();
        }

        if ($this->failed > 0) {
            return $this->noted($this->failureSentence());
        }

        // Before the generic "Completed: …": a run that got at nothing because every file
        // was busy must not open with the word Completed. It reads as success, and the
        // counts behind it are indistinguishable from a filter that matched nothing. That
        // is how a Sonarr import skipping its own target file went unnoticed in
        // production for so long.
        if ($this->accomplishedNothingBecauseFilesWereBusy()) {
            return $this->busySentence();
        }

        // The same reasoning one branch up, for the run that was not allowed to write
        // anything it found. It reads as an empty filter otherwise, and unlike a deferral
        // it will read that way again on every retry.
        if ($this->accomplishedNothingBecauseTheLibraryIsReadOnly()) {
            return $this->readOnlySentence();
        }

        // A file outside every library has no identity to record a run against, so it is
        // skipped, and the sentence names the fix.
        if ($this->accomplishedNothingBecauseFilesAreOutsideEveryLibrary()) {
            return sprintf(
                'Nothing was processed: %s outside every library, so %s skipped. Add the folder as a library to process it.',
                CountFormatter::withNoun($this->outsideLibrary, 'file is', 'files are'),
                $this->outsideLibrary === 1 ? 'it was' : 'they were',
            );
        }

        // Like read only, it reads the same way on every retry until the policy changes.
        if ($this->accomplishedNothingBecauseFilesAreProtected()) {
            $protected = array_sum($this->protectedBy);

            return sprintf(
                'Nothing was processed: %s protected by %s, so %s skipped.',
                CountFormatter::withNoun($protected, 'file is', 'files are'),
                $this->policyNames(),
                $protected === 1 ? 'it was' : 'they were',
            );
        }

        // A run whose search listed nothing keeps its task's note too, because a finder whose
        // search cannot see some files says so there.
        if ($this->total === 0) {
            if ($this->scopeFileCount > 0) {
                return $this->noted(sprintf(
                    'Completed: %s found, but none matched this task\'s input rules.',
                    CountFormatter::withNoun($this->scopeFileCount, 'file was', 'files were'),
                ));
            }
            return $this->noted('Completed: no files were found in the selected location.');
        }

        return $this->noted(sprintf('Completed: %s.', $this->describeBreakdown()));
    }

    /**
     * The line of a run its time limit stopped, as "Stopped after 1 minute, the time limit per run,
     * after going through 47 of 247 files, and 3 files were modified." A file the run did not reach
     * is not one it went through. A season or title run counts what it changed in its units, and
     * what it went through in files, because the units it did not reach end skipped as others do.
     */
    private function timeLimitLine(): string
    {
        $count = $this->dryRun ? $this->wouldChange : $this->changed;
        $unitWords = null;
        if ($this->units !== null && $this->reportUnit->groupsFiles()) {
            $count = $this->units->changedUnits();
            $unitWords = $this->words->forUnit($this->reportUnit);
        }

        return StoppedRunLine::of(
            $this->words->profile,
            $this->words->forUnit(ReportUnit::File),
            $this->evaluated,
            $this->failed,
            $this->skipped - $this->notReached,
            $count,
            $this->dryRun,
            $unitWords,
        )->stopped('Stopped after ' . DurationFormatter::words($this->runTimeLimitReachedSeconds) . ', the time limit per run', $this->total);
    }

    /**
     * The sentence of a run whose every file or unit was deferred, as "Nothing was processed: 1
     * file was deferred because it is recently modified." and what happens to the files next. A
     * season or title run whose units changed some files before others were deferred leads with
     * `$changed`, such as "1 title changed", and counts the files deferred after it.
     */
    private function busySentence(?string $changed = null): string
    {
        $one = $this->deferred === 1;
        $files = $changed === null ? 'Nothing was processed: ' . CountFormatter::format($this->deferred) . ($one ? ' file' : ' files') : $changed . '; ' . CountFormatter::format($this->deferred) . ($one ? ' file' : ' files');
        // A file that waits for its Detailed MediaInfo is free, and what its run does next
        // follows who started the run and the Detailed MediaInfo setting, which the sentence on
        // the file's own row says.
        if (array_keys($this->deferredCauses) === [FileUseCause::DetailedMediaInfo->value]) {
            return $one
                ? $files . NameMark::fromStars(' waits for its *Detailed MediaInfo*. The row of the file in this run says what to do.')
                : $files . NameMark::fromStars(' wait for their *Detailed MediaInfo*. The row of each file in this run says what to do.');
        }
        if (array_keys($this->deferredCauses) === [FileUseCause::StatisticsWriter->value]) {
            return $one
                ? $files . ' waits for Tabularr to read which program wrote its statistics tags. The row of the file in this run says what to do.'
                : $files . ' wait for Tabularr to read which program wrote their statistics tags. The row of each file in this run says what to do.';
        }
        $them = $one ? 'it' : 'them';

        return $this->noted(sprintf(
            '%s deferred %s. %s',
            $changed === null ? $files . ($one ? ' was' : ' were') : $files,
            $this->deferralExplanation(),
            match (true) {
                $this->deferredRetried => 'Tabularr tries ' . $them . ' again by itself once ' . ($one ? 'it is' : 'they are') . ' free.',
                $this->repeatsAutomatically => 'The next scheduled run retries ' . $them . '.',
                default => 'Retry ' . $them . ' from the task list once ' . ($one ? 'it is' : 'they are') . ' free.',
            },
        ));
    }

    /**
     * Why a run that processed nothing skipped its files, as "Nothing was processed, because
     * Tabularr may not write to 1 file." followed by the reason the files report.
     *
     * The reason is what each refused file reports, which names the real cause: the Library
     * Access setting, a library a person set to read only, or a library folder Tabularr cannot
     * write to. When the files report several reasons, the row of each file says which.
     */
    private function readOnlySentence(): string
    {
        $one = $this->readOnly === 1;
        $sentence = sprintf(
            'Nothing was processed, because Tabularr may not write to %s.',
            CountFormatter::withNoun($this->readOnly, 'file', 'files'),
        );
        $reasons = array_keys($this->readOnlyReasons);
        if (count($reasons) === 1 && $this->readOnlyReasons[$reasons[0]] === $this->readOnly) {
            $reason = rtrim($reasons[0]);

            return $sentence . ' ' . (preg_match('/[.!?]\z/', $reason) === 1 ? $reason : $reason . '.');
        }
        if ($reasons === []) {
            return $sentence;
        }

        return $sentence . ($one ? '' : ' The row of each file in this run says why.');
    }

    /**
     * The run's counts in the task's own words, as "961 series and movies not locked.", for a task
     * that names its rows or what happened to the rows it left alone, or null for a task that
     * counts plain files. The Events page puts it after the task's name.
     */
    public function countedInWords(): ?string
    {
        if (!$this->reportUnit->groupsFiles() && $this->words->blocked === '') {
            return null;
        }
        $counted = $this->countedInUnits();

        return $counted->noted($counted->failed > 0 ? $counted->failureSentence() : $counted->describeBreakdownInWords() . '.');
    }

    private function noted(string $sentence): string
    {
        return $this->closingNote === '' ? $sentence : $sentence . ' ' . $this->closingNote;
    }

    /**
     * Names the check that withheld the files. One check reads as a clause on its own, and
     * several keep their counts, since no single clause is true of every file.
     */
    private function deferralExplanation(): string
    {
        $entries = FileUseCause::phrasedCounts($this->deferredCauses);
        $one = $this->deferred === 1;
        if ($entries === []) {
            return 'because another program was using ' . ($one ? 'it' : 'them');
        }
        if (count($entries) === 1) {
            $phrase = $entries[0]['phrase'];
            return str_starts_with($phrase, 'with ')
                ? 'because ' . ($one ? 'it has ' : 'they have ') . substr($phrase, strlen('with '))
                : 'because ' . ($one ? 'it is ' : 'they are ') . $phrase;
        }
        return 'because other programs may be using them (' . FileUseCause::formatCounts($this->deferredCauses) . ')';
    }

    /** The policies that protect the run's files, as `the safety policies "A" and "B"`. */
    private function policyNames(): string
    {
        $names = array_map(static fn(int|string $name): string => '"' . $name . '"', array_keys($this->protectedBy));
        $last = array_pop($names);

        return $names === []
            ? 'the safety policy ' . $last
            : 'the safety policies ' . implode(', ', $names) . (count($names) > 1 ? ',' : '') . ' and ' . $last;
    }

    /**
     * The sentence of a run in which files failed, counted as the progress column beside the Task
     * Dashboard row counts them, as in "3,346 of 65,642 files failed, 62,296 were checked, and
     * 3,171 would change.".
     */
    private function failureSentence(): string
    {
        $clauses = [sprintf('%s of %s failed', CountFormatter::format($this->failed), $this->words->forUnit($this->reportUnit)->items($this->total))];
        if ($this->checked() > 0) {
            $clauses[] = CountFormatter::withNoun($this->checked(), 'was checked', 'were checked');
        }
        foreach ($this->effectClauses() as $clause) {
            $clauses[] = $clause;
        }
        if ($this->plainlySkipped() > 0) {
            $reasons = $this->skipReasons();
            $clauses[] = CountFormatter::withNoun($this->plainlySkipped(), 'was skipped', 'were skipped') . ($reasons === '' ? '' : ' (' . $reasons . ')');
        }
        if ($this->blocked() > 0) {
            $clauses[] = CountFormatter::withNoun($this->blocked(), 'was ' . $this->words->blockedWords(), 'were ' . $this->words->blockedWords()) . $this->blockedReasons();
        }

        return ListWords::joined($clauses) . '.';
    }

    /**
     * Compact "N checked, N changed, N matches, N skipped of TOTAL" phrase of the completed
     * message. A task that names its rows or what happened to its blocked rows counts them in
     * those words, as "961 series and movies not locked", because a phrase such as "not
     * locked" cannot stand before "of 961".
     */
    private function describeBreakdown(): string
    {
        if ($this->reportUnit->groupsFiles() || $this->words->blocked !== '') {
            return $this->describeBreakdownInWords();
        }
        $parts = [CountFormatter::format($this->checked()) . ' checked'];
        if ($this->changed > 0) {
            $parts[] = CountFormatter::format($this->changed) . ' changed';
        }
        if ($this->staged > 0) {
            $parts[] = CountFormatter::format($this->staged) . ' staged';
        }
        if ($this->wouldChange > 0) {
            $parts[] = CountFormatter::format($this->wouldChange) . ' would change';
        }
        if ($this->matched > 0) {
            $parts[] = CountFormatter::withNoun($this->matched, 'match', 'matches');
        }
        if ($this->plainlySkipped() > 0) {
            $reasons = $this->skipReasons();
            $parts[] = $reasons === ''
                ? CountFormatter::format($this->plainlySkipped()) . ' skipped'
                : sprintf('%s skipped (%s)', CountFormatter::format($this->plainlySkipped()), $reasons);
        }
        if ($this->blocked() > 0) {
            $parts[] = CountFormatter::format($this->blocked()) . ' ' . $this->words->blockedWords() . $this->blockedReasons();
        }

        return implode(', ', $parts) . ' of ' . CountFormatter::format($this->total);
    }

    /**
     * The completed message's counts in the task's own words, with the rows they count named in
     * the first, as "4 title folders checked, 4 changed" or "14 files checked, 4 not rescanned",
     * so the line reads as a sentence. A run that checked nothing leaves out "0 checked" when
     * another clause says what happened, as in "1,100 title folders blocked".
     */
    private function describeBreakdownInWords(): string
    {
        $clauses = [];
        if ($this->checked() > 0) {
            $clauses[] = [$this->checked(), 'checked'];
        }
        if ($this->changed > 0) {
            $clauses[] = [$this->changed, 'changed'];
        }
        if ($this->staged > 0) {
            $clauses[] = [$this->staged, 'staged'];
        }
        if ($this->wouldChange > 0) {
            $clauses[] = [$this->wouldChange, 'would change'];
        }
        if ($this->matched > 0) {
            $clauses[] = [$this->matched, 'matched'];
        }
        if ($this->plainlySkipped() > 0) {
            $reasons = $this->skipReasons();
            $clauses[] = [$this->plainlySkipped(), 'skipped' . ($reasons === '' ? '' : ' (' . $reasons . ')')];
        }
        if ($this->blocked() > 0) {
            $clauses[] = [$this->blocked(), $this->words->blockedWords() . $this->blockedReasons()];
        }
        if ($clauses === []) {
            $clauses[] = [0, 'checked'];
        }
        $words = $this->words->forUnit($this->reportUnit);
        $parts = [];
        foreach ($clauses as $index => [$count, $what]) {
            $parts[] = ($index === 0 ? $words->items($count) : CountFormatter::format($count)) . ' ' . $what;
        }

        return implode(', ', $parts);
    }

    /**
     * The checked files the task monitor lists under its Changed, Unchanged, and Staged tabs,
     * which leaves out those it lists under Blocked.
     */
    private function checked(): int
    {
        return max(0, $this->evaluated - $this->blockedChecked);
    }

    /** The skipped files the task monitor lists under Skipped and Deferred rather than Blocked. */
    private function plainlySkipped(): int
    {
        return max(0, $this->skipped - $this->blockedSkipped);
    }

    /**
     * The files the task monitor lists under Blocked, as "3 files were blocked" with the named
     * parts of the count, or '' for a run that blocked none, so a sentence about the run names them
     * rather than tell them as checked.
     */
    public function blockedFiles(): string
    {
        $blocked = $this->blocked();

        return $blocked === 0 ? '' : CountFormatter::withNoun($blocked, 'file was', 'files were') . ' ' . $this->words->blockedWords() . $this->blockedReasons();
    }

    /**
     * The files the task monitor lists under Skipped and Deferred, as "1 file was skipped" with the
     * reasons the run line gives them, or '' for a run that skipped none, so a sentence about the
     * run names them as its run line does.
     */
    public function skippedFiles(): string
    {
        $skipped = $this->plainlySkipped();
        if ($skipped === 0) {
            return '';
        }
        $reasons = $this->skipReasons();

        return CountFormatter::withNoun($skipped, 'file was skipped', 'files were skipped') . ($reasons === '' ? '' : ' (' . $reasons . ')');
    }

    /** The files the run checked, without those the task monitor lists under Blocked. */
    public function checkedFiles(): int
    {
        return $this->checked();
    }

    /** The files the task monitor lists under Blocked. */
    private function blocked(): int
    {
        return $this->blockedSkipped + $this->blockedChecked;
    }

    /**
     * The named parts of the blocked count, as " (1 read only, 2 outside every library)", or ''.
     * They ride inside the blocked count once the run counted its blocked files, and inside the
     * skip count of a summary that did not.
     */
    private function blockedReasons(): string
    {
        $reasons = $this->blockedSkipped > 0 ? $this->blockedSkipReasons() : [];

        return $reasons === [] ? '' : ' (' . implode(', ', $reasons) . ')';
    }

    /** @return list<string> The read-only refusals and the files outside every library, as "1 read only". */
    private function blockedSkipReasons(): array
    {
        $reasons = [];
        if ($this->readOnly > 0) {
            $reasons[] = CountFormatter::format($this->readOnly) . ' read only';
        }
        if ($this->outsideLibrary > 0) {
            $reasons[] = CountFormatter::format($this->outsideLibrary) . ' outside every library';
        }

        return $reasons;
    }

    /** @return list<string> What the run did to the files it checked, as "3 changed". */
    private function effectClauses(): array
    {
        $clauses = [];
        if ($this->changed > 0) {
            $clauses[] = CountFormatter::format($this->changed) . ' changed';
        }
        if ($this->staged > 0) {
            $clauses[] = CountFormatter::format($this->staged) . ' staged';
        }
        if ($this->wouldChange > 0) {
            $clauses[] = CountFormatter::format($this->wouldChange) . ' would change';
        }
        if ($this->matched > 0) {
            $clauses[] = CountFormatter::format($this->matched) . ' matched';
        }

        return $clauses;
    }

    /**
     * The named parts of the skip count, as "2 deferred: 2 in use, 1 read only", or ''. They ride
     * inside the count they belong to, rather than as further numbers that would not add up
     * against the total.
     */
    private function skipReasons(): string
    {
        $reasons = [];
        if ($this->deferred > 0) {
            $breakdown = FileUseCause::formatCounts($this->deferredCauses);
            $reasons[] = CountFormatter::format($this->deferred) . ' deferred' . ($breakdown === '' ? '' : ': ' . $breakdown);
        }
        if ($this->blockedSkipped === 0) {
            array_push($reasons, ...$this->blockedSkipReasons());
        }
        foreach ($this->protectedBy as $policy => $count) {
            $reasons[] = CountFormatter::format($count) . ' protected by "' . $policy . '"';
        }
        foreach ($this->waitingInStagedFiles as $task => $count) {
            $reasons[] = CountFormatter::format($count) . ' with ' . ($count === 1 ? 'an output' : 'outputs') . ($task === '' ? '' : ' of ' . $task) . NameMark::fromStars(' waiting in *Staged Files*');
        }

        return implode(', ', $reasons);
    }
}

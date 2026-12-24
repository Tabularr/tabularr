<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

use App\Connections\Registry\OnlyConnectionOutages;
use App\Library\FileUse\FileUseCause;
use App\Tasks\Execution\History\OutcomeTally;

/**
 * In-memory per-run tally of the canonical accounting counts, mirroring the
 * `jobs.result_*` columns. One execution-resolution triple, evaluated plus failed plus
 * skipped summing to total, and the orthogonal effect counts changed, matched and
 * would_change, which are subsets of evaluated.
 *
 * `currentTitleNeedsUpdate` is a transient per-title flag driving Servarr rescans. It is
 * an internal modifier rather than an accounting bucket.
 */
class ProcessState
{
    private int $totalEvaluated = 0;
    private int $totalFailed = 0;

    /** The failed items that failed only because the run could not read a connection. */
    private int $totalFailedForConnections = 0;
    private int $totalSkipped = 0;

    /**
     * The subset of `totalSkipped` the run was denied rather than declined, meaning files
     * a file use check blocked. It is not a fourth bucket: every deferral is also
     * counted in `totalSkipped`, so the resolution triple still sums to `totalItems`. It
     * exists so the run can say whether it accomplished nothing because there was nothing
     * to do, or because it could not get at the files.
     */
    private int $totalDeferred = 0;
    /** @var array<string, int> */
    private array $deferredCauses = [];

    /**
     * The paths of the deferred files, in the order they were deferred. A task whose run
     * cannot recur, such as Import Files, reads them to queue the files again.
     *
     * @var list<string>
     */
    private array $deferredPaths = [];

    /**
     * The other named subset of `totalSkipped`, holding the items refused because library
     * access is read only. It sits beside `totalDeferred` and behaves the same way: every
     * one is also counted in `totalSkipped`, so the resolution triple still sums to
     * `totalItems`, and it exists so the run's closing sentence can say why it processed
     * nothing.
     */
    private int $totalSkippedReadOnly = 0;

    /**
     * How many of the read-only refusals gave each reason, by the sentence the refused file
     * reports, such as the library folder Tabularr cannot write to, so the run's closing
     * sentence can name the real cause rather than a setting the person never chose.
     *
     * @var array<string, int>
     */
    private array $readOnlyReasons = [];

    /**
     * The third named subset of `totalSkipped`, holding the files skipped because they are
     * outside every library and so have no identity to record a run against. Every one is also
     * counted in `totalSkipped`, as with the two subsets above.
     */
    private int $totalSkippedOutsideLibrary = 0;

    /**
     * How many files each title tag safety policy kept from the run, by its name. Every one is
     * also counted in `totalSkipped`, as with the subsets above.
     *
     * @var array<string, int>
     */
    private array $protectedBy = [];

    /**
     * How many files the run skipped because an output waits for them in Staged Files, by the name
     * of the task that made the output, which is empty for this task's own. Every one is also
     * counted in `totalSkipped`.
     *
     * @var array<string, int>
     */
    private array $waitingInStagedFiles = [];

    private int $totalSkippedRunTimeLimit = 0;

    /**
     * The subsets of `totalSkipped` and `totalEvaluated` whose rows the task monitor lists under
     * Blocked, because the reason says the task could not do its work on the file, or the library
     * is read only. They are not further buckets, so the triple still sums to `totalItems`, and
     * they exist so the closing sentence names the same numbers as the monitor's tabs.
     */
    private int $totalBlockedSkipped = 0;
    private int $totalBlockedChecked = 0;

    /** Files that left their other hard links behind, and the bytes their own copies take. */
    private int $brokenHardLinks = 0;
    private int $brokenHardLinkBytes = 0;

    private int $runTimeLimitReachedSeconds = 0;
    private bool $runTimeLimitReachedInDryRun = false;

    /** Why the run's list of files could not be written, so it stopped before its first file, or '' when it was. */
    private string $listNotWritten = '';

    /** The sentence of a run that stopped before its first file because every file needs something missing, or ''. */
    private string $stoppedAtStart = '';
    private bool $itemStarted = false;

    private int $totalChanged = 0;
    private int $totalMatched = 0;
    private int $totalWouldChange = 0;
    /** The checked files whose output waits in Staged Files, which the task monitor lists under Staged. */
    private int $totalStaged = 0;

    private int $totalItems = 0;
    private int $scopeFileCount = 0;

    /**
     * The files the run named and could not see. They are not among the items.
     *
     * @var list<string>
     */
    private array $unseenFiles = [];

    /** What the processor adds to the run's closing line. */
    private string $closingNote = '';

    /** Whether the run left part of its scope unchecked, which its processor says after its closing note. */
    private bool $scopeIncomplete = false;

    /** The sentence that names the connections the run could not read, which leads its closing line. */
    private string $closingLead = '';

    /** The problem the lead names when it is only connections the run could not read, else null. */
    private ?OnlyConnectionOutages $leadOnlyOutages = null;

    /** The unit the run reports by, File for a run that gives each file its row. */
    private ReportUnit $reportUnit = ReportUnit::File;

    /** How many of a season or title run's units ended in each tab, or null for a file run. */
    private ?OutcomeTally $unitTally = null;

    /** Whether the task queued its deferred files again by itself, so it tries them again once they are free. */
    private bool $deferredRetried = false;
    private int $currentItemNumber = 0;
    private bool $currentTitleNeedsUpdate = false;

    /**
     * Zero every per-run tally back to its initial state.
     *
     * This object is a container singleton, one instance per process, while a single
     * worker process drains multiple queued jobs sequentially. Without a per-run reset the
     * increment-only counters leak from one job into the next, and one failed item leaves
     * `totalFailed` marking every later job in that worker with errors. It is called once
     * at the top of {@see \App\Tasks\Batch\Processors\BatchProcessor::run()}, the per-run
     * entry point.
     */
    public function reset(): void
    {
        $this->totalEvaluated = 0;
        $this->totalFailed = 0;
        $this->totalSkipped = 0;
        $this->totalDeferred = 0;
        $this->deferredCauses = [];
        $this->deferredPaths = [];
        $this->totalSkippedReadOnly = 0;
        $this->readOnlyReasons = [];
        $this->totalSkippedOutsideLibrary = 0;
        $this->protectedBy = [];
        $this->waitingInStagedFiles = [];
        $this->totalSkippedRunTimeLimit = 0;
        $this->totalBlockedSkipped = 0;
        $this->totalBlockedChecked = 0;
        $this->brokenHardLinks = 0;
        $this->brokenHardLinkBytes = 0;
        $this->runTimeLimitReachedSeconds = 0;
        $this->runTimeLimitReachedInDryRun = false;
        $this->listNotWritten = '';
        $this->stoppedAtStart = '';
        $this->itemStarted = false;
        $this->totalChanged = 0;
        $this->totalMatched = 0;
        $this->totalWouldChange = 0;
        $this->totalStaged = 0;
        $this->totalItems = 0;
        $this->scopeFileCount = 0;
        $this->unseenFiles = [];
        $this->closingNote = '';
        $this->scopeIncomplete = false;
        $this->closingLead = '';
        $this->leadOnlyOutages = null;
        $this->totalFailedForConnections = 0;
        $this->reportUnit = ReportUnit::File;
        $this->unitTally = null;
        $this->deferredRetried = false;
        $this->currentItemNumber = 0;
        $this->currentTitleNeedsUpdate = false;
    }

    public function hasStartedItem(): bool
    {
        return $this->itemStarted;
    }

    public function markItemStarted(): void
    {
        $this->itemStarted = true;
    }

    /** Records the time limit that stopped the run, and whether the run was a dry run, whose line counts what it found. */
    public function markRunTimeLimitReached(int $seconds, bool $dryRun): void
    {
        $this->runTimeLimitReachedSeconds = $seconds;
        $this->runTimeLimitReachedInDryRun = $dryRun;
    }

    /** Records that the run stopped before its first file because its list of files could not be written, and why. */
    public function markListNotWritten(string $reason): void
    {
        $this->listNotWritten = $reason;
    }

    public function getListNotWritten(): string
    {
        return $this->listNotWritten;
    }

    /**
     * Records that the run stopped before its first file because every file needs a tool or a model
     * that cannot run here, with the sentence that names it.
     */
    public function markStoppedAtStart(string $sentence): void
    {
        $this->stoppedAtStart = $sentence;
    }

    public function getStoppedAtStart(): string
    {
        return $this->stoppedAtStart;
    }

    public function getRunTimeLimitReachedSeconds(): int
    {
        return $this->runTimeLimitReachedSeconds;
    }

    public function runTimeLimitReachedInDryRun(): bool
    {
        return $this->runTimeLimitReachedInDryRun;
    }

    public function incrementTotalSkippedRunTimeLimit(): void
    {
        $this->totalSkippedRunTimeLimit++;
    }

    public function getTotalSkippedRunTimeLimit(): int
    {
        return $this->totalSkippedRunTimeLimit;
    }

    // Getters

    public function getTotalEvaluated(): int
    {
        return $this->totalEvaluated;
    }

    public function getTotalFailed(): int
    {
        return $this->totalFailed;
    }

    public function getTotalSkipped(): int
    {
        return $this->totalSkipped;
    }

    /** The subset of {@see getTotalSkipped()} that was denied, not declined. */
    public function getTotalDeferred(): int
    {
        return $this->totalDeferred;
    }

    /** @return array<string, int> Counts by the check that deferred each file. */
    public function getDeferredCauses(): array
    {
        return $this->deferredCauses;
    }

    /** @return list<string> The paths this run listed the deferred files under. */
    public function getDeferredPaths(): array
    {
        return $this->deferredPaths;
    }

    /** The subset of {@see getTotalSkipped()} the read-only setting refused. */
    public function getTotalSkippedReadOnly(): int
    {
        return $this->totalSkippedReadOnly;
    }

    /** @return array<string, int> How many read-only refusals gave each reason, by the sentence the file reports. */
    public function getReadOnlyReasons(): array
    {
        return $this->readOnlyReasons;
    }

    /** The subset of {@see getTotalSkipped()} that is outside every library. */
    public function getTotalSkippedOutsideLibrary(): int
    {
        return $this->totalSkippedOutsideLibrary;
    }

    /** @return array<string, int> The subset of {@see getTotalSkipped()} whose output waits, by the task that made it. */
    public function getWaitingInStagedFiles(): array
    {
        return $this->waitingInStagedFiles;
    }

    /** @return array<string, int> The subset of {@see getTotalSkipped()} each safety policy protects. */
    public function getProtectedBy(): array
    {
        return $this->protectedBy;
    }

    public function getTotalChanged(): int
    {
        return $this->totalChanged;
    }

    public function getTotalMatched(): int
    {
        return $this->totalMatched;
    }

    public function getTotalWouldChange(): int
    {
        return $this->totalWouldChange;
    }

    public function getTotalItems(): int
    {
        return $this->totalItems;
    }

    public function getScopeFileCount(): int
    {
        return $this->scopeFileCount;
    }

    public function getCurrentItemNumber(): int
    {
        return $this->currentItemNumber;
    }

    /**
     * The files the run has resolved, as evaluated plus failed plus skipped. It is the one
     * count progress reports, because it only grows and the monitor's "done" uses it too.
     */
    public function getSettledItems(): int
    {
        return $this->totalEvaluated + $this->totalFailed + $this->totalSkipped;
    }

    public function isCurrentTitleNeedsUpdate(): bool
    {
        return $this->currentTitleNeedsUpdate;
    }

    // Setters

    public function incrementTotalEvaluated(): void
    {
        $this->totalEvaluated++;
    }

    public function getTotalFailedForConnections(): int
    {
        return $this->totalFailedForConnections;
    }

    /** `$forConnection` says that the item failed only because the run could not read a connection. */
    public function incrementTotalFailed(bool $forConnection = false): void
    {
        $this->totalFailed++;
        $this->totalFailedForConnections += $forConnection ? 1 : 0;
    }

    public function incrementTotalSkipped(): void
    {
        $this->totalSkipped++;
    }

    /**
     * Record that a skip was a deferral. Call it alongside {@see incrementTotalSkipped()},
     * never instead of it, because a deferral is a skip that is also unfinished work.
     */
    public function incrementTotalDeferred(?FileUseCause $cause = null, ?string $connectionType = null, string $path = ''): void
    {
        $this->totalDeferred++;
        if ($path !== '') {
            $this->deferredPaths[] = $path;
        }
        $key = $cause?->carriesConnectionType() === true && $connectionType !== null
            ? $connectionType
            : ($cause ?? FileUseCause::Other)->value;
        $this->deferredCauses[$key] = ($this->deferredCauses[$key] ?? 0) + 1;
    }

    /**
     * Record that a skip was a read-only refusal, with the sentence the refused file reports
     * as its reason, or '' when it reports none. Call it alongside
     * {@see incrementTotalSkipped()}, never instead of it.
     */
    public function incrementTotalSkippedReadOnly(string $reason = ''): void
    {
        $this->totalSkippedReadOnly++;
        $reason = trim($reason);
        if ($reason !== '') {
            $this->readOnlyReasons[$reason] = ($this->readOnlyReasons[$reason] ?? 0) + 1;
        }
    }

    public function getTotalBlockedSkipped(): int
    {
        return $this->totalBlockedSkipped;
    }

    public function getTotalBlockedChecked(): int
    {
        return $this->totalBlockedChecked;
    }

    /**
     * Record that a file's row is listed under Blocked. Call it alongside the count of the file's
     * resolution, never instead of it, with whether that resolution was a skip.
     */
    public function recordBlocked(bool $skipped): void
    {
        if ($skipped) {
            $this->totalBlockedSkipped++;
        } else {
            $this->totalBlockedChecked++;
        }
    }

    /**
     * Record that a skip was a file outside every library. Call it alongside
     * {@see incrementTotalSkipped()}, never instead of it.
     */
    public function incrementTotalSkippedOutsideLibrary(): void
    {
        $this->totalSkippedOutsideLibrary++;
    }

    /**
     * Record that a skip was a file a safety policy protects. Call it alongside
     * {@see incrementTotalSkipped()}, never instead of it.
     */
    public function recordProtected(string $policyName): void
    {
        $this->protectedBy[$policyName] = ($this->protectedBy[$policyName] ?? 0) + 1;
    }

    /**
     * Record that a skip was a file whose output waits in Staged Files, with the name of the task
     * that made the output, or '' for this task's own. Call it alongside
     * {@see incrementTotalSkipped()}, never instead of it.
     */
    public function recordWaitingInStagedFiles(string $taskName): void
    {
        $this->waitingInStagedFiles[$taskName] = ($this->waitingInStagedFiles[$taskName] ?? 0) + 1;
    }

    public function recordBrokenHardLink(int $bytes): void
    {
        $this->brokenHardLinks++;
        $this->brokenHardLinkBytes += max(0, $bytes);
    }

    public function getBrokenHardLinks(): int
    {
        return $this->brokenHardLinks;
    }

    public function getBrokenHardLinkBytes(): int
    {
        return $this->brokenHardLinkBytes;
    }

    public function incrementTotalChanged(): void
    {
        $this->totalChanged++;
    }

    public function incrementTotalMatched(): void
    {
        $this->totalMatched++;
    }

    public function incrementTotalWouldChange(): void
    {
        $this->totalWouldChange++;
    }

    /** Record that a checked file's output waits in Staged Files. Call it alongside the count of its resolution. */
    public function incrementTotalStaged(): void
    {
        $this->totalStaged++;
    }

    public function getTotalStaged(): int
    {
        return $this->totalStaged;
    }

    public function incrementCurrentFileNumber(): void
    {
        $this->currentItemNumber++;
    }

    public function setTotalItems(int $value): void
    {
        $this->totalItems = $value;
    }

    public function setScopeFileCount(int $value): void
    {
        $this->scopeFileCount = max(0, $value);
    }

    public function setClosingNote(string $note): void
    {
        $this->closingNote = $note;
    }

    public function getClosingNote(): string
    {
        return $this->closingNote;
    }

    public function setScopeIncomplete(bool $incomplete): void
    {
        $this->scopeIncomplete = $incomplete;
    }

    public function isScopeIncomplete(): bool
    {
        return $this->scopeIncomplete;
    }

    /** `$onlyOutages` is the problem the lead names when it is only connections the run could not read. */
    public function setClosingLead(string $lead, ?OnlyConnectionOutages $onlyOutages = null): void
    {
        $this->closingLead = trim($lead);
        $this->leadOnlyOutages = $onlyOutages;
    }

    public function leadOnlyOutages(): ?OnlyConnectionOutages
    {
        return $this->leadOnlyOutages;
    }

    /** Records the run's units once it is over, which its closing sentence counts in. */
    public function setUnits(ReportUnit $unit, OutcomeTally $tally): void
    {
        $this->reportUnit = $unit;
        $this->unitTally = $tally;
    }

    public function getReportUnit(): ReportUnit
    {
        return $this->reportUnit;
    }

    public function getUnitTally(): ?OutcomeTally
    {
        return $this->unitTally;
    }

    public function getClosingLead(): string
    {
        return $this->closingLead;
    }

    /**
     * Records that the task queued the files it deferred again by itself, so the run's
     * sentence says that Tabularr tries them again and does not ask a person to.
     */
    public function markDeferredRetried(): void
    {
        $this->deferredRetried = true;
    }

    public function deferredRetried(): bool
    {
        return $this->deferredRetried;
    }

    /** @param list<string> $files */
    public function setUnseenFiles(array $files): void
    {
        $this->unseenFiles = $files;
    }

    /** @return list<string> */
    public function getUnseenFiles(): array
    {
        return $this->unseenFiles;
    }

    public function setCurrentTitleNeedsUpdate(bool $value): void
    {
        $this->currentTitleNeedsUpdate = $value;
    }
}

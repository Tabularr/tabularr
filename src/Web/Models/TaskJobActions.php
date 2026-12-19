<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\MediaServer\MetadataLocks\LockedCounts;

/**
 * Which of the dashboard's per-job actions would show something, for a page's worth of
 * jobs.
 *
 * Availability is answered from the data rather than from a guess about the task's kind.
 * A job can open the monitor when it has per-file history rows, and the log when output
 * was captured. That is also correct for a user task that produced nothing, and it
 * corrects itself as a running job starts writing rows.
 *
 * Offering both on every row is what makes a dead end look live. A library scan writes no
 * per-file history rows, so its monitor opens empty and never updates, and it captures no
 * raw output, so its log modal shows only a header.
 *
 * @see \App\Web\Services\TaskJobActionResolver which builds this in one batched pass.
 */
final readonly class TaskJobActions
{
    /**
     * @param array<int, true> $withFileHistory Job ids that have at least one per-file history row.
     * @param array<int, true> $withLogs        Job ids that have captured output.
     * @param array<int, true> $perFileTasks    Job ids whose TASK works file by file, whether or
     *                                          not it has written a row yet.
     * @param array<int, int>  $renameMoves     Files each finished rename job can rename back, by
     *                                          job id. The sidecars that follow them are not counted.
     * @param array<int, true> $prunedRenames   Finished rename jobs that renamed files but whose
     *                                          move list was pruned with their task history.
     * @param array<int, string> $renameDetails What the undo of a rename to an episode order does
     *                                          beside the names, by job id.
     * @param array<int, LockedCounts> $lockUndos What Undo Lock would unlock, by lock job id.
     * @param array<int, int> $detailedWaits     Files each finished run left out because they
     *                                          wait for their Detailed MediaInfo, by job id.
     * @param array<int, true> $undoMoves       Finished jobs whose Undo moves files back to the
     *                                          folders they came from rather than renaming them.
     * @param array<int, int> $blockedFiles      Files each canceled or finished run could not do
     *                                          its work on, for a reason its task declares
     *                                          blocked, by job id.
     */
    public function __construct(
        private array $withFileHistory,
        private array $withLogs,
        private array $perFileTasks = [],
        private array $renameMoves = [],
        private array $prunedRenames = [],
        private array $renameDetails = [],
        private array $lockUndos = [],
        private array $detailedWaits = [],
        private array $undoMoves = [],
        private array $blockedFiles = [],
    ) {}

    /** The empty set. The log is inert and the monitor is still offered in its checklist body. */
    public static function none(): self
    {
        return new self([], [], []);
    }

    /**
     * Which body the monitor opens with. It is never null, because the button is always
     * live.
     *
     * The data picks the body rather than whether there is a button. A job's data is
     * written by its emits, so a run that has not emitted yet, or one whose producer
     * publishes late, looks identical to a run with nothing to show. A library scan spends
     * the first minutes of a large run building its file list without reporting a unit, so
     * a button gated on data is dead for the stretch someone opens the dashboard to check
     * on. A panel saying "waiting for the task to report its stages" is what the stages
     * body renders for an empty checklist, and it is true.
     *
     * A task's own declaration comes first for a user task. Rows are written as a run
     * goes, so a user task has none between its start and its first processed file, and
     * answering from data alone sends every freshly launched user task to the checklist
     * body. That body then reads "Waiting for the task to start" for the whole run,
     * because a user task publishes no stage checklist and nothing re-asks the question
     * once the rows appear. What the task is does not change mid-run, so a task declared
     * user-scope opens the file body from the first second, where the empty state is the
     * "Finding files" spinner and the rows fill in under it.
     *
     * A system task keeps the data-first rule. Per-file history wins where it exists,
     * because a task that touched files is asked about at the level of what happened to
     * those files, and no checklist answers that. The stage checklist is the fallback for
     * everything else, including a job that has published nothing: the panel renders
     * "waiting for the task to report its stages" while it runs and "this run reported no
     * stages" once it does not, so no lookup is needed.
     */
    public function monitorMode(int $jobId): TaskMonitorMode
    {
        if (isset($this->withFileHistory[$jobId]) || isset($this->perFileTasks[$jobId])) {
            return TaskMonitorMode::Files;
        }

        return TaskMonitorMode::Stages;
    }

    /** Whether the log modal would show captured output for this job. */
    public function canViewLog(int $jobId): bool
    {
        return isset($this->withLogs[$jobId]);
    }

    /** How many files Undo would rename back for this job, its sidecars aside, or 0 when it offers no Undo. */
    public function undoRenameCount(int $jobId): int
    {
        return $this->renameMoves[$jobId] ?? 0;
    }

    /** Whether this job's Undo moves files back to the folders they came from, which its button and question say. */
    public function undoMoves(int $jobId): bool
    {
        return isset($this->undoMoves[$jobId]);
    }

    /** What Undo does for this job beside the names, or ''. */
    public function undoRenameDetail(int $jobId): string
    {
        return $this->renameDetails[$jobId] ?? '';
    }

    /** What Undo would unlock for this job, or null when it offers no Undo. */
    public function undoLocks(int $jobId): ?LockedCounts
    {
        return $this->lockUndos[$jobId] ?? null;
    }

    /**
     * How many files the run left out because they wait for their Detailed MediaInfo, which
     * Read Detailed MediaInfo and Run Again reads and runs the task on, or 0 when it offers none.
     */
    public function detailedMediaInfoWaits(int $jobId): int
    {
        return $this->detailedWaits[$jobId] ?? 0;
    }

    /** How many files the run left blocked, which Retry Blocked runs the task on again. */
    public function blockedFiles(int $jobId): int
    {
        return $this->blockedFiles[$jobId] ?? 0;
    }

    /** Whether this job renamed files but its move list went with the pruned task history. */
    public function undoRenamePruned(int $jobId): bool
    {
        return isset($this->prunedRenames[$jobId]);
    }
}

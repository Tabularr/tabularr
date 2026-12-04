<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

/**
 * Job lifecycle: what the run is doing. It is the single authority for a job's run-level
 * state, in place of the string literals 'queued', 'running', 'completed' and 'failed'.
 *
 * This is the run's state, distinct from a per-item execution resolution in
 * {@see \App\Tasks\Batch\Results\ItemResolution}. A run that finished normally with some
 * item failures is `CompletedWithErrors` rather than `Failed`, and `Failed` is reserved for
 * a run-level fatal, where the run itself failed or could not reach normal finalization.
 * `TaskWorkerService` is the one terminal lifecycle authority.
 */
enum JobLifecycle: string
{
    /** Enqueued, not yet claimed by a worker. */
    case Queued = 'queued';

    /** Claimed and booting: the worker is spawned and the batch is not yet running. */
    case Starting = 'starting';

    /** Actively processing items. */
    case Running = 'running';

    /** A cancel was requested, and the run is winding down. */
    case CancelRequested = 'cancel_requested';

    /** The run ended normally with no item errors. */
    case Completed = 'completed';

    /** The run reached normal finalization but one or more items failed. */
    case CompletedWithErrors = 'completed_with_errors';

    /** The run failed fatally, reached its run limit or could not finalize normally. */
    case Failed = 'failed';

    /** The run was canceled before normal finalization. */
    case Canceled = 'canceled';

    /** The label shown for this lifecycle state. */
    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::Starting => 'Starting',
            self::Running => 'Running',
            self::CancelRequested => 'Cancel requested',
            self::Completed => 'Completed',
            self::CompletedWithErrors => 'Completed with errors',
            self::Failed => 'Failed',
            self::Canceled => 'Canceled',
        };
    }

    /**
     * Whether this is a terminal lifecycle state, meaning the run is over. It governs
     * first-terminal-write-wins in markFinished() and the eligibility gates.
     */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Completed, self::CompletedWithErrors, self::Failed, self::Canceled => true,
            default => false,
        };
    }

    /**
     * Whether a run that ends in this state reads 100 percent. Only a completed run does. A
     * failed or canceled run keeps the percent it reached, so its row says how far it got,
     * which is the rule the task monitor's script applies to a live event.
     */
    public function endsAtFullPercent(): bool
    {
        return $this === self::Completed || $this === self::CompletedWithErrors;
    }

    /** {@see endsAtFullPercent()} for a stored status string, false for one that is not a state. */
    public static function statusEndsAtFullPercent(string $status): bool
    {
        return self::tryFrom(strtolower(trim($status)))?->endsAtFullPercent() ?? false;
    }

    /** Whether a stored status string says the run failed, or a file of it did. */
    public static function reportsFailure(?string $status): bool
    {
        return $status === self::Failed->value || $status === self::CompletedWithErrors->value;
    }

    /**
     * The SQL literal list of every terminal status value, for a `status IN (...)` clause.
     * It is derived from {@see isTerminal()}, so it cannot drift from it, and the values are
     * enum constants rather than user input, so inlining them is safe.
     *
     * Use it instead of hand-writing the list. A status added to the enum reaches every
     * consumer, including markFinished's first-terminal-write-wins guard and both pruners'
     * reap-without-finished_at clauses, while a copied list would miss it, and a pruner
     * missing a terminal status leaves rows of that status immortal.
     */
    public static function terminalSqlList(): string
    {
        $values = [];
        foreach (self::cases() as $case) {
            if ($case->isTerminal()) {
                $values[] = "'" . $case->value . "'";
            }
        }

        return implode(', ', $values);
    }

    /**
     * Whether this state means the run is still active, claimed or working. The queue and
     * running-status gates read it.
     */
    public function isActive(): bool
    {
        return match ($this) {
            self::Starting, self::Running, self::CancelRequested => true,
            default => false,
        };
    }

    /** Whether the run has not finished yet, meaning it is queued or active. */
    public function isUnfinished(): bool
    {
        return $this === self::Queued || $this->isActive();
    }

    /**
     * Whether a raw status string names an unfinished run. An unknown status reads as
     * finished, as the hand-written status lists this replaces did.
     */
    public static function isUnfinishedStatus(string $status): bool
    {
        return self::tryFrom($status)?->isUnfinished() ?? false;
    }

    /**
     * The SQL literal list of every active status, plus queued when asked, for a
     * `status IN (...)` clause. It is derived like {@see terminalSqlList()}.
     */
    public static function activeSqlList(bool $includeQueued = false): string
    {
        $values = [];
        foreach (self::cases() as $case) {
            if ($includeQueued ? $case->isUnfinished() : $case->isActive()) {
                $values[] = "'" . $case->value . "'";
            }
        }
        return implode(', ', $values);
    }
}

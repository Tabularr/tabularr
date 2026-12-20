<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Connections\Registry\OnlyConnectionOutages;
use App\Connections\Registry\UnreadConnection;
use App\Core\Models\FailureCause;

/**
 * How a run ends: its terminal status, its one closing sentence, and whether it needs the
 * user's attention.
 *
 * The worker and the CLI both close jobs, and both read the verdict from here so a run
 * ends the same way whichever process ran it.
 *
 * A run needs attention when it failed, when some items failed, when every file was busy so
 * nothing happened, or when it covered less than its scope. Such a run keeps its message on
 * the job row and closes at warning level. Any other run closes at info with no message kept.
 */
final readonly class TaskTerminalVerdict
{
    private function __construct(
        public string        $status,
        public string        $message,
        public bool          $needsAttention,
        public ?FailureCause $cause = null,
        /** Whether the message is the failure count sentence alone, see {@see TaskRunSummary::messageIsFailureCount()}. */
        public bool          $messageIsFailureCount = false,
        /** @var list<UnreadConnection> the connections the run waits for, see {@see OnlyConnectionOutages}. */
        public array         $waitsFor = [],
    ) {}

    /**
     * The verdict a finished task's outcome carries. A payload-less run is completed with the
     * generic sentence, so a task that reports nothing still closes rather than staying open.
     */
    public static function fromOutcome(?TaskOutcome $outcome): self
    {
        $status = JobLifecycle::Completed->value;
        $message = 'Task completed.';
        if ($outcome instanceof TaskOutcome) {
            $status = $outcome->terminalStatus();
            $outcomeMessage = trim($outcome->terminalMessage());
            if ($outcomeMessage !== '') {
                $message = $outcomeMessage;
            }
        }

        // A run whose busy files Tabularr tries again by itself leaves a person nothing to do.
        $unfinished = $outcome instanceof TaskRunSummary && $outcome->accomplishedNothingBecauseFilesWereBusy() && !$outcome->deferredRetried;
        $scopeIncomplete = $outcome instanceof TaskRunSummary && $outcome->scopeIncomplete;

        return new self(
            $status,
            $message,
            $status === JobLifecycle::Failed->value
                || $status === JobLifecycle::CompletedWithErrors->value
                || $unfinished
                || $scopeIncomplete,
            self::causeOf($outcome?->onlyOutages()),
            messageIsFailureCount: $outcome instanceof TaskRunSummary && $outcome->messageIsFailureCount(),
            waitsFor: $outcome?->onlyOutages()->waiting ?? [],
        );
    }

    /**
     * A run that did not get to report an outcome, closed as failed with this sentence, and the
     * cause when it lies outside this machine, or the run's problem when it was only connections it
     * could not read.
     */
    public static function failed(string $message, ?FailureCause $cause = null, ?OnlyConnectionOutages $onlyOutages = null): self
    {
        return new self(JobLifecycle::Failed->value, $message, true, $cause ?? self::causeOf($onlyOutages), waitsFor: $onlyOutages->waiting ?? []);
    }

    /** The cause of a run whose only problem is connections the connection monitor holds unavailable already. */
    private static function causeOf(?OnlyConnectionOutages $onlyOutages): ?FailureCause
    {
        return $onlyOutages !== null && $onlyOutages->waiting === [] ? FailureCause::UnavailableConnection : null;
    }

    /** Whether the run failed, or a file of it did, which the command line's exit code says. */
    public function reportsFailure(): bool
    {
        return JobLifecycle::reportsFailure($this->status);
    }

    /** The level the closing progress line goes out at. */
    public function progressLevel(): string
    {
        return $this->needsAttention ? 'warning' : 'info';
    }

    /** The message kept on the job row, which is only a run that needs attention's. */
    public function storedMessage(): ?string
    {
        return $this->needsAttention ? $this->message : null;
    }
}

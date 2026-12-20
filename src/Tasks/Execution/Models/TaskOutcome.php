<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Connections\Registry\OnlyConnectionOutages;

/**
 * What a task hands back to the worker, so the worker, as the single lifecycle authority,
 * can close the job: the terminal lifecycle status, and the one human sentence describing
 * the run.
 *
 * `TaskWorkerService` writes the message to `jobs.latest_log_line` through the single
 * terminal progress event, so it is what the task monitor's "Last:" header, the dashboard
 * activity cards and the media-row snippet show. Write it for a user reading the dashboard
 * rather than for a log search: no `[ClassName]` prefix, and name what happened, as in
 * "Updated the statistics of all libraries: 12,400 titles, 138,000 files.", rather
 * than the fact that it finished.
 *
 * There are two implementations, matching the two shapes of task:
 *  - {@see TaskRunSummary}, for a per-item run, whose message is derived from its counts;
 *  - {@see SystemTaskOutcome}, for a system task with no per-item accounting, which supplies
 *    the sentence itself.
 *
 * A task that returns a payload-less Result still works, and falls back to the worker's
 * generic wording.
 */
interface TaskOutcome
{
    /** The persisted `jobs.status` value for a run that reached normal finalization. */
    public function terminalStatus(): string;

    /** One user-facing sentence describing what the run did. */
    public function terminalMessage(): string;

    /**
     * The problem of a run that ended with errors only because it could not read some connections,
     * or null when it met none or another one. Settings → Status does not count such a run once
     * the connection monitor holds every one of them unavailable.
     */
    public function onlyOutages(): ?OnlyConnectionOutages;

    /**
     * Whether this run is worth an entry in the event history.
     *
     * It filters background runs only, because a run the user started always records: they
     * are waiting to hear what it did. A scheduled scan that found nothing, and an idle
     * maintenance tick, did not happen as far as a history page is concerned, and around 240
     * of them a day fill the feed with noise.
     */
    public function notable(): bool;

    /**
     * Whether this run brings news a person acts on, such as Check for Updates finding a new
     * version, which raises a desktop notification even for a run nobody started. A run a
     * person started raises one whatever this says, see
     * {@see \App\Tasks\Execution\Support\DesktopNotice}.
     */
    public function bringsNews(): bool;
}

<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\TaskQueueRepository;

/**
 * Reports whether anything is running right now, and what it is called.
 *
 * Two features ask that before doing something a running task would not survive, and they
 * must not answer it differently:
 *
 *  - {@see \App\Tasks\System\InstallUpdateSystemTask}, where replacing the program
 *    files while a detached worker executes from them leaves a half-updated installation.
 *  - {@see \App\Web\Controllers\PowerController::quit()}, where App mode's window close stops
 *    the server, and a scan killed mid-write is work the user has to notice and redo.
 *
 * A database error is reported as a failure, never as an empty list. Not being able to find
 * out whether anything is running is not the same as nothing running, and the two answers
 * lead to a retry or to a corrupted installation. Both callers treat a failed Result as
 * something might be running, which is why this returns a Result rather than a bare array
 * that would invite `?? []`.
 *
 * A job that starts between this check and the caller acting on it is not covered, because
 * the scheduler could enqueue one a second later. Closing that would need a queue-wide pause
 * the engine does not have, and the window is a few seconds against a check that catches
 * every long-running job.
 *
 * @see docs/DESKTOP.md "Closing"
 */
final class RunningTaskInspector
{
    public function __construct(
        private readonly TaskQueueRepository $taskQueue,
        private readonly TaskRegistry        $taskRegistry,
        private readonly ResultHandler       $resultHandler,
    ) {}

    /**
     * The human labels of every task currently running, in alphabetical order.
     *
     * They are labels rather than ids because every caller renders this to a user, and the
     * label is what the task dashboard calls it. An id the registry does not know falls back
     * to the raw id, which should not happen and is not worth failing a shutdown over.
     *
     * @param string $exceptTaskKey a task key to leave out, being the caller's own job, which is by
     *                             definition running while it asks
     *
     * @return Result<list<string>> empty list = nothing is running; a FAILURE = could not
     *                              tell, which callers must not read as empty
     */
    public function runningLabels(string $exceptTaskKey = ''): Result
    {
        $running = $this->taskQueue->summarizeRunningByTaskKey()->log($this->resultHandler, __METHOD__);

        if ($running->isFailure()) {
            return Result::databaseFailure(
                'Could not read which tasks are running: ' . $running->getMessage(),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<string, int> $counts */
        $counts = $running->getValue();
        if ($exceptTaskKey !== '') {
            // The whole task, rather than one subtracted from its count. A caller asking
            // this is the only run of itself that can exist, at a parallel limit of 1, and
            // refusing would not be the useful thing to say about a second one.
            unset($counts[$exceptTaskKey]);
        }

        $labels = [];
        foreach (array_keys($counts) as $taskKey) {
            $labels[] = $this->taskRegistry->get($taskKey)?->getLabel() ?? $taskKey;
        }
        sort($labels);

        /** @var Result<list<string>> $result */
        $result = Result::successWithArray(
            $labels,
            CountFormatter::withNoun(count($labels), 'task', 'tasks') . ' running.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * The running tasks, named, with the verb that agrees with them, as in "Library Scan and
     * Deep Scan and Update are".
     *
     * They are named rather than counted, because "1 task is running" sends the user to the
     * dashboard to find out which, and the label is what the dashboard would tell them. The
     * verb comes back with the list because the caller is building a sentence around it, and
     * the agreement is not the caller's problem to solve twice.
     *
     * @param list<string> $labels as returned by {@see self::runningLabels()}
     */
    public function describe(array $labels): string
    {
        if ($labels === []) {
            return 'Nothing is';
        }

        $verb = count($labels) === 1 ? 'is' : 'are';

        return ListWords::joined($labels) . ' ' . $verb;
    }
}

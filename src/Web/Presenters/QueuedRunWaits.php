<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Background\WorkPauseReason;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\PathHolds;
use App\Tasks\Jobs\RunReach;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\WholeLibraryFolders;

/**
 * The line a queued run shows on the Tasks page while another run holds it back, such as "Waiting
 * for Rebuild File Added Dates #6000 to finish.", worked out from the runs that are active when the
 * page is drawn.
 *
 * A run queued behind a conflicting task stores "Waiting for a conflicting task to finish." when it
 * is queued, and keeps that line until it starts, so the line named no run, and it stayed after the
 * conflicting run ended while the run still waited for an earlier run of its own task. The rules
 * here are the queue's own, as {@see QueuedJobGate} applies them: a run waits
 * while a run of a task it conflicts with is starting, running, or stopping, while an earlier run
 * of its own task is active when the task runs one at a time, and, when its task changes files, while
 * a run at work or an earlier waiting run holds one of its paths, as {@see PathHolds} and
 * {@see RunReach} say. An earlier waiting run holds back only the runs of a task that never goes
 * ahead, such as a conversion, while a run at work it waits for started by
 * {@see QueuedJobGate::longSince()}. While a package replaces the program every run in the queue
 * waits for that, whatever else holds it. A run that waits for a later start, or for nothing these
 * rules name, keeps the line it stored.
 */
final readonly class QueuedRunWaits
{
    /** @param array<int, string> $lines The line of each queued run that another run holds back, by job id. */
    private function __construct(private array $lines) {}

    /** No line of its own for any run, for a view drawn without the active runs. */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @param list<TaskJob> $activeJobs Every run that has not ended.
     * @param ?WorkPauseReason $pause Why Tabularr starts no run now, or null when it does.
     */
    public static function of(array $activeJobs, TaskRegistry $registry, WholeLibraryFolders $libraries, ?WorkPauseReason $pause = null): self
    {
        $now = time();
        if ($pause === WorkPauseReason::ProgramReplacement) {
            $lines = [];
            foreach ($activeJobs as $job) {
                if ($job->status === JobLifecycle::Queued->value && !self::waitsForLaterStart($job, $now)) {
                    $lines[$job->id] = $pause->queueLine();
                }
            }

            return new self($lines);
        }
        $byId = $activeJobs;
        usort($byId, static fn(TaskJob $a, TaskJob $b): int => $a->id <=> $b->id);
        $lines = [];
        $held = new PathHolds();
        $heldForLong = new PathHolds();
        $longSince = QueuedJobGate::longSince();
        $jobs = [];
        foreach ($byId as $job) {
            $jobs[$job->id] = $job;
            $definition = $registry->get($job->taskKey);
            if ($definition !== null && $definition->mutatesFiles() && self::hasStarted($job)) {
                $reach = RunReach::of($definition, $job->options, $libraries);
                $held->hold($job->id, $job->targetPaths, $reach);
                if ($job->startedAt !== null && DbClock::normalize($job->startedAt) <= $longSince) {
                    $heldForLong->hold($job->id, $job->targetPaths, $reach);
                }
            }
        }
        $waiting = new PathHolds();
        $gaveUpTurn = new PathHolds();
        foreach ($byId as $queued) {
            if ($queued->status !== JobLifecycle::Queued->value || self::waitsForLaterStart($queued, $now)) {
                continue;
            }
            $definition = $registry->get($queued->taskKey);
            if ($definition === null) {
                continue;
            }
            $conflicting = $registry->conflictingTaskKeys($definition);
            $holders = [];
            foreach ($byId as $other) {
                if ($other->id === $queued->id) {
                    continue;
                }
                if (self::hasStarted($other) && in_array($other->taskKey, $conflicting, true)) {
                    $holders[] = $other;
                }
            }
            if ($holders === [] && (!$definition->allowDuplicateWhileRunning() || $definition->getParallelLimit() <= 1)) {
                foreach ($byId as $other) {
                    if ($other->id < $queued->id && $other->taskKey === $queued->taskKey && !self::waitsForLaterStart($other, $now)) {
                        $holders = [$other];
                        break;
                    }
                }
            }
            if ($holders === [] && $definition->mutatesFiles()) {
                $reach = RunReach::of($definition, $queued->options, $libraries);
                $staysBehind = $definition->neverGoesAhead() ? $gaveUpTurn->holderOf($queued->targetPaths, $reach) : null;
                $holderId = $held->holderOf($queued->targetPaths, $reach) ?? $waiting->holderOf($queued->targetPaths, $reach) ?? $staysBehind;
                if ($holderId !== null) {
                    $holders = [$jobs[$holderId]];
                    $keepsTurn = $staysBehind === null && $heldForLong->holderOf($queued->targetPaths, $reach) === null;
                    ($keepsTurn ? $waiting : $gaveUpTurn)->hold($queued->id, $queued->targetPaths, $reach);
                }
            }
            if ($holders === []) {
                continue;
            }
            $names = array_map(
                static fn(TaskJob $holder): string => ($registry->get($holder->taskKey)?->getLabel() ?? $registry->nameOf($holder->taskKey)) . ' #' . $holder->id,
                $holders,
            );
            $lines[$queued->id] = 'Waiting for ' . ListWords::joined($names) . ' to finish.';
        }

        return new self($lines);
    }

    /** The line the queued run shows, or `$stored` when no run holds it back. */
    public function lineFor(TaskJob $job, string $stored): string
    {
        return $this->lines[$job->id] ?? $stored;
    }

    private static function hasStarted(TaskJob $job): bool
    {
        return in_array($job->status, [JobLifecycle::Starting->value, JobLifecycle::Running->value, JobLifecycle::CancelRequested->value], true);
    }

    private static function waitsForLaterStart(TaskJob $job, int $now): bool
    {
        $startsAt = $job->notBefore === null || $job->notBefore === '' ? null : DbClock::parse($job->notBefore);

        return $startsAt !== null && $startsAt > $now;
    }
}

<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Tasks\Execution\Models\JobLifecycle;

/**
 * Whether a queued run waits for a start time set on it, its `not_before` still ahead, which is
 * the one authority the queue and every place that shows what runs now read.
 *
 * A run that waits for its start time is not supposed to run yet, so the queue claims it only
 * once the time has come, and nothing that shows what is running or about to run shows it: the
 * Task Dashboard's Active Now and its count, the top bar's task count, the sidebar's Task
 * Activity, the task chips of the Media Table, the scan buttons, and `tasks.queued` of the API's
 * system summary. A schedule that runs at
 * midnight would otherwise sit on every page all day as a queued run. A run that waits only for
 * a concurrency limit, a conflicting task, or another run has no start time ahead, so it is
 * really waiting to run and shows as it always did.
 *
 * A start time farther ahead than {@see SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS} was set
 * while the clock ran ahead, so the queue starts the run at once, and it counts as no wait here
 * either. The history keeps every run's row with its start time, so a person still finds a run
 * that waits and can stop it.
 */
final class StartTimeWait
{
    /**
     * When a run starts, as a Unix timestamp, while it waits for a start time that is still
     * ahead of `$now`, or null when it waits for none.
     */
    public static function startsAt(TaskJob $job, int $now): ?int
    {
        if ($job->status !== JobLifecycle::Queued->value || $job->notBefore === null) {
            return null;
        }
        $startsAt = DbClock::parse($job->notBefore);
        if ($startsAt === null || $startsAt <= $now || $startsAt > $now + SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS) {
            return null;
        }

        return $startsAt;
    }

    /** Whether a run waits for a start time that is still ahead of `$now`. */
    public static function holds(TaskJob $job, int $now): bool
    {
        return self::startsAt($job, $now) !== null;
    }

    /**
     * The runs of `$jobs` that do not wait for a start time, in their order, which are the runs
     * a place that shows what runs now shows.
     *
     * @param list<TaskJob> $jobs
     * @return list<TaskJob>
     */
    public static function withoutWaits(array $jobs, int $now): array
    {
        return array_values(array_filter($jobs, static fn(TaskJob $job): bool => !self::holds($job, $now)));
    }

    /**
     * How many milliseconds until the first of `$jobs` that waits for its start time starts, or 0
     * when none waits, so a place that leaves those runs out reads them again when one starts.
     *
     * @param list<TaskJob> $jobs
     */
    public static function msUntilNextStart(array $jobs, int $now): int
    {
        $next = null;
        foreach ($jobs as $job) {
            $startsAt = self::startsAt($job, $now);
            if ($startsAt !== null && ($next === null || $startsAt < $next)) {
                $next = $startsAt;
            }
        }

        return $next === null ? 0 : ($next - $now) * 1000;
    }

    /**
     * The SQL condition on a `jobs` row that holds while the run waits for a start time, as
     * {@see self::holds()} decides it with the database's clock. The limit is a literal integer.
     */
    public static function aheadSql(): string
    {
        return "(status = '" . JobLifecycle::Queued->value . "' AND not_before > CURRENT_TIMESTAMP AND not_before <= datetime('now', '+"
            . SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS . " seconds'))";
    }

    /**
     * The SQL condition on a `jobs` row that holds while the run does not wait for a start time,
     * the opposite of {@see self::aheadSql()}, which a read of the runs a page shows filters by
     * before its limit, so no number of waiting runs pushes a run that works now out of it. It is
     * written without NOT, because a queued row with no `not_before` makes the ahead condition
     * NULL rather than false.
     */
    public static function dueSql(): string
    {
        return "(status <> '" . JobLifecycle::Queued->value . "' OR " . self::overSql() . ')';
    }

    /**
     * The SQL condition under which a queued run's wait is over, which the queue claims by: it has
     * no start time, its start time has passed, or its start time lies farther ahead than any
     * launch waits.
     */
    public static function overSql(): string
    {
        return "(not_before IS NULL OR not_before <= CURRENT_TIMESTAMP OR not_before > datetime('now', '+"
            . SettingsRegistry::TASK_LAUNCH_DELAY_LIMIT_SECONDS . " seconds'))";
    }
}

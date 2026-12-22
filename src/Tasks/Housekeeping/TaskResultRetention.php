<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\Config;
use App\Core\Utils\DbClock;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Jobs\TaskJob;

/**
 * Says what the task result prunes have cleared from a finished run, by the cutoff
 * {@see TaskHistoryPruner} deletes by. No prune is recorded on the job row, so the answer
 * comes from the run's end and the settings.
 */
final readonly class TaskResultRetention
{
    private const int SECONDS_PER_DAY = 86400;

    public function __construct(private Config $config) {}

    /** The UTC timestamp text a run must have ended before to be pruned after `$days` days. */
    public static function cutoff(int $days, int $now): string
    {
        return DbClock::fromTimestamp($now - $days * self::SECONDS_PER_DAY);
    }

    /** Days after a run ends that its skipped and unchanged files are cleared, or 0 when pruning is off. */
    public function noopDays(): int
    {
        return $this->config->settingBool('tasks.prune.enabled')
            ? max(0, $this->config->settingInt('tasks.prune.noop_age_days'))
            : 0;
    }

    /** Days after a run ends that every file of its list is cleared, or 0 when pruning is off. */
    public function resultDays(): int
    {
        return $this->config->settingBool('tasks.prune.enabled')
            ? max(0, $this->config->settingInt('tasks.prune.age_days'))
            : 0;
    }

    /**
     * Whether the run's skipped and unchanged files were cleared by `$now`, a Unix time. A
     * terminal run with no `finished_at` ends at its last update, as the pruner reads it.
     */
    public function noopsCleared(TaskJob $job, int $now): bool
    {
        return self::endedBefore($job, $this->noopDays(), $now);
    }

    /** Whether every file of the run's list was cleared by `$now`, a Unix time, as {@see noopsCleared()} reads the run's end. */
    public function resultsCleared(TaskJob $job, int $now): bool
    {
        return self::endedBefore($job, $this->resultDays(), $now);
    }

    private static function endedBefore(TaskJob $job, int $days, int $now): bool
    {
        if ($days <= 0) {
            return false;
        }
        $endedAt = $job->finishedAt;
        if ($endedAt === null) {
            if (JobLifecycle::tryFrom($job->status)?->isTerminal() !== true) {
                return false;
            }
            $endedAt = $job->updatedAt !== '' ? $job->updatedAt : $job->createdAt;
        }

        return $endedAt !== '' && $endedAt < self::cutoff($days, $now);
    }

    /**
     * The tab counts of a run whose skipped and unchanged files were cleared, filled from
     * the job's own counts. The changed, staged and failed files are still listed.
     *
     * @param array<string, int> $listed Keyed by TaskMonitorTab value.
     * @return array<string, int>
     */
    public static function countsAfterNoopPrune(TaskJob $job, array $listed): array
    {
        $count = static fn(TaskMonitorTab $tab): int => max(0, $listed[$tab->value] ?? 0);
        $counts = $listed;
        $counts[TaskMonitorTab::Unchanged->value] = max(
            $count(TaskMonitorTab::Unchanged),
            $job->resultEvaluated - $count(TaskMonitorTab::Changed) - $count(TaskMonitorTab::Related) - $count(TaskMonitorTab::Staged),
        );
        $counts[TaskMonitorTab::Skipped->value] = max($count(TaskMonitorTab::Skipped), $job->resultSkipped);
        $counts[TaskMonitorTab::All->value] = max($count(TaskMonitorTab::All), $job->resultTotal);

        return $counts;
    }
}

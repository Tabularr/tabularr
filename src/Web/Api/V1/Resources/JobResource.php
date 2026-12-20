<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Core\Utils\NameMark;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Web\Api\V1\Http\Timestamp;

/**
 * A job, one run of a task, as v1 answers it. `components.schemas.Job` in
 * `api/openapi.yaml` describes the same shape.
 *
 * A scan whose launch named no kind runs the kind its task declares, so `scanGates` answers
 * that kind, as the scan itself and the task monitor read it.
 *
 * `counts` are always file counts. `unit` is what one row of the run's report stands for, `file`,
 * `season` or `title`, and a season or title run adds `unitCounts`, how many of its units ended in
 * each outcome, which a file run answers as null.
 */
final class JobResource
{
    public function __construct(
        private readonly TaskRegistry $taskRegistry,
        private readonly OptionKeys $optionKeys,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(TaskJob $job): array
    {
        $definition = $this->taskRegistry->get($job->taskKey);

        return [
            'id'                => $job->id,
            'taskKey'           => $job->taskKey,
            'taskName'          => $definition?->getLabel(),
            'status'            => $job->status,
            'percent'           => $job->percent,
            'targetPaths'       => $job->targetPaths,
            'runAll'            => $job->runsWholeScope(),
            'scanKind'          => ApiWord::of($job->scanGates() ?? $definition?->getScanPreset()),
            'origin'            => ApiWord::source($job->origin),
            'triggerSource'     => ApiWord::source($job->triggerSource),
            'presetNames'       => $job->presetNames,
            'presetUids'        => array_map(static fn(int $index): ?string => $job->presetUids[$index] ?? null, array_keys($job->presetNames)),
            'options'           => (object) $this->optionKeys->toCaller($job->taskKey, $job->taskOptions()),
            'dryRun'            => $job->isDryRun(),
            'counts'            => [
                'total'       => $job->resultTotal,
                'evaluated'   => $job->resultEvaluated,
                'changed'     => $job->resultChanged,
                'wouldChange' => $job->resultWouldChange,
                'matched'     => $job->resultMatched,
                'skipped'     => $job->resultSkipped,
                'deferred'    => $job->resultDeferred,
                'failed'      => $job->resultFailed,
            ],
            'unit'              => $job->reportUnit->value,
            'unitCounts'        => $job->reportUnit->groupsFiles() ? self::unitCounts($job) : null,
            'latestLogLine'     => $job->latestLogLine === null ? null : NameMark::plain($job->latestLogLine),
            'errorMessage'      => $job->errorMessage === null ? null : NameMark::plain($job->errorMessage),
            'retryOfJobId'      => $job->retryOfJobId,
            'dryRunJobId'       => $job->realRunOfJobId,
            'queuedAt'          => Timestamp::fromDb($job->queuedAt),
            'earliestStartAt'   => Timestamp::fromDb($job->notBefore),
            'startedAt'         => Timestamp::fromDb($job->startedAt),
            'finishedAt'        => Timestamp::fromDb($job->finishedAt),
            'cancelRequestedAt' => Timestamp::fromDb($job->cancelRequestedAt),
            'canceledAt'        => Timestamp::fromDb($job->canceledAt),
            'reviewedAt'        => Timestamp::fromDb($job->reviewedAt),
            'updatedAt'         => Timestamp::fromDb($job->updatedAt),
        ];
    }

    /** @return array<string, int> */
    private static function unitCounts(TaskJob $job): array
    {
        $units = $job->unitCounts;

        return [
            'total'     => $units->total(),
            'changed'   => $units->of(TaskMonitorTab::Changed),
            'unchanged' => $units->of(TaskMonitorTab::Unchanged),
            'staged'    => $units->of(TaskMonitorTab::Staged),
            'skipped'   => $units->of(TaskMonitorTab::Skipped),
            'deferred'  => $units->of(TaskMonitorTab::Deferred),
            'blocked'   => $units->of(TaskMonitorTab::Blocked),
            'failed'    => $units->of(TaskMonitorTab::Failed),
            'pending'   => $units->pending(),
        ];
    }
}

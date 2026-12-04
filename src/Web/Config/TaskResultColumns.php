<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\TaskResultFields;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Results\TaskResultState;
use App\Web\Services\MediaResultLayoutComposer;

/**
 * Resolves task result column definitions for the Media Table results view.
 *
 * A job's result columns come from one of two places, in order of preference:
 *  1. The per-job snapshot, meaning jobs.result_columns_json read as TaskJob::$resultColumns.
 *     The launch writes the task's declared columns, so it holds when the task's #[Task]
 *     attribute later changes. A generic Find run writes its preset's print fields as it runs.
 *  2. The task's live #[Task] resultColumns attribute, for a job with no snapshot.
 *
 * The run's layout and words travel in {@see \App\Tasks\Execution\Models\TaskResultSnapshot}.
 * The resolved definitions are mapped into column-preset format for the view-local result
 * layout composer.
 */
class TaskResultColumns
{
    /** The `meta.source` marker on the synthetic column configs this class produces. */
    public const string SOURCE = 'task_result';

    /**
     * Group heading for a result column's identity tooltip ("Task Result: Fixed").
     * These columns have no {@see MediaColumnReferenceCatalog} group to take a heading
     * from, so {@see \App\Web\Presenters\HeaderLabelResolver} uses this one.
     */
    public const string HEADER_GROUP_LABEL = 'Task run values';

    public function __construct(
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /**
     * Resolve the result column definitions for a job: the persisted per-job
     * snapshot when present, else the task definition's declared columns.
     *
     * @return array<int, array{key: string, label: string, type: string, scope: string}>
     */
    public function forJob(TaskJob $job): array
    {
        if ($job->resultColumns !== []) {
            return $job->resultColumns;
        }

        return $this->forTaskKey($job->taskKey);
    }

    /**
     * Return the result column definitions declared by a task's #[Task] attribute.
     *
     * @return array<int, array{key: string, label: string, type: string, scope: string}>
     */
    public function forTaskKey(string $taskKey): array
    {
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            return [];
        }

        return $definition->getResultColumns();
    }

    public function labelForTaskKey(string $taskKey): string
    {
        return $this->taskRegistry->nameOf($taskKey);
    }

    /**
     * Map resolved column definitions into the column-preset format, suitable for
     * composition into the visible column list.
     *
     * @param array<int, array{key: string, label: string, type: string, scope: string}> $columns
     * @return array<int, array{key: string, pinned: true, meta: array<string, mixed>}>
     */
    public function toPresetColumnsFor(array $columns): array
    {
        $result = [];
        foreach ($columns as $col) {
            $result[] = [
                'key'    => 'task_result.' . $col['key'],
                'pinned' => true,
                'meta'   => [
                    'label'  => $col['label'],
                    'type'   => $col['type'],
                    'scope'  => $col['scope'],
                    'source' => self::SOURCE,
                ],
            ];
        }
        return $result;
    }

    /**
     * The run's recorded values as the condition group the filter and style builders offer
     * on its results view. A finder's Result field lists every state in the run's words.
     *
     * @param array<int, array{key: string, label: string, type: string, scope: string}> $columns
     * @return array{group: string, label: string, multi_track: false, fields: list<array<string, mixed>>}
     */
    public function conditionGroupFor(array $columns, ?TaskResultWording $finderWording): array
    {
        $fields = [];
        if ($finderWording !== null) {
            $labels = [];
            foreach (TaskResultState::cases() as $state) {
                $labels[$state->value] = $state->label($finderWording);
            }
            $fields[] = [
                'field'         => TaskResultFields::RESULT_FIELD,
                'label'         => MediaResultLayoutComposer::RESULT_COLUMN_LABEL,
                'type'          => 'text',
                'value_type'    => 'static_enum',
                'operators'     => TaskResultFields::operators(TaskResultFields::KIND_RESULT),
                'static_values' => array_keys($labels),
                'value_labels'  => $labels,
            ];
        }
        foreach ($columns as $col) {
            if (!TaskResultFields::isField($col['key']) || $col['key'] === TaskResultFields::RESULT_FIELD) {
                continue;
            }
            $fields[] = [
                'field'      => $col['key'],
                'label'      => $col['label'],
                'type'       => TaskResultFields::filterType($col['type'], $col['scope']),
                'value_type' => 'free',
                'operators'  => TaskResultFields::operators(TaskResultFields::kind($col['type'], $col['scope'])),
            ];
        }

        return ['group' => TaskResultFields::SOURCE, 'label' => self::HEADER_GROUP_LABEL, 'multi_track' => false, 'fields' => $fields];
    }

    /**
     * Return the prefixed column keys for resolved column definitions.
     *
     * @param array<int, array{key: string, label: string, type: string, scope: string}> $columns
     * @return string[]
     */
    public function toColumnKeysFor(array $columns): array
    {
        return array_map(
            static fn(array $col): string => 'task_result.' . $col['key'],
            $columns,
        );
    }
}

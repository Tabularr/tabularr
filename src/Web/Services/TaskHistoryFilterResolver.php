<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskDashboardKind;
use App\Tasks\Jobs\TaskHistoryFilter;
use App\Web\Http\Request;
use App\Web\Models\TaskDashboardDateRange;

/**
 * Reads the Task Dashboard history filter from a request.
 *
 * The history partial and every action on "the runs matching the filter" resolve through
 * here, from the same fields the list sends: `status`, `trigger_source`, `search`,
 * `date_range`, `kind` and `show_reviewed`. A search also matches the task labels the
 * registry declares, because a user searches by the name the page shows.
 */
final readonly class TaskHistoryFilterResolver
{
    public function __construct(
        private TaskRegistry $taskRegistry,
        private MountMapResolver $mountMapResolver,
    ) {}

    /** The filter a request names, with the range measured back from `$now`. */
    public function resolve(Request $request, ?int $now = null): TaskHistoryFilter
    {
        $status = strtolower(trim($request->getStringInput('status')));
        if ($status === 'all') {
            $status = '';
        }
        $source = trim($request->getStringInput('trigger_source'));
        $search = $this->serverSearch(trim($request->getStringInput('search')));

        return new TaskHistoryFilter(
            status: $status !== '' ? $status : null,
            triggerSource: $source !== '' ? $source : null,
            search: $search !== '' ? $search : null,
            historySince: $this->dateRange($request)->since($now ?? time()),
            kind: TaskDashboardKind::fromInput($request->getStringInput('kind')),
            matchingTaskKeys: $this->taskKeysMatchingLabel($search),
            showReviewed: $request->getStringInput('show_reviewed') === '1',
        );
    }

    /** The History range a request names, defaulting to a month. */
    public function dateRange(Request $request): TaskDashboardDateRange
    {
        return TaskDashboardDateRange::fromInput($request->getStringInput('date_range'));
    }

    /** Search paths use server roots and separators before whitespace separates the words. */
    private function serverSearch(string $search): string
    {
        $mapped = $this->mountMapResolver->mapClientToServer($search);
        if ($mapped !== $search) {
            return PathNormalizer::toUnix($mapped);
        }
        $mapped = preg_replace_callback(
            '/"[^"]*"|[^\s"]+/u',
            function (array $match): string {
                $quoted = str_starts_with($match[0], '"');
                $term = $quoted ? substr($match[0], 1, -1) : $match[0];
                $server = $this->mountMapResolver->mapClientToServer($term);

                return $quoted ? '"' . $server . '"' : $server;
            },
            $search,
        ) ?? $mapped;

        return PathNormalizer::toUnix($mapped);
    }

    /**
     * The task keys whose label contains the search, and those of the retired tasks whose name
     * the history shows does, so an old run is found by the name it is listed under.
     *
     * @return list<string>
     */
    private function taskKeysMatchingLabel(string $search): array
    {
        if ($search === '') {
            return [];
        }

        $ids = [];
        foreach ($this->taskRegistry->all() as $definition) {
            if (stripos($definition->getLabel(), $search) !== false) {
                $ids[] = $definition->getKey();
            }
        }
        foreach (array_keys(TaskRegistry::RETIRED_KEYS) as $key) {
            if (!in_array($key, $ids, true) && stripos($this->taskRegistry->nameOf($key), $search) !== false) {
                $ids[] = $key;
            }
        }

        return $ids;
    }
}

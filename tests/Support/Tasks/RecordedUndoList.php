<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;

/**
 * The lists a run writes for its Undo, kept in memory for a test, with the recorder a run writes them
 * through. An item taken back is gone from its list, as the database deletes its row.
 */
trait RecordedUndoList
{
    /** @var array<string, array<string, array<int, array<array-key, mixed>>>> Each list's items by their position, by group and list. */
    private array $undoLists = [];

    /** The recorder of the run of job `$jobId`, which writes into {@see $undoLists}. */
    private function undoListRecorder(int $jobId = 7): TaskResultRecorder
    {
        $results = self::createStub(TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(function (int $job, string $group, string $list, array $item): Result {
            $this->undoLists[$group][$list][] = $item;

            return Result::success();
        });
        $results->method('groupListItemsStartingWith')->willReturnCallback(function (string $group, string $list, string $field, string $prefix) use ($jobId): Result {
            $rows = [];
            foreach ($this->undoLists[$group][$list] ?? [] as $position => $item) {
                if (is_string($item[$field] ?? null) && str_starts_with($item[$field], $prefix)) {
                    $rows[] = ['job_id' => $jobId, 'index' => $position, 'item' => $item, 'since' => null];
                }
            }

            return Result::successWithArray($rows);
        });
        $results->method('rewriteGroupListItem')->willReturnCallback(function (int $job, string $group, string $list, int $position, ?array $item): Result {
            if ($item === null) {
                unset($this->undoLists[$group][$list][$position]);
            } else {
                $this->undoLists[$group][$list][$position] = $item;
            }

            return Result::success();
        });

        return new TaskResultRecorder($results, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), $jobId);
    }

    /**
     * The items of one list of the group, oldest first.
     *
     * @return list<array<array-key, mixed>>
     */
    private function undoListItems(string $group, string $list): array
    {
        return array_values($this->undoLists[$group][$list] ?? []);
    }
}

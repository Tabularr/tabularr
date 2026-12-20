<?php

declare(strict_types=1);

namespace App\Tasks\Results;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Jobs\TaskJobLifecycleRepository;

/**
 * Per-run sink for calculated task results, bound to one job id and carried on the
 * {@see \App\Tasks\Batch\Models\BatchContext}, like the progress listener and the
 * file-mutation claim. A task reaches it through
 * {@see \App\Tasks\Batch\Processors\AbstractBatchProcessor::recordGroupResult()} and
 * {@see \App\Tasks\Batch\Processors\AbstractBatchProcessor::recordFileResult()}, so no task
 * needs the repository or the job id in its own constructor.
 *
 * Every method is best-effort: a persistence failure is logged at warning level and
 * swallowed, so result recording cannot interrupt the run.
 *
 * Built per run by {@see \App\Tasks\Batch\Processors\BatchItemProcessorFactory}, bound to
 * that run's job id.
 */
final class TaskResultRecorder
{
    /** Guards declareColumns() so the per-job column snapshot is written once per run. */
    private bool $columnsDeclared = false;

    /** Whether the run's row was synced to the disk, which its first synced item does. */
    private bool $isRunSynced = false;

    public function __construct(
        private readonly TaskResultRepository        $taskResultRepository,
        private readonly TaskJobLifecycleRepository  $taskJobLifecycleRepository,
        private readonly LoggerInterface              $logger,
        private readonly int                  $jobId,
    ) {}

    /** The run whose results these are. */
    public function jobId(): int
    {
        return $this->jobId;
    }

    /**
     * Snapshot this job's result-column contract exactly once per run. A later call, and an
     * empty column set, are no-ops, so a per-item declaration is cheap. The generic Find
     * task makes one while discovering its dynamic print columns.
     *
     * @param array<int, array{key: string, label: string, type: string, scope: string}> $columns
     */
    public function declareColumns(array $columns): void
    {
        if ($this->columnsDeclared || $columns === []) {
            return;
        }
        $this->columnsDeclared = true;

        $result = $this->taskJobLifecycleRepository->updateResultColumns($this->jobId, $columns);
        if ($result->isFailure()) {
            $this->logger->warning('declareColumns failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * Store a group-level aggregate result for the current job. It returns the group row id,
     * for linking files to it, or 0 on failure.
     *
     * @param array<string, mixed> $values
     */
    public function recordGroup(string $groupKey, ?string $label, array $values): int
    {
        $result = $this->taskResultRepository->upsertGroup($this->jobId, $groupKey, $label, $values);
        if ($result->isFailure()) {
            $this->logger->warning('recordGroup failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
            return 0;
        }

        return $result->getValue();
    }

    /**
     * Append one item to a list kept in a group of the current job, such as the rename
     * task's move list.
     *
     * @param array<string, mixed> $item
     * @param bool $isSynced Whether the item must be on the disk before the caller goes on, as a move has to be
     *                       before it is made, because a computer that loses its power keeps the move and can
     *                       lose the last commits.
     */
    public function appendToGroupList(string $groupKey, string $listKey, array $item, bool $isSynced = false): bool
    {
        if ($isSynced && !$this->isRunSynced) {
            $this->taskResultRepository->syncRun($this->jobId);
            $this->isRunSynced = true;
        }
        $result = $this->taskResultRepository->appendToGroupList($this->jobId, $groupKey, $listKey, $item, $isSynced);
        if ($result->isFailure()) {
            $this->logger->warning('appendToGroupList failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
        }

        return $result->isSuccess();
    }

    /**
     * The items of every job's list, this job's too, whose field `$field` starts with `$prefix`,
     * oldest first, or none when they cannot be read, which is logged. `since` is when the item's job
     * wrote the first item of its list, see {@see TaskResultRepository::groupListItemsStartingWith()}.
     *
     * @return list<array{job_id: int, index: int, item: array<string, mixed>, since: ?int}>
     */
    public function groupListItemsStartingWith(string $groupKey, string $listKey, string $field, string $prefix): array
    {
        $result = $this->taskResultRepository->groupListItemsStartingWith($groupKey, $listKey, $field, $prefix);
        if ($result->isFailure()) {
            $this->logger->warning('groupListItemsStartingWith failed: ' . $result->getMessage(), LogCategory::forClass(self::class));

            return [];
        }

        return $result->getValue();
    }

    /**
     * Takes the last item of this job's list that equals `$item` away again, found by its field `$field`.
     *
     * @param array<string, string> $item
     */
    public function removeFromGroupList(string $groupKey, string $listKey, array $item, string $field): void
    {
        $rows = array_filter(
            $this->groupListItemsStartingWith($groupKey, $listKey, $field, $item[$field] ?? ''),
            fn(array $row): bool => $row['job_id'] === $this->jobId && $row['item'] === $item,
        );
        $last = array_last($rows);
        $result = $last === null ? null : $this->taskResultRepository->rewriteGroupListItem($this->jobId, $groupKey, $listKey, $last['index'], null);
        if ($result?->isFailure() === true) {
            $this->logger->warning('removeFromGroupList failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /** Takes the last item of a group's list away again. */
    public function dropLastOfGroupList(string $groupKey, string $listKey): void
    {
        $result = $this->taskResultRepository->dropLastOfGroupList($this->jobId, $groupKey, $listKey);
        if ($result->isFailure()) {
            $this->logger->warning('dropLastOfGroupList failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * Clear the per-file data and group rows any prior run of this job recorded, so a re-run
     * replaces stale results rather than layering onto them. Called once at run start. The
     * job_files rows are kept, because they are the discovery seed, and only the result
     * columns are reset.
     */
    public function clear(): void
    {
        $result = $this->taskResultRepository->deleteForJob($this->jobId);
        if ($result->isFailure()) {
            $this->logger->warning('clear failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * Link a media file to its result group with optional per-file values.
     *
     * @param array<string, mixed> $fileValues
     */
    public function recordFile(int $mediaFileId, ?int $groupId, array $fileValues = []): void
    {
        if ($mediaFileId < 1) {
            return;
        }

        $result = $this->taskResultRepository->linkFile($this->jobId, $mediaFileId, $groupId, $fileValues);
        if ($result->isFailure()) {
            $this->logger->warning('recordFile failed: ' . $result->getMessage(), LogCategory::forClass(self::class));
        }
    }
}

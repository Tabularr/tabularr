<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Tasks\Staging\StagedOutput;

/**
 * What the Staged Files page shows: a task, a run and a search narrow the rows, a column
 * and a direction order them, and a page of a page size is the slice rendered.
 *
 * The totals, the task pills and the run menu always cover every waiting row, so a filter
 * never hides the other choices.
 */
final readonly class StagedFilesQuery
{
    /** The task filter that names no task: the rows their task was unsure of. */
    public const string NEEDS_LOOK = '@needs-look';

    public string $search;

    public int $page;

    public int $pageSize;

    public StagedFilesSort $sort;

    public bool $descending;

    /**
     * @param string $sort A {@see StagedFilesSort} value. Anything else is the date.
     * @param string $direction `asc` or `desc`. Anything else is the column's first direction.
     */
    public function __construct(
        public string $task = '',
        public int    $job = 0,
        string        $search = '',
        int           $page = 1,
        int           $pageSize = SettingsRegistry::STAGED_FILES_PAGE_SIZE_DEFAULT,
        string        $sort = '',
        string        $direction = '',
    ) {
        $this->search = mb_strtolower(trim($search));
        $this->page = max(1, $page);
        $this->pageSize = in_array($pageSize, SettingsRegistry::STAGED_FILES_PAGE_SIZES, true)
            ? $pageSize
            : SettingsRegistry::STAGED_FILES_PAGE_SIZE_DEFAULT;
        $this->sort = StagedFilesSort::tryFrom($sort) ?? StagedFilesSort::Date;
        $this->descending = match ($direction) {
            'asc'   => false,
            'desc'  => true,
            default => $this->sort->descendsFirst(),
        };
    }

    /** @param string $searchText The row's file names, lowercased. */
    public function matches(string $taskKey, int $jobId, bool $needsLook, string $searchText): bool
    {
        $task = $this->task === ''
            || ($this->task === self::NEEDS_LOOK ? $needsLook : $this->task === $taskKey);

        return $task
            && ($this->job === 0 || $this->job === $jobId)
            && ($this->search === '' || str_contains($searchText, $this->search));
    }

    /** Orders two rows as the table shows them. */
    public function compare(StagedOutput $a, StagedOutput $b): int
    {
        $order = $this->sort->compare($a, $b);

        return $this->descending ? -$order : $order;
    }

    /** Whether the rows are in the table's default order, the date newest first. */
    public function isDefaultOrder(): bool
    {
        return $this->sort === StagedFilesSort::Date && $this->descending;
    }

    /** The direction a click on the column asks for: the other way on the sorted column. */
    public function nextDirection(StagedFilesSort $column): string
    {
        $descending = $column === $this->sort ? !$this->descending : $column->descendsFirst();

        return $descending ? 'desc' : 'asc';
    }
}

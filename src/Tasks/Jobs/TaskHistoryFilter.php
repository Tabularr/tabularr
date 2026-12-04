<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * The filter fields of the Task Dashboard history: status, source, search, range and kind.
 *
 * The history list, its counts and every action on "the runs matching the filter" read the
 * same instance, so a bulk action never resolves a different set than the list shows. The
 * Web layer builds one from a request with {@see \App\Web\Services\TaskHistoryFilterResolver}.
 */
final readonly class TaskHistoryFilter
{
    /**
     * @param string|null $status A job status, or the pseudo statuses `active` and `errors`; null for any.
     * @param string|null $historySince Inclusive UTC cutoff for finished runs; active runs are never hidden by it.
     * @param list<string> $matchingTaskKeys Task keys whose labels match the search.
     * @param bool $showReviewed Whether the error filters list reviewed runs too.
     */
    public function __construct(
        public ?string $status = null,
        public ?string $triggerSource = null,
        public ?string $search = null,
        public ?string $historySince = null,
        public TaskDashboardKind $kind = TaskDashboardKind::All,
        public array $matchingTaskKeys = [],
        public bool $showReviewed = false,
    ) {}

    /** The status trimmed and lowercased, or '' for any. */
    public function normalizedStatus(): string
    {
        return $this->status !== null ? strtolower(trim($this->status)) : '';
    }

    /** Whether the status is one of the error filters: Errors, With errors or Failed. */
    public function isErrorFilter(): bool
    {
        return in_array($this->normalizedStatus(), [...TaskJobRepository::ERROR_STATUSES, TaskJobRepository::ERROR_PSEUDO_STATUS], true);
    }

    /** Whether this filter leaves reviewed runs out of the list. */
    public function hidesReviewed(): bool
    {
        return !$this->showReviewed && $this->isErrorFilter();
    }

    /** The same filter with another status. */
    public function withStatus(?string $status): self
    {
        return new self($status, $this->triggerSource, $this->search, $this->historySince, $this->kind, $this->matchingTaskKeys, $this->showReviewed);
    }
}

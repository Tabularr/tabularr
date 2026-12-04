<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Core\Database\BuiltQuery;
use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ProcessOutcome;

interface ProcessorInterface
{
    public function getDefaultBatchMode(): string;

    public function getDefaultSearchMode(): string;

    /**
     * The query that selects this task's files in
     * {@see \App\Tasks\Batch\Models\SearchMode::QUERY}, or null to use the default live-file
     * query.
     *
     * A {@see BuiltQuery} rather than a string so a task can filter on a run option: the
     * value travels bound to its placeholder instead of being escaped into the SQL by
     * hand. Identifiers still cannot be bound, so column and table names stay inline.
     */
    public function getSearchQuery(): ?BuiltQuery;

    public function processBatch(BatchContext $batch): void;

    /** @return Result<ProcessOutcome> */
    public function processItem(TaskRunFile $taskRunFile): Result;

    public function processItemCleanup(TaskRunFile $taskRunFile): void;
}

<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Progress;

/**
 * One inconsequential resolution, which {@see DeferredResolutionBuffer} writes to
 * `runtime.job_files` as its file ends and whose live status message it sends with others.
 *
 * Scalars only, by contract. The buffer must never pin a
 * {@see \App\MediaProcessing\Pipeline\Models\TaskRunFile} or any other per-batch object, because
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor} frees the TaskRunFile array and calls
 * `gc_collect_cycles()` per batch in FrankenPHP worker mode. The scalars are captured at
 * defer time: the original media_file_id, the resolution status, whether a run-history row
 * should be written, the captured per-file log text, and the file's report as JSON.
 *
 * There is no `outputId` or `trashFilesJson` field, because a deferred entry is a no-op: its
 * output identity never changed and its trash is empty. The classifier in
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor::isDeferrable()} guarantees that
 * before an entry is constructed.
 */
final readonly class DeferredResolution
{
    public function __construct(
        /** The original media_file_id, captured before any processItem mutation. Always >= 1. */
        public int $mediaFileId,
        /** The resolution value written to job_files.status ('evaluated' | 'skipped'). */
        public string $status,
        /**
         * True only for an Evaluated outcome on a wet run whose outcome->writeRunHistory is
         * set. The entry then writes a run-history row and a task_processed_files row when
         * it is added, and its captured {@see self::$fileLog} is stored and referenced by a
         * marker. When false the entry is a status-only UPDATE, $fileLog is empty, and the
         * item's __file_log is left in place for inline folding.
         */
        public bool $writeHistory,
        /** Captured __file_log text moved off the TaskRunFile, empty when $writeHistory is false. */
        public string $fileLog,
        public ?bool $matched = null,
        /** The file's FileReport as JSON, such as a skip's reason, or null for none. */
        public ?string $reportJson = null,
        public string $lane = 'unchanged',
        public string $reason = '',
        public ?string $effect = null,
    ) {}
}

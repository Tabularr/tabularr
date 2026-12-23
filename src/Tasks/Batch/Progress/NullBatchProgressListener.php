<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Progress;

use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Models\ListedFilesTable;
use App\Tasks\Execution\Models\TaskRunSummary;

/**
 * No-op {@see BatchProgressListener}.
 *
 * The default when a batch runs without live-update wiring, as an interactive CLI run
 * without a task job does. It has no dependencies and no state, so it is safe to `new`
 * anywhere.
 */
final class NullBatchProgressListener implements BatchProgressListener
{
    public function onFilesDiscovered(array $files, int $total, int $scopeFileCount): void
    {
        // Intentionally empty: no live updates when nothing is listening.
    }

    public function onListingStarted(): void
    {
        // Intentionally empty.
    }

    public function onFilesListedInTable(ListedFilesTable $table, int $afterSeq, int $lastSeq): void
    {
        // Intentionally empty: a run with no listener lists no files.
    }

    public function onListComplete(int $total, int $scopeFileCount, int $listed): void
    {
        // Intentionally empty.
    }

    public function useListedIds(array $ids): void
    {
        // Intentionally empty.
    }

    public function listedFileId(string $path): int
    {
        return 0;
    }

    public function listNotWritten(): string
    {
        return '';
    }

    public function onRunPreparing(string $line): void
    {
        // Intentionally empty.
    }

    public function onFileProgress(string $filePath, int $current, int $total): void
    {
        // Intentionally empty.
    }

    public function onResultCounts(TaskRunSummary $counts): void
    {
        // Intentionally empty.
    }

    public function onItemStarted(int $mediaFileId, string $path): void
    {
        // Intentionally empty.
    }

    public function onFileReadStarted(): void
    {
        // Intentionally empty.
    }

    public function onFileTransferProgress(string $filePath, int $bytesDone, int $bytesTotal, string $label): void
    {
        // Intentionally empty.
    }

    public function onBytesReceived(string $filePath, int $fileBytes, int $fileSize, int $runBytes, int $runSize): void
    {
        // Intentionally empty.
    }

    public function onFileStatusChanged(string $status, int $mediaFileId, string $lane = 'unchanged', string $reason = ''): void
    {
        // Intentionally empty.
    }

    public function onFileStatusBatch(string $status, array $mediaFileIds, string $lane = 'unchanged', array $reasons = []): void
    {
        // Intentionally empty.
    }
}

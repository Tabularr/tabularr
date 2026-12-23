<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Tasks\Batch\Models\ListedFilesTable;
use App\Tasks\Execution\Models\TaskRunSummary;

/**
 * Receives live progress signals from {@see \App\Tasks\Batch\Processors\BatchProcessor}
 * (and {@see \App\Tasks\Batch\Processors\AbstractBatchProcessor}) during a batch run.
 *
 * The processor holds one injected listener, so each launch path supplies its own
 * implementation and no state crosses runs.
 *
 * Every method is best-effort. An implementation must never throw: a failed live update
 * degrades to no update rather than interrupting the batch.
 */
interface BatchProgressListener
{
    /**
     * Fired once when the full file list for a run is known, before any batch
     * is processed. Implementations seed the task's file table and publish a
     * discovery accelerator event.
     *
     * @param string[] $files The discovered file paths.
     * @param int $total The eligible candidate count (may exceed count($files)).
     * @param int $scopeFileCount Distinct regular files seen before discovery filters.
     */
    public function onFilesDiscovered(array $files, int $total, int $scopeFileCount): void;

    /**
     * Fired once before a run that lists its files a few thousand at a time writes the first of
     * them, so the run's row says it is still finding files. While it says so, the Task Monitor
     * shows none of the list, and a run that ends then keeps none of it.
     */
    public function onListingStarted(): void;

    /**
     * Lists the files such a run's working table holds after place `$afterSeq` up to place
     * `$lastSeq`, in the run's order, each with the season or title row the table names, and
     * keeps each file's library ID in the table. It announces nothing to a reader, which shows the
     * list only once {@see onListComplete()} came.
     */
    public function onFilesListedInTable(ListedFilesTable $table, int $afterSeq, int $lastSeq): void;

    /**
     * Fired once such a run listed its last file, with the counts {@see onFilesDiscovered()} takes
     * and how many files were listed. The run's row then says the files were found, and the run
     * announces its count as a run that lists all its files at once does.
     */
    public function onListComplete(int $total, int $scopeFileCount, int $listed): void;

    /**
     * The library IDs of the files of the titles such a run works on now, which
     * {@see listedFileId()} answers from in place of a map of the whole run.
     *
     * @param array<string, int> $ids
     */
    public function useListedIds(array $ids): void;

    /**
     * The library ID the run listed the file at `$path` by, or 0 when it listed the file by its
     * path alone or lists no files. It is read from what {@see onFilesDiscovered()} resolved, so it
     * still answers for a file that left the path since, and it reads no database.
     */
    public function listedFileId(string $path): int;

    /**
     * Why the run's list of files could not be written, in words a person reads, or '' when it
     * was written or the run lists no files. A run whose list was not written stops before its
     * first file, because it would change files with no record of what it changed.
     */
    public function listNotWritten(): string;

    /**
     * Fired while a processor looks at the run's files before the first of them is worked on, with
     * one line that says what it does now and how far it is. No file is in flight yet.
     */
    public function onRunPreparing(string $line): void;

    /**
     * Fired as each file begins processing so progress can be mirrored into
     * the `jobs` table and Mercure.
     *
     * @param string $filePath The file currently being processed ('' when unknown).
     * @param int $current 1-based index of the current file.
     * @param int $total Total number of files in the run.
     */
    public function onFileProgress(string $filePath, int $current, int $total): void;

    /**
     * Fired after a file's outcome is counted, before the progress tick it causes. The
     * tally is the one the run's final summary is built from, so a listener that saves it
     * keeps a running job's counts current without reading its file rows.
     */
    public function onResultCounts(TaskRunSummary $counts): void;

    /**
     * Fired when one file's processing starts, after the checks that skip it, so the task
     * monitor can show that file as in flight.
     *
     * @param int $mediaFileId The media_files.id of the file.
     * @param string $path The file's path.
     */
    public function onItemStarted(int $mediaFileId, string $path): void;

    /**
     * Fired as the read of the file in work starts, by a task whose read of one file can take
     * hours, such as a checksum task. The file is written to the run's row then, whatever the
     * progress cadence says, because a Cancel can end the worker at any moment of the read, and the
     * file reads as the one the run was working on only when the row names it.
     */
    public function onFileReadStarted(): void;

    /**
     * Fired while one file's bytes are being copied, for the transfers long enough that a
     * task otherwise looks hung.
     *
     * The signal is already throttled when it arrives. {@see \App\Core\Files\FileTransfer}
     * says nothing for the first
     * {@see \App\Config\SettingsRegistry::TRANSFER_PROGRESS_AFTER_SECONDS} of a transfer,
     * then at most once every
     * {@see \App\Config\SettingsRegistry::TRANSFER_PROGRESS_MIN_INTERVAL_SECONDS}. A
     * same-drive rename and a two-second copy produce nothing; a ten-minute copy over SMB
     * produces one signal every two seconds. The throttle lives at the source so every
     * implementation gets the same rule.
     *
     * @param string $filePath   The file being copied.
     * @param int    $bytesDone  Bytes written so far.
     * @param int    $bytesTotal The source's size.
     * @param string $label      What the transfer is for: `move-task`, `trash`, `install`, …
     */
    public function onFileTransferProgress(string $filePath, int $bytesDone, int $bytesTotal, string $label): void;

    /**
     * Fired while a run receives its files rather than processing them, as an upload does.
     *
     * The run's bar follows the bytes, because such a run spends its time in bytes rather
     * than in files. A single 40 GB file would otherwise read as file 1 of 1 for an hour.
     * The line names the file arriving and its own percent.
     *
     * @param string $filePath  The file arriving, under its real name.
     * @param int    $fileBytes Bytes of it that have arrived.
     * @param int    $fileSize  Its size.
     * @param int    $runBytes  Bytes of the whole run that have arrived.
     * @param int    $runSize   The whole run's size.
     */
    public function onBytesReceived(string $filePath, int $fileBytes, int $fileSize, int $runBytes, int $runSize): void;

    /**
     * Fired when a single file reaches a terminal status so the task monitor
     * can swap that row without redrawing the whole table.
     *
     * @param string $status Terminal status (success/completed/skipped/errored).
     * @param int $mediaFileId The media_files.id the row is keyed on.
     * @param string $reason What the run did to the file, or why it left it, as its report says.
     */
    public function onFileStatusChanged(string $status, int $mediaFileId, string $lane = 'unchanged', string $reason = ''): void;

    /**
     * Fired once per status group when a deferred-resolution flush lands a batch of
     * inconsequential statuses (skipped or evaluated no-ops). It is the batched sibling of
     * {@see onFileStatusChanged()}, so about 100 buffered files cost one publish per topic
     * instead of one per file. Consequential outcomes keep the per-file signal.
     *
     * @param string $status The shared terminal status of every id in the batch.
     * @param list<int> $mediaFileIds The media_files.id rows that resolved to it.
     * @param array<int, string> $reasons Why the run left each file, by its id, for one that has a reason.
     */
    public function onFileStatusBatch(string $status, array $mediaFileIds, string $lane = 'unchanged', array $reasons = []): void;
}

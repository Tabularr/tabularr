<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

/**
 * Keeps, with the run that renamed a file, what the file's record was before the rename and what it was
 * once the run gave it back, so Undo Rename of that run gives the file its earlier record with its earlier
 * file name. The run's task history holds it, so it lasts as long as the run can be undone.
 */
interface RenamedFileRecordJournal
{
    /** Keeps the record of the file the run `$jobId` renamed to `$path`. */
    public function keep(int $jobId, string $path, RecordBeforeRename $record): void;

    /** What the run `$jobId` kept of the file it renamed to `$path`, or null when it kept nothing. */
    public function of(int $jobId, string $path): ?RecordBeforeRename;
}

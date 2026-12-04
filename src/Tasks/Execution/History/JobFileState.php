<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Tasks\Batch\Results\JobFileEffect;

/**
 * Where one file of a run stands, as `runtime.job_listed_files.state` stores it.
 *
 * The codes are stored, so a case never changes its number. Each resolved state is one task
 * monitor tab, and queued and processing show only under All. docs/TASK_FILE_REPORTS.md "The
 * run's file list" holds the table.
 */
enum JobFileState: int
{
    case Queued = 0;
    case Processing = 1;
    case Changed = 2;
    case Unchanged = 3;
    case Skipped = 4;
    case Failed = 5;
    case Staged = 6;

    /**
     * The state a written result puts a file in.
     *
     * `$status` is the resolution a writer records, an {@see \App\Tasks\Batch\Results\ItemResolution}
     * value or a word it predates. A failure and a skip outrank every effect, so a deferral stays a
     * skip. An evaluated file is staged, changed when the run changed it, would change it,
     * matched it or produced a file, and unchanged otherwise. R31TaskFileList states the same
     * rule in SQL.
     */
    public static function fromResult(string $status, ?JobFileEffect $effect, ?bool $matched, ?int $newMediaFileId = null): self
    {
        $word = strtolower(trim($status));

        return match ($word) {
            'failed', 'errored'                 => self::Failed,
            'skipped'                           => self::Skipped,
            'queued'                            => self::Queued,
            'processing', 'running', 'starting' => self::Processing,
            default                             => match (true) {
                $effect === JobFileEffect::Staged => self::Staged,
                $effect === JobFileEffect::Changed, $effect === JobFileEffect::WouldChange, $matched === true => self::Changed,
                $effect === null && (($newMediaFileId ?? 0) > 0 || in_array($word, ['changed', 'found', 'matched'], true)) => self::Changed,
                default => self::Unchanged,
            },
        };
    }

    /** Whether the run has finished with the file. */
    public function isResolved(): bool
    {
        return $this !== self::Queued && $this !== self::Processing;
    }

    /** Whether the run left the file as it was, which is what the earlier retention period clears. */
    public function isNoOp(): bool
    {
        return $this === self::Unchanged || $this === self::Skipped;
    }

    /** The `job_files.status` word a detail row of a file in this state carries. */
    public function statusWord(): string
    {
        return match ($this) {
            self::Queued     => 'queued',
            self::Processing => 'processing',
            self::Skipped    => 'skipped',
            self::Failed     => 'failed',
            self::Changed, self::Unchanged, self::Staged => 'evaluated',
        };
    }

    /** The monitor tab a file in this state belongs to, or null for one still in the run. */
    public function tab(): ?TaskMonitorTab
    {
        return match ($this) {
            self::Queued, self::Processing => null,
            self::Changed   => TaskMonitorTab::Changed,
            self::Unchanged => TaskMonitorTab::Unchanged,
            self::Skipped   => TaskMonitorTab::Skipped,
            self::Failed    => TaskMonitorTab::Failed,
            self::Staged    => TaskMonitorTab::Staged,
        };
    }
}

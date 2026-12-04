<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\JobFileEffect;

/**
 * One file's result as a writer records it, before {@see JobListedFileRepository} decides what
 * of it the narrow list holds and what needs a `job_files` row.
 *
 * A file is named by its media_files id, or by its path when it has none yet, which is a
 * `$mediaFileId` of 0. `$keepDetail` asks for a `job_files` row for a reason the result does
 * not carry, such as a per-file log that is written next.
 */
final readonly class JobFileResult
{
    public function __construct(
        public int            $mediaFileId,
        public string         $status,
        public ?JobFileEffect $effect = null,
        public ?bool          $matched = null,
        public ?string        $reportJson = null,
        public string         $path = '',
        public ?int           $newMediaFileId = null,
        public bool           $keepDetail = false,
    ) {}

    /** The same result, naming its file by this media_files id instead of its path. */
    public function forMediaFile(int $mediaFileId): self
    {
        return clone($this, ['mediaFileId' => $mediaFileId, 'path' => '']);
    }

    public function state(): JobFileState
    {
        return JobFileState::fromResult($this->status, $this->effect, $this->matched, $this->newMediaFileId);
    }

    /**
     * The sentence the list stores as the file's reason, or null when the result needs its
     * whole report kept. Only a skipped or unchanged file's report of one sentence, with no
     * details, no code, and no subject, is a reason, because a reason holds the sentence alone. A report the caller stored badly is kept whole, so its
     * reader still logs the problem.
     */
    public function reason(): ?string
    {
        if (!$this->state()->isNoOp()) {
            return null;
        }
        $report = FileReport::fromJson($this->reportJson, $problem);
        if ($report === null || $problem !== null || $report->details !== [] || $report->code !== '' || $report->subject !== '' || trim($report->summary) === '') {
            return null;
        }

        return $report->summary;
    }

    /** Whether the file needs a `job_files` row, which docs/TASK_FILE_REPORTS.md "The run's file list" decides. */
    public function needsDetail(): bool
    {
        $state = $this->state();

        return $state === JobFileState::Changed || $state === JobFileState::Failed || $state === JobFileState::Staged
            || $this->effect !== null
            || $this->mediaFileId < 1
            || $this->keepDetail
            || ($this->newMediaFileId !== null && $this->newMediaFileId > 0)
            || ($this->reportJson !== null && trim($this->reportJson) !== '' && $this->reason() === null);
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Services\FolderEvents;

/** One thing that happened to one file. A rename or a move holds both rows. */
final readonly class FolderEvent
{
    public function __construct(
        public FolderEventKind $kind,
        public int $at,
        public ?FolderFile $old,
        public ?FolderFile $new,
        public ?int $jobId = null,
        public string $taskKey = '',
        public string $detail = '',
        public string $reason = '',
    ) {}

    /** The row the event leaves the file as. */
    public function fileId(): int
    {
        return ($this->new ?? $this->old)->id ?? 0;
    }

    /** The row that names the file now, or the last one it had. */
    public function file(): ?FolderFile
    {
        return $this->new ?? $this->old;
    }
}

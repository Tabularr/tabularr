<?php

declare(strict_types=1);

namespace App\Connections\Servarr\FileRecords;

use App\MediaManager\FileRecords\FileRecordDetails;
use App\MediaManager\FileRecords\ManagedFileRecord;

/** The record one renamed file is to have, beside the one the media manager has at its path now. */
final readonly class FileRecordPlan
{
    /**
     * @param ManagedFileRecord|null $record What the media manager has at the path, or null when it has nothing there.
     * @param list<int> $on The IDs of the episodes, the movie, or the tracks the file is to be on, or [] to leave them as they are.
     * @param bool $isMain Whether the media manager is to show this file, where a movie has more files than one.
     */
    public function __construct(
        public string $path,
        public ?ManagedFileRecord $record,
        public FileRecordDetails $details,
        public array $on = [],
        public bool $isMain = false,
    ) {}

    /** Whether the file is to be on something else than its record says, or the one shown, which only a Manual Import changes. */
    public function needsImport(): bool
    {
        return $this->on !== [] && ($this->record === null || $this->record->on !== $this->on || ($this->isMain && !$this->record->isMain));
    }
}

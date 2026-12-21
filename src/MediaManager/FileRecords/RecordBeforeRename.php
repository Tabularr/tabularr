<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

/**
 * What a media manager recorded of a file before a run renamed it, and what the file's record was once the
 * run gave it its record back. Undo Rename gives the file the first again, unless the record is no longer
 * the second, because a person or the media manager changed it since.
 */
final readonly class RecordBeforeRename
{
    public function __construct(
        public FileRecordDetails $before,
        public FileRecordDetails $after,
    ) {}

    /** @param mixed $data What {@see stored()} gave, or anything else, which holds no record. */
    public static function fromStored(mixed $data): ?self
    {
        return is_array($data) && is_array($data['before'] ?? null) && is_array($data['after'] ?? null)
            ? new self(FileRecordDetails::from($data['before']), FileRecordDetails::from($data['after']))
            : null;
    }

    /** @return array{before: array<string, mixed>, after: array<string, mixed>} */
    public function stored(): array
    {
        return ['before' => $this->before->stored(), 'after' => $this->after->stored()];
    }
}

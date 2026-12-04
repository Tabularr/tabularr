<?php

declare(strict_types=1);

namespace App\MediaInfo;

/**
 * The stored MediaInfo fields a task acts on a file by, which a fast read can get wrong.
 *
 * `firstTracksOnly` says the task reads only the file's first audio track and first video
 * track, as a filename token does, so a later track that a fast read can hide a value of does
 * not make the file wait.
 */
final readonly class DetailedMediaInfoNeed
{
    /** @param list<DetailedMediaInfoField> $fields */
    private function __construct(
        public array $fields,
        public bool $firstTracksOnly,
    ) {}

    /** A step that uses no field a fast read can get wrong. */
    public static function none(): self
    {
        return new self([], false);
    }

    /** A step that uses these fields of every track of their kind. */
    public static function ofEveryTrack(DetailedMediaInfoField ...$fields): self
    {
        return new self(array_values(array_unique($fields, SORT_REGULAR)), false);
    }

    /** A step that uses these fields of the first audio track and the first video track only. */
    public static function ofFirstTracks(DetailedMediaInfoField ...$fields): self
    {
        return new self(array_values(array_unique($fields, SORT_REGULAR)), true);
    }

    public function isEmpty(): bool
    {
        return $this->fields === [];
    }
}

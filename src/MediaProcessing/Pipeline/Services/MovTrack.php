<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

/** One track of a MOV, as {@see MovIndexBytes} reads it from the file's index. */
final readonly class MovTrack
{
    /**
     * @param int $number the number the index gives the track, which other tracks name it by
     * @param string $entry the kind of its first sample description, such as `hvc1`, or empty when it holds none
     * @param ?string $record the Dolby Vision box of that description, with its header, or null
     * @param string $handler the box that says what kind of track it is
     * @param string $media the box with the header of its kind, or empty when it holds none
     * @param string $descriptions the box with its sample descriptions
     * @param array<string, list<int>> $references the numbers of the tracks it names, by the kind of the reference
     */
    public function __construct(
        public int $number,
        public string $entry,
        public ?string $record,
        public string $handler,
        public string $media,
        public string $descriptions,
        public array $references,
    ) {}
}

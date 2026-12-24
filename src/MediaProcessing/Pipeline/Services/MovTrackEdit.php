<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

/** What {@see MovIndexBytes} puts into one track of a MOV that FFmpeg left out. */
final readonly class MovTrackEdit
{
    /**
     * @param ?string $record the Dolby Vision box its sample descriptions get, with its header
     * @param ?string $entry the kind its sample descriptions get, or null to keep the one they have
     * @param ?MovTrack $description the track of the source whose handler and sample descriptions it takes
     * @param array<string, list<int>> $references the numbers of the tracks it names, by the kind of the reference
     * @param ?string $descriptions the box of sample descriptions it gets in the place of its own, with nothing else changed
     */
    public function __construct(
        public ?string $record = null,
        public ?string $entry = null,
        public ?MovTrack $description = null,
        public array $references = [],
        public ?string $descriptions = null,
    ) {}
}

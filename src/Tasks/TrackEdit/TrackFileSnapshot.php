<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\TrackEdit\Compiler\TrackCompilationWarning;

/**
 * Immutable source snapshot for one file and its streams.
 */
final readonly class TrackFileSnapshot
{
    /**
     * @param list<TrackSnapshot> $tracks
     * @param list<TrackCompilationWarning> $warnings
     */
    public function __construct(
        public int $mediaFileId,
        public string $path,
        public string $container,
        public string $originalLanguage,
        public array $tracks,
        public array $warnings = [],
    ) {}

    public function streamCount(StreamKind $kind): int
    {
        return count(array_filter(
            $this->tracks,
            static fn(TrackSnapshot $track): bool => $track->streamKind === $kind,
        ));
    }

    /**
     * Every track as a plan lists the ones it was made from.
     *
     * @return list<TrackSourceRef>
     */
    public function sourceRefs(): array
    {
        return array_map(static fn(TrackSnapshot $track): TrackSourceRef => new TrackSourceRef(
            $track->streamOrder,
            $track->uid ?? '',
            $track->streamKind,
            $track->rawLanguage,
            $track->title,
            $track->format,
            $track->channels,
        ), $this->tracks);
    }
}

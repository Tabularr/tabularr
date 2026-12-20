<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTracks;

/** The tracks of copies a test says wait in Staged Files, none unless it names some. */
final readonly class WaitingTracks implements WaitingVideoTracks
{
    /** @param list<WaitingVideoTrack> $tracks */
    public function __construct(private array $tracks = []) {}

    #[\Override]
    public function forVideos(array $videoIds): array
    {
        $found = [];
        foreach ($this->tracks as $track) {
            if (in_array($track->videoId, $videoIds, true)) {
                $found[$track->videoId][] = $track;
            }
        }

        return $found;
    }

    #[\Override]
    public function at(string $path): array
    {
        return array_values(array_filter($this->tracks, static fn(WaitingVideoTrack $track): bool => PathNormalizer::equalsOnDisk($track->copyPath, $path)));
    }
}

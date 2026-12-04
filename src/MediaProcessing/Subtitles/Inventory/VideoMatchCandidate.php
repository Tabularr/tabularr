<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * A video a subtitle file could belong to.
 *
 * `videoId` is null for a video the folder listing holds that is outside the scope, which a
 * subtitle may still belong to. `season` and `episodes` come from the library's identity
 * when it has them, and from the video's own name otherwise.
 */
final readonly class VideoMatchCandidate
{
    /** @param list<int> $episodes */
    public function __construct(
        public ?int $videoId,
        public string $stem,
        public ?int $season,
        public array $episodes,
    ) {}
}

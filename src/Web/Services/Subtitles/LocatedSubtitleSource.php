<?php

declare(strict_types=1);

namespace App\Web\Services\Subtitles;

use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;

/** A subtitle source found in its video's inventory, with the video it belongs to. */
final readonly class LocatedSubtitleSource
{
    public function __construct(
        public VideoSubtitles $video,
        public SubtitleSource $source,
    ) {}
}

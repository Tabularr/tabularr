<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\MediaProcessing\Subtitles\Ocr\CueImageMap;

/** The answer {@see ImageTracks::lookup()} gives for one image-based track of a video. */
final readonly class ImageTrackLookup
{
    /** @param string $path The copy of the track, when it is ready. */
    public function __construct(
        public EmbeddedTextState $state,
        public ?CueImageMap $map = null,
        public string $path = '',
        public string $reason = '',
    ) {}
}

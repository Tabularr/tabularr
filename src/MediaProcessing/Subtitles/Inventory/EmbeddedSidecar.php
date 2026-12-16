<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * A track a task embedded into a video from a subtitle file: the file's path before the embed, the
 * track's language as an ISO 639-1 code or an empty string, its number of cues when the task read
 * them, and the hash of the file's whole content before the embed as `SubtitleContentHash` gives
 * it, which finds the file's row and check on the New Subtitles page, because the task may move
 * the file to the trash once it is inside the video. `$ofSeveral` says that the file holds several
 * tracks, as a VobSub index does with a track for each of its languages, so the language is the
 * track's own and not the one of the file's name.
 */
final readonly class EmbeddedSidecar
{
    public function __construct(
        public string $path,
        public string $language,
        public ?int $cueCount,
        public string $contentHash = '',
        public bool $ofSeveral = false,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * A subtitle file a task embedded into a video: its path before the embed, its language as an
 * ISO 639-1 code or an empty string, its number of cues when the task read them, and the hash
 * of its whole content before the embed as `SubtitleContentHash` gives it, which finds the file's
 * row and check on the New Subtitles page, because the task may move the file to the trash once
 * it is inside the video.
 */
final readonly class EmbeddedSidecar
{
    public function __construct(
        public string $path,
        public string $language,
        public ?int $cueCount,
        public string $contentHash = '',
    ) {}
}

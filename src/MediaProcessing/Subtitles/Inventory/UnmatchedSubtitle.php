<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * A subtitle file in a scope folder that no video claims, listed as needing a video with
 * the reason the matcher gave.
 */
final readonly class UnmatchedSubtitle
{
    public function __construct(
        public string $path,
        public SubtitleNameTags $tags,
        public VideoMatch $match,
        public ?int $subtitleFileId,
    ) {}

    public function fileName(): string
    {
        return basename($this->path);
    }

    public function format(): SubtitleFormat
    {
        return SubtitleFormat::fromExtension($this->tags->extension);
    }
}

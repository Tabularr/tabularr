<?php

declare(strict_types=1);

namespace App\Web\Services\Subtitles;

/**
 * The file on disk that holds one subtitle source's content.
 *
 * It is the external file itself, or the embedded text cache's copy of a track. `isImage` is
 * true for a PGS stream, which the player draws and the raw view cannot show. `resolved` is
 * true for an external file's real path, which holds no link, so one found there is refused.
 */
final readonly class SubtitleSourceFile
{
    public function __construct(
        public string $path,
        public bool $isImage,
        public bool $resolved = false,
    ) {}
}

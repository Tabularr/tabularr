<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

/**
 * The result of normalizing a subtitle payload: the UTF-8 and LF text, and what had to
 * change to get there.
 *
 * The reasons are what a dry run prints, so they travel with the text rather than being
 * re-derived by comparing before and after. A legacy code page that is a guess leaves
 * `$encodingIsSure` false, and a writer then leaves the file as it is.
 */
final readonly class SubtitleNormalization
{
    /** @param list<SubtitleChangeReason> $reasons */
    public function __construct(
        public string $text,
        public array $reasons,
        public bool $encodingIsSure = true,
    ) {}
}

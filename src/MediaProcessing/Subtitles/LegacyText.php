<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

/** Subtitle text read from a code page, the code page, and whether the reading is more than a guess. */
final readonly class LegacyText
{
    public function __construct(
        public string $text,
        public string $encoding,
        public bool $isSure,
    ) {}
}

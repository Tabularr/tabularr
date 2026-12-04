<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

/** The text options of a cover. Line Padding Width counts the no-break spaces on each side of a line. */
final readonly class CoverTextOptions
{
    public function __construct(
        public bool $linePadding = true,
        public int $paddingWidth = 1,
    ) {}
}

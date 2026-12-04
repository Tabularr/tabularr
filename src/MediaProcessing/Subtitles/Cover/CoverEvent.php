<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

/** One event of a cover's ASS script: its times in milliseconds and its ASS text. */
final readonly class CoverEvent
{
    public function __construct(
        public int $startMs,
        public int $endMs,
        public string $text,
    ) {}
}

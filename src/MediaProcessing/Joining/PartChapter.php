<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

/** One of a part's chapters: its start in nanoseconds from the part's own start, and its Matroska XML. */
final readonly class PartChapter
{
    public function __construct(
        public int    $start,
        public string $atom,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

/**
 * A run of a subtitle file's lines: a cue, or what stands between cues, such as a header, a note,
 * or a style. `$gap` holds the blank lines after it. The pieces of a file joined in their order are
 * the file byte for byte.
 */
final readonly class CueFilePiece
{
    public function __construct(
        public string $text,
        public string $gap = '',
        public ?CueFileCue $cue = null,
    ) {}
}

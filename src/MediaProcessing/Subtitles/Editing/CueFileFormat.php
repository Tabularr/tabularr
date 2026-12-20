<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

/** How {@see CueFile} reads and writes the cues of one subtitle format. */
interface CueFileFormat
{
    /**
     * The text cut into its cues and what stands between them, in the file's order, with a null as
     * the last piece when the text cannot be read to its end. A caller that keeps no piece holds one
     * at a time, because a long subtitle's pieces together take thirty times the memory of its text.
     *
     * @return iterable<int, CueFilePiece|null>
     */
    public function pieces(string $text, string $lineEnding): iterable;

    /** A time as the format writes it, where `$was` is the time it takes the place of. */
    public function time(int $ms, string $was): string;

    /** The text a person typed as the format writes it, where `$was` is the cue they typed it in, or null for a cue they inserted. */
    public function text(string $shown, ?CueFileCue $was, string $lineEnding): string;

    /** The blank lines that part one cue from the next. */
    public function gap(string $lineEnding): string;

    /**
     * Whether the cues stand in the order they start, so a cue a person moved goes to its new
     * place. A player sorts the events of an ASS or SSA file by their times.
     */
    public function keepsStartOrder(): bool;

    /** The line that numbers a cue, or null for a format whose cues carry no number. */
    public function number(int $number, string $lineEnding): ?string;
}

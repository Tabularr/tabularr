<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

/** How {@see CueFile} reads and writes the cues of one subtitle format. */
interface CueFileFormat
{
    /**
     * The text cut into its cues and what stands between them, in the file's order.
     *
     * @return list<CueFilePiece>
     */
    public function pieces(string $text, string $lineEnding): array;

    /** A time as the format writes it, where `$was` is the time it takes the place of. */
    public function time(int $ms, string $was): string;

    /** The text a person typed as the format writes it, where `$before` is the text they were shown. */
    public function text(string $shown, string $before, string $lineEnding): string;

    /** The blank lines that part one cue from the next. */
    public function gap(string $lineEnding): string;

    /**
     * Whether the cues stand in the order they start, so a cue a person moved goes to its new
     * place. A player sorts the events of an ASS or SSA file by their times.
     */
    public function keepsStartOrder(): bool;
}

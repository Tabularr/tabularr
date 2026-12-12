<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * How a request to the subtitle manager ended, as its New Subtitles row says it and as the toast
 * of a failed request says it. The row already shows which subtitle it is, so its sentence says
 * "the subtitle", while the toast names the subtitle as {@see SubtitleRequestName} words it, so
 * two failures at once are told apart.
 */
final readonly class SubtitleRequestSentence
{
    public function __construct(
        public string $row,
        public string $toast,
    ) {}

    /** A sentence the row and the toast share, as one that ended as asked, which raises no toast. */
    public static function same(string $sentence): self
    {
        return new self($sentence, $sentence);
    }

    /**
     * The row's sentence and the toast's, or the row's for both when the subtitle has no name,
     * because Tabularr could not read its row.
     *
     * @param string $name  the subtitle's name, or ''
     * @param string $toast the toast's sentence, with the name in it
     */
    public static function named(string $row, string $name, string $toast): self
    {
        return new self($row, $name === '' ? $row : $toast);
    }
}

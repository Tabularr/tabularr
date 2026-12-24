<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * What Tesseract read of one cue: its text, its lines joined by a line feed, and each of its words
 * with how sure Tesseract was of it and where it stands in the cue's picture.
 *
 * A word is its text, its confidence from 0 to 100, its left edge, top, width, and height in pixels of
 * the cue's own picture, and the line of the cue it stands on, counted from 0. The words are there to
 * help a person who checks the text, so a cue without them is as good a reading as one with them.
 *
 * @phpstan-type OcrWord array{0: string, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int}
 */
final readonly class TesseractCue
{
    /** The columns of a row of Tesseract's table, the last of which is the word itself. */
    private const int COLUMNS = 12;

    /** The level of a row that holds a word, where the others hold a page, a block, a paragraph, or a line. */
    private const string WORD = '5';

    /** @param list<OcrWord> $words */
    public function __construct(
        public string $text,
        public array $words = [],
    ) {}

    /**
     * The words of each picture of a batch from the table Tesseract writes beside the text, by the
     * picture's place in the batch, counted from 0. The table counts pixels from the edge of the picture
     * Tesseract got, which has a margin the cue's own picture has not.
     *
     * @return array<int, list<OcrWord>>
     */
    public static function wordsByPicture(string $table): array
    {
        $words = [];
        $lines = [];
        foreach (explode("\n", $table) as $row) {
            $columns = explode("\t", rtrim($row, "\r"), self::COLUMNS);
            if (count($columns) < self::COLUMNS || $columns[0] !== self::WORD || trim($columns[11]) === '') {
                continue;
            }
            $picture = (int) $columns[1] - 1;
            $line = $columns[2] . '.' . $columns[3] . '.' . $columns[4];
            $lines[$picture][$line] ??= count($lines[$picture] ?? []);
            $words[$picture][] = [
                $columns[11],
                max(0, min(100, (int) round((float) $columns[10]))),
                (int) $columns[6] - PictureCue::MARGIN,
                (int) $columns[7] - PictureCue::MARGIN,
                (int) $columns[8],
                (int) $columns[9],
                $lines[$picture][$line],
            ];
        }

        return $words;
    }
}

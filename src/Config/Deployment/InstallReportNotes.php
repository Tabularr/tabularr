<?php

declare(strict_types=1);

namespace App\Config\Deployment;

/**
 * Places the notes in parentheses of an install's closing report, bin/install-summary.php.
 *
 * A row such as the first network address, the data folder, or the claim code carries a note
 * after its value. The notes line up in one column, three spaces after the longest value that
 * carries one, when every such row then stays within the limit, so a reader finds them in one
 * place. When one row would pass the limit, every note keeps three spaces after its own value
 * instead, because a note pushed past the report's width wraps in a package manager's output
 * and reads as a line of its own.
 *
 * It stays extension-free, as the report does, because the report runs on a bare bundle with no
 * php.ini. Widths are counted in characters with PCRE, which is part of every PHP, so a path
 * with an accent counts once per letter.
 */
final readonly class InstallReportNotes
{
    /** The spaces between a value and its note. */
    private const string GAP = '   ';

    private function __construct() {}

    /**
     * The report's lines with every note in place.
     *
     * @param list<string|array{0: string, 1: string}> $lines each line, or a row and its note
     * @param int $limit the most characters a row with its note may take
     * @return list<string>
     */
    public static function align(array $lines, int $limit): array
    {
        $noted = array_filter($lines, is_array(...));
        $column = 0;
        foreach ($noted as [$row]) {
            $column = max($column, self::width($row));
        }
        $column += strlen(self::GAP);

        $fits = true;
        foreach ($noted as [, $note]) {
            $fits = $fits && $column + self::width($note) <= $limit;
        }

        return array_map(static function (string|array $line) use ($column, $fits): string {
            if (is_string($line)) {
                return $line;
            }
            [$row, $note] = $line;

            return $fits
                ? $row . str_repeat(' ', $column - self::width($row)) . $note
                : $row . self::GAP . $note;
        }, $lines);
    }

    /** Characters, not bytes, and bytes for text that is not UTF-8. */
    private static function width(string $text): int
    {
        $count = preg_match_all('/./su', $text);

        return is_int($count) ? $count : strlen($text);
    }
}

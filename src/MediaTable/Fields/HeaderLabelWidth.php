<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

/**
 * How wide a media table header is in pixels, reckoned from its label, so a column's default
 * width can show the whole header.
 *
 * The header writes its label in 600 14px IBM Plex Sans, the font Tabularr ships, and adds 10
 * pixels of padding on each side and the sort mark of 10 pixels after a gap of 6. Each
 * character's width below is what a browser drew for it in that font. A label is reckoned as the
 * sum of its characters, which leaves out kerning, so the reckoning is within 3 pixels of the
 * browser's for every provider column, and {@see SLACK} covers the difference. A character not
 * in the table counts as the widest letter, W.
 */
final class HeaderLabelWidth
{
    /** The pixels a header adds to its label: the padding, the sort mark, and its gap. */
    public const int CHROME = 36;

    /** The pixels kept beyond the reckoning, because it leaves out kerning. */
    public const int SLACK = 4;

    /** The width of each printable ASCII character in the header's font. */
    private const array CHARACTERS = [
        ' ' => 3.305, '!' => 4.327, '"' => 6.595, '#' => 9.184, '$' => 8.4, '%' => 13.441, '&' => 9.982, "'" => 3.641,
        '(' => 4.719, ')' => 4.719, '*' => 7.784, '+' => 8.4, ',' => 4.187, '-' => 5.628, '.' => 4.187, '/' => 3.866,
        '0' => 8.4, '1' => 8.4, '2' => 8.4, '3' => 8.4, '4' => 8.4, '5' => 8.4, '6' => 8.4, '7' => 8.4, '8' => 8.4, '9' => 8.4,
        ':' => 4.466, ';' => 4.466, '<' => 8.4, '=' => 8.4, '>' => 8.4, '?' => 6.902, '@' => 12.587,
        'A' => 9.561, 'B' => 9.282, 'C' => 8.816, 'D' => 9.646, 'E' => 8.4, 'F' => 8.078, 'G' => 9.969, 'H' => 10.066,
        'I' => 5.923, 'J' => 7.491, 'K' => 9.492, 'L' => 7.295, 'M' => 11.438, 'N' => 10.066, 'O' => 9.969, 'P' => 8.974,
        'Q' => 9.969, 'R' => 9.296, 'S' => 8.384, 'T' => 8.352, 'U' => 9.646, 'V' => 8.999, 'W' => 13.325, 'X' => 9.17,
        'Y' => 8.848, 'Z' => 8.387, '[' => 4.606, '\\' => 6.119, ']' => 4.606, '^' => 8.4, '_' => 7.827, '`' => 8.4,
        'a' => 7.827, 'b' => 8.4, 'c' => 7.112, 'd' => 8.4, 'e' => 7.813, 'f' => 4.938, 'g' => 7.704, 'h' => 8.232,
        'i' => 3.85, 'j' => 3.85, 'k' => 7.869, 'l' => 4.022, 'm' => 12.432, 'n' => 8.232, 'o' => 7.882, 'p' => 8.4,
        'q' => 8.4, 'r' => 5.502, 's' => 6.897, 't' => 5.154, 'u' => 8.232, 'v' => 7.337, 'w' => 11.466, 'x' => 7.616,
        'y' => 7.337, 'z' => 7.028, '{' => 5.082, '|' => 5.264, '}' => 5.082, '~' => 8.4,
    ];

    private function __construct() {}

    /** The label's own width in pixels, without the header's padding and sort mark. */
    public static function label(string $label): float
    {
        $width = 0.0;
        foreach (mb_str_split($label) as $character) {
            $width += self::CHARACTERS[$character] ?? self::CHARACTERS['W'];
        }

        return $width;
    }

    /** The pixels a header needs to show the whole label, the padding, the sort mark, and the slack included. */
    public static function header(string $label): int
    {
        return (int) ceil(self::label($label)) + self::CHROME + self::SLACK;
    }
}

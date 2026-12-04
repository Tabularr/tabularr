<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\VisibleText;

/**
 * The tile a title with no poster shows on the library band's shelf: up to two initials of
 * its name on a color drawn from the name, so neighboring titles differ and a title keeps
 * its color between visits. A leading article gives no initial, so The Wire reads W.
 */
final readonly class PosterInitials
{
    /** Leading words a name's initials skip, when another word follows. */
    private const array ARTICLES = ['the', 'a', 'an'];

    /** The most letters a tile shows. */
    private const int MAX_LETTERS = 2;

    /**
     * Up to two uppercase initials of the name's words, or '' for a name with no letter or
     * digit.
     */
    public static function initials(string $name): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', VisibleText::validUtf8($name), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || $words === []) {
            return '';
        }
        if (count($words) > 1 && in_array(mb_strtolower($words[0]), self::ARTICLES, true)) {
            array_shift($words);
        }
        $letters = '';
        foreach (array_slice($words, 0, self::MAX_LETTERS) as $word) {
            $letters .= mb_strtoupper(mb_substr($word, 0, 1));
        }

        return $letters;
    }

    /** The tile's hue in degrees, 0 to 359, the same for the same name on every render. */
    public static function hue(string $name): int
    {
        return crc32(mb_strtolower(trim($name))) % 360;
    }
}

<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

use Site\View\Html;

/**
 * A stranger's text as the reviewer reads it. A character that shows nothing is written as its number, and
 * so is each letter outside the Latin alphabet beside the letter.
 */
final class Revealed
{
    private const string HIDDEN = '/[\p{C}\p{Zl}\p{Zp}\x{00A0}\x{034F}\x{115F}\x{1160}\x{1680}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2000}-\x{200A}\x{202F}\x{205F}\x{2800}\x{3000}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{FFFD}\x{E0100}-\x{E01EF}]/u';
    private const string FOREIGN = '/(?!\p{Latin})[\p{L}\p{Nd}]|[\x{FF01}-\x{FF5E}]/u';

    public static function toHtml(string $text): string
    {
        $html = '';
        foreach (mb_str_split(mb_scrub($text, 'UTF-8'), 1, 'UTF-8') as $character) {
            $html .= match (true) {
                preg_match('/^[\n\x20-\x7E]$/', $character) === 1 => Html::e($character),
                preg_match(self::HIDDEN, $character) !== 0       => self::mark(self::number($character)),
                preg_match(self::FOREIGN, $character) === 1      => Html::e($character) . self::mark(self::number($character), 'ps-code--letter'),
                default                                          => Html::e($character),
            };
        }

        return $html;
    }

    private static function mark(string $number, string $class = ''): string
    {
        return '<span class="' . Html::e(trim('ps-code ' . $class)) . '">' . Html::e($number) . '</span>';
    }

    private static function number(string $character): string
    {
        return sprintf('U+%04X', mb_ord($character, 'UTF-8'));
    }
}

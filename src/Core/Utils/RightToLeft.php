<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Whether a text holds a character that reads from right to left or sets a direction, which a
 * name needs isolated for, so a number after it, as in "סדרות 4K", stays on its side and the words
 * around it keep their order.
 */
final class RightToLeft
{
    /**
     * Hebrew, Arabic and the other right-to-left scripts, their presentation forms, the
     * right-to-left and Arabic letter marks, and the marks that embed, override, or isolate.
     */
    private const string CHARACTER = '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}\x{10800}-\x{10FFF}\x{1E800}-\x{1EFFF}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    private function __construct() {}

    /** Whether the text holds a right-to-left character or a direction mark. */
    public static function in(string $text): bool
    {
        return preg_match(self::CHARACTER, $text) === 1;
    }
}

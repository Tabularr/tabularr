<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * The bytes of a text that are part of no valid UTF-8 character, as a file name on Linux can hold.
 *
 * It is PCRE alone, because a launcher logs with no extension loaded.
 */
final class InvalidUtf8
{
    /** Skips every valid character and matches one byte that is part of none. */
    private const string BYTE = '/(?:[\x00-\x7f]|[\xc2-\xdf][\x80-\xbf]|\xe0[\xa0-\xbf][\x80-\xbf]|[\xe1-\xec\xee\xef][\x80-\xbf]{2}'
        . '|\xed[\x80-\x9f][\x80-\xbf]|\xf0[\x90-\xbf][\x80-\xbf]{2}|[\xf1-\xf3][\x80-\xbf]{3}|\xf4[\x80-\x8f][\x80-\xbf]{2})++(*SKIP)(*FAIL)|[\x80-\xff]/';

    /** The private characters {@see hold()} writes, one for each byte from 0x80 up. */
    private const string HELD = '/[\x{10FE80}-\x{10FEFF}]/u';

    private const int HELD_BASE = 0x10FE00;

    private function __construct() {}

    public static function isIn(string $text): bool
    {
        return preg_match('//u', $text) !== 1;
    }

    /** @param \Closure(int): string $replacement What stands for the byte. */
    public static function replace(string $text, \Closure $replacement): string
    {
        return self::isIn($text)
            ? preg_replace_callback(self::BYTE, static fn(array $match): string => $replacement(ord($match[0])), $text) ?? $text
            : $text;
    }

    /**
     * The text with one private character for each such byte, so a text function keeps the byte
     * and counts it as one character. {@see release()} turns them back.
     */
    public static function hold(string $text): string
    {
        return self::replace($text, static fn(int $byte): string => mb_chr(self::HELD_BASE + $byte, 'UTF-8'));
    }

    public static function release(string $text): string
    {
        return preg_replace_callback(self::HELD, static fn(array $match): string => chr(mb_ord($match[0], 'UTF-8') & 0xFF), $text) ?? $text;
    }
}

<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Utils\UnicodeLower;
use App\Library\Release\MediaTokenSpellings;

/** Converts imported tag names with separator cleanup and the spellings in {@see MediaTokenSpellings}. */
final readonly class TagNameSmartCaseConverter
{
    /** Smart case recognizes whole words and leaves separators intact unless cleanup is enabled. */
    public function convert(string $name, bool $cleanSeparators, bool $smartCase, bool $keepShortUpper): string
    {
        if ($cleanSeparators) {
            $name = preg_replace('/[-_]+/u', ' ', $name) ?? $name;
            $name = preg_replace('/\s+/u', ' ', trim($name)) ?? $name;
        }
        if (!$smartCase) {
            return $name;
        }

        return preg_replace_callback(
            "/[\p{L}\p{N}]+(?:['’][\p{L}\p{N}]+)*/u",
            static fn(array $match): string => self::convertWord($match[0], $keepShortUpper),
            $name,
        ) ?? $name;
    }

    /** Known words retain their possessive suffix; other words use an initial capital. */
    private static function convertWord(string $input, bool $keepShortUpper): string
    {
        $word = UnicodeLower::lower($input);
        $spelling = MediaTokenSpellings::spell($word);
        if ($spelling !== null) {
            return $spelling;
        }
        if (preg_match("/^(.+)(['’]s)$/u", $word, $possessive) === 1) {
            $base = MediaTokenSpellings::known($possessive[1]);
            if ($base !== null) {
                return $base . $possessive[2];
            }
        }
        if ($keepShortUpper && preg_match('/^\p{L}{2,3}$/u', $word) === 1 && preg_match('/[aeiouy]/u', $word) === 0) {
            return mb_strtoupper($word);
        }

        return mb_strtoupper(mb_substr($word, 0, 1)) . mb_substr($word, 1);
    }
}

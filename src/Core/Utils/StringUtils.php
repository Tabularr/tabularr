<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

class StringUtils
{
    /** What stripSpecialCharacters() writes in place of a symbol unless told otherwise. */
    public const string DEFAULT_REPLACEMENT_CHARACTER = '_';

    /** What stripSpecialCharacters() puts first in `$replaced` when it dropped invalid UTF-8 bytes. */
    public const string INVALID_UTF8_MARKER = '[INVALID_UTF8_BYTES]';

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Lower-cases the text and collapses runs of non-alphanumerics to single hyphens.
     * Leading and trailing hyphens are preserved.
     */
    public function toSlug(string $value): string
    {
        $value = strtolower(trim($value));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $value);
        return $slug ?? '';
    }

    /**
     * @param string $text
     * @return string
     */
    public function removeBom(string $text): string
    {
        $boms = [
            "\x00\x00\xFE\xFF" => 4, // UTF-32 BE BOM
            "\xFF\xFE\x00\x00" => 4, // UTF-32 LE BOM
            "\xDD\x73\x66\x73" => 4, // UTF-EBCDIC BOM
            "\xEF\xBB\xBF"     => 3,     // UTF-8 BOM
            "\x2B\x2F\x76"     => 3,     // UTF-7 BOM (one of possible variants)
            "\xF7\x64\x4C"     => 3,     // UTF-1 BOM
            "\xFE\xFF"         => 2, // UTF-16 BE BOM
            "\xFF\xFE"         => 2, // UTF-16 LE BOM
        ];

        foreach ($boms as $bom => $length) {
            if (str_starts_with($text, $bom)) {
                return substr($text, $length);
            }
        }

        return $text;
    }

    /**
     * @param string $text
     * @return string
     */
    public function trimEachLine(string $text): string
    {
        $lines = explode("\n", $text);
        $trimmed_lines = array_map('mb_trim', $lines);
        $filtered_lines = array_filter($trimmed_lines, static function (string $line): bool {
            return $line !== '';
        });
        return implode("\n", $filtered_lines);
    }

    /**
     * Seconds from `HH:MM:SS,sss` or `MM:SS,sss`, and 0.0 from anything else.
     *
     * It is total by construction, because it is fed from subtitle files the app did not
     * write. An ASS event whose `Start` field is empty or is a word, which a mangled
     * `Format:` line produces routinely, carries no colon at all. A malformed time is not a
     * time, so it reads as 0.0 rather than as a warning plus a fabricated number, and that
     * includes a time with a non-numeric component.
     */
    public function convertSubtitleTimeToSeconds(string $time): float
    {
        $time = str_replace(',', '.', $time);
        $parts = explode(':', $time);
        foreach ($parts as $part) {
            if (!is_numeric($part)) {
                return 0.0;
            }
        }

        if (count($parts) === 3) {
            // HH:MM:SS.sss format
            [$hours, $minutes, $seconds] = $parts;
            return (float) $hours * 3600 + (float) $minutes * 60 + (float) $seconds;
        }
        if (count($parts) === 2) {
            // MM:SS.sss format
            [$minutes, $seconds] = $parts;
            return (float) $minutes * 60 + (float) $seconds;
        }

        return 0.0;
    }

    /**
     * Letters with no canonical decomposition, and the plain spelling each becomes when
     * transliteration is on. Every other accented Latin letter decomposes instead.
     *
     * @var array<string, string>
     */
    private const array TRANSLITERATIONS = [
        '¡' => 'i',
        'μ' => 'u',
        'ß' => 'ss',
        'ẞ' => 'SS',
        'æ' => 'ae',
        'Æ' => 'AE',
        'œ' => 'oe',
        'Œ' => 'OE',
        'ø' => 'o',
        'Ø' => 'O',
        'đ' => 'd',
        'Đ' => 'D',
        'ð' => 'd',
        'Ð' => 'D',
        'ħ' => 'h',
        'Ħ' => 'H',
        'ı' => 'i',
        'ŀ' => 'l',
        'Ŀ' => 'L',
        'ł' => 'l',
        'Ł' => 'L',
        'ŧ' => 't',
        'Ŧ' => 'T',
        'þ' => 'th',
        'Þ' => 'Th',
    ];

    /**
     * Normalizes a filename or path to characters every filesystem and client handles.
     *
     * Symbols become $replacement, accented letters become plain ones when $transliterate
     * is on, and each of $extraCharacters also becomes $replacement. $replaced collects
     * every character that changed.
     *
     * @param list<string> $extraCharacters
     */
    public function stripSpecialCharacters(
        string $str,
        ?string &$replaced = null,
        string $replacement = self::DEFAULT_REPLACEMENT_CHARACTER,
        bool $transliterate = true,
        array $extraCharacters = [],
    ): string {
        $this->logger->debug('stripSpecialCharacters: processing ' . CountFormatter::withNoun(strlen($str), 'byte', 'bytes'), LogCategory::forClass(self::class));

        // Remove the BOM if there is one.
        $str = $this->removeBom($str);

        // Normalize when ext-intl is available.
        if (class_exists('Normalizer')) {
            $normalized = @\Normalizer::normalize($str, \Normalizer::FORM_C);

            if ($normalized !== false) {
                $str = $normalized;
            }
        }

        // Detect invalid UTF-8 sequences. preg_match with /u returns false on bad UTF-8,
        // and the @ suppresses the warning an older PHP build raises for one.
        $hadInvalidUtf8 = false;
        if (@preg_match('//u', $str) === false) {
            $hex = strtoupper(bin2hex($str));
            $this->logger->error("Invalid UTF-8 byte sequence detected in input string. Hex: {$hex}");
            $hadInvalidUtf8 = true;
            $str = $this->stripInvalidUtf8Bytes($str);
        }

        // Detect Unicode "Other" category characters, which are control, format,
        // unassigned and private-use. They are not stripped here, and the throw leaves the
        // caller to map them.
        $removed = @preg_replace('/\p{C}+/u', '', $str);
        if (is_string($removed)) {
            $str = $removed;
        } else {
            // Fallback: strip the ASCII control characters, 0x00 to 0x1F and 0x7F.
            $fallback = preg_replace('/[\x00-\x1F\x7F]+/', '', $str);
            if (is_string($fallback)) {
                $str = $fallback;
            } else {
                // Keep $str a string.
                $str = (string) $str;
            }
        }

        // No invalid UTF-8 bytes and no \p{C} characters remain, so the per-character
        // replacement below can run.

        preg_match_all('/./u', $str, $matches);
        $chars = $matches[0];

        $out_str = '';
        $replaced = $hadInvalidUtf8 ? self::INVALID_UTF8_MARKER : '';
        foreach ($chars as $char) {
            if (in_array($char, $extraCharacters, true)) {
                $out_str .= $replacement;
                $replaced .= $char;
                continue;
            }
            $plain = $this->plainLetter($char);
            if ($plain !== null) {
                if ($transliterate) {
                    $out_str .= $plain;
                    $replaced .= $char;
                } else {
                    $out_str .= $char;
                }
                continue;
            }
            switch ($char) {
                case '∞':
                case '・':
                case '☆':
                case '彡':
                case '♀':
                case '♂':
                case '♥':
                case '♡':
                case '≠':
                case '♪':
                case '↑':
                case '▽':
                case '★':
                case '٨':
                case 'Ⅱ':
                case '⅓':
                case '⁴':
                case '♫':
                case '✩':
                case '⭐︎':
                case 'ـ':
                case '❤':
                case '♬':
                case '$':
                case '₃':
                case '／':
                case 'π':
                case '＜':
                case '＞':
                case '■':
                    $out_str .= $replacement;
                    $replaced .= $char;
                    break;
                case '⇔':
                case '→':
                case '―':
                case '–':
                case '—':
                case '~':
                case '­':
                    $out_str .= '-';
                    $replaced .= $char;
                    break;
                case '✕':
                    $out_str .= 'X';
                    $replaced .= $char;
                    break;
                case 'ʻ':
                case '′':
                case '’':
                case '`':
                case '‘':
                case '"':
                    $out_str .= '\'';
                    $replaced .= $char;
                    break;
                case '…':
                    $out_str .= '...';
                    $replaced .= $char;
                    break;
                case ' ':
                case '【':
                case '】':
                    $out_str .= ' ';
                    $replaced .= $char;
                    break;
                case '‎':
                    $out_str .= '';
                    $replaced .= $char;
                    break;
                default:
                    $out_str .= $char;
            }
        }
        return preg_replace('/\s+/', ' ', $out_str) ?? $out_str;
    }

    /**
     * The plain spelling of an accented Latin letter, or null for any other character.
     *
     * Only a Latin letter loses its marks, because a mark on a Cyrillic or kana letter makes
     * a different letter, such as й from и or が from か.
     */
    private function plainLetter(string $char): ?string
    {
        if (isset(self::TRANSLITERATIONS[$char])) {
            return self::TRANSLITERATIONS[$char];
        }
        if (preg_match('/^\p{Latin}$/u', $char) !== 1) {
            return null;
        }
        $decomposed = \Normalizer::normalize($char, \Normalizer::FORM_D);
        if ($decomposed === false) {
            return null;
        }
        $plain = preg_replace('/\p{Mn}+/u', '', $decomposed);
        return $plain === null || $plain === '' || $plain === $char ? null : $plain;
    }

    /**
     * Removes malformed UTF-8 byte sequences while preserving valid bytes.
     */
    private function stripInvalidUtf8Bytes(string $str): string
    {
        if (@preg_match('//u', $str) === 1) {
            return $str;
        }

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $str);
            if (is_string($converted) && $converted !== '' && @preg_match('//u', $converted) === 1) {
                return $converted;
            }
        }

        $clean = '';
        $len = strlen($str);
        $i = 0;

        while ($i < $len) {
            $byte = ord($str[$i]);

            if ($byte <= 0x7F) {
                $clean .= $str[$i];
                $i++;
                continue;
            }

            $seqLen = 0;
            if ($byte >= 0xC2 && $byte <= 0xDF) {
                $seqLen = 2;
            } elseif ($byte >= 0xE0 && $byte <= 0xEF) {
                $seqLen = 3;
            } elseif ($byte >= 0xF0 && $byte <= 0xF4) {
                $seqLen = 4;
            }

            if ($seqLen === 0 || ($i + $seqLen) > $len) {
                $i++;
                continue;
            }

            $valid = true;
            for ($j = 1; $j < $seqLen; $j++) {
                $next = ord($str[$i + $j]);
                if (($next & 0xC0) !== 0x80) {
                    $valid = false;
                    break;
                }
            }

            if ($valid) {
                $clean .= substr($str, $i, $seqLen);
                $i += $seqLen;
            } else {
                $i++;
            }
        }

        return $clean;
    }

}

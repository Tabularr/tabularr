<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use ForceUTF8\Encoding;

/**
 * Decodes subtitle text that is not UTF-8 from the code page whose reading holds the most
 * common words of a language.
 *
 * Only words with a letter outside ASCII are counted, because every code page tried reads
 * ASCII alike. Windows-1252 wins a tie, and a language in the file name picks its own code
 * page when no word decides. A reading that is still a guess is marked unsure, so a writer
 * leaves the file as it is rather than saving letters of the wrong alphabet.
 */
final class LegacyEncoding
{
    /** Why a subtitle whose code page is a guess is left as it is. */
    public const string UNSURE = 'The subtitle is not UTF-8, and its letters fit no code page Tabularr can tell. '
        . 'Save it as UTF-8, or name its language in the file name, as in Movie.el.srt. The file is left as it is.';

    /** The Windows-1252 reading, which also keeps the valid UTF-8 of a file that mixes both. */
    public const string WINDOWS_1252 = 'Windows-1252';

    /**
     * The code pages tried after Windows-1252, as ICU names them, in the order a tie is settled.
     *
     * @var array<string, string>
     */
    private const array CODE_PAGES = [
        'Windows-1250' => 'cp1250',
        'Windows-1251' => 'cp1251',
        'Windows-1254' => 'cp1254',
        'Windows-1257' => 'cp1257',
        'Windows-1256' => 'cp1256',
        'KOI8-R' => 'koi8-r',
        'Windows-1258' => 'cp1258',
        'Windows-1253' => 'cp1253',
        'Windows-1255' => 'cp1255',
        'Windows-874' => 'windows-874',
        'Shift_JIS' => 'ibm-943_P15A-2003',
        'GB18030' => 'gb18030',
        'Big5' => 'big5',
        'EUC-KR' => 'windows-949-2000',
    ];

    /** @var array<string, string> The code page a language was saved in before UTF-8, by its ISO 639-1 code. */
    private const array LANGUAGE_CODE_PAGES = [
        'pl' => 'Windows-1250', 'cs' => 'Windows-1250', 'sk' => 'Windows-1250', 'hu' => 'Windows-1250', 'hr' => 'Windows-1250',
        'sl' => 'Windows-1250', 'bs' => 'Windows-1250', 'ro' => 'Windows-1250', 'sq' => 'Windows-1250',
        'ru' => 'Windows-1251', 'uk' => 'Windows-1251', 'be' => 'Windows-1251', 'bg' => 'Windows-1251', 'sr' => 'Windows-1251',
        'mk' => 'Windows-1251', 'tr' => 'Windows-1254', 'az' => 'Windows-1254', 'lt' => 'Windows-1257', 'lv' => 'Windows-1257',
        'et' => 'Windows-1257', 'ar' => 'Windows-1256', 'fa' => 'Windows-1256', 'ur' => 'Windows-1256', 'vi' => 'Windows-1258',
        'el' => 'Windows-1253', 'he' => 'Windows-1255', 'yi' => 'Windows-1255', 'th' => 'Windows-874', 'ja' => 'Shift_JIS',
        'zh' => 'GB18030', 'ko' => 'EUC-KR',
    ];

    /** A word whose letters are more than this share outside ASCII is not Latin text, but letters of another alphabet read as Latin. */
    private const float FOREIGN_LETTER_SHARE = 0.5;

    /** The share of such words from which a Windows-1252 reading is a guess. */
    private const float UNSURE_WORD_SHARE = 0.5;

    /** Common words a reading needs to win, because one short word of another alphabet turns up by chance. */
    private const int MIN_HITS = 2;

    /** How many dot segments before the extension may name the language. */
    private const int NAME_SEGMENTS_READ = 3;

    /** Words with a letter outside ASCII below which a reading cannot be judged and stands. */
    private const int MIN_JUDGED_WORDS = 3;

    private function __construct() {}

    /** The text as UTF-8, read from the code page that fits it best. `$fileName` may name the language. */
    public static function decode(string $bytes, string $fileName = ''): LegacyText
    {
        $vocabulary = self::vocabulary();
        $windows1252 = self::windows1252($bytes);
        $best = new LegacyText($windows1252, self::WINDOWS_1252, true);
        $bestHits = self::hits($windows1252, $vocabulary);
        foreach (self::CODE_PAGES as $name => $icuName) {
            $text = self::convert($bytes, $icuName);
            if ($text === null) {
                continue;
            }
            $hits = self::hits($text, $vocabulary);
            if ($hits > $bestHits) {
                [$best, $bestHits] = [new LegacyText($text, $name, true), $hits];
            }
        }
        if ($bestHits >= self::MIN_HITS) {
            return $best;
        }

        $named = self::LANGUAGE_CODE_PAGES[self::nameLanguage($fileName)] ?? null;
        $text = $named === null ? null : self::convert($bytes, self::CODE_PAGES[$named]);
        if ($named !== null && $text !== null) {
            return new LegacyText($text, $named, true);
        }

        return new LegacyText($windows1252, self::WINDOWS_1252, !self::readsAsAnotherAlphabet($windows1252));
    }

    /**
     * Windows-1252 for the invalid bytes alone, so valid UTF-8 beside them stays as it is.
     * The E_DEPRECATED silencer is one ForceUTF8 needs on PHP 8.5.
     */
    private static function windows1252(string $bytes): string
    {
        set_error_handler(static fn(int $level): bool => $level === E_DEPRECATED, E_DEPRECATED);
        try {
            $converted = Cast::toString(Encoding::toUTF8($bytes));
        } finally {
            restore_error_handler();
        }

        return mb_check_encoding($converted, 'UTF-8')
            ? $converted
            : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    /** The bytes read in one code page, or null when it leaves a byte it has no character for. */
    private static function convert(string $bytes, string $icuName): ?string
    {
        $text = \UConverter::transcode($bytes, 'UTF-8', $icuName);
        if (!is_string($text) || str_contains($text, "\u{FFFD}") || (str_contains($text, "\x1A") && !str_contains($bytes, "\x1A"))) {
            return null;
        }

        return $text;
    }

    /**
     * How many words outside ASCII are common words of a language.
     *
     * @param array<string, true> $vocabulary
     */
    private static function hits(string $text, array $vocabulary): int
    {
        $hits = 0;
        foreach (self::foreignWords($text) as $word) {
            $hits += mb_strlen($word) >= 2 && isset($vocabulary[self::normalize($word)]) ? 1 : 0;
        }

        return $hits;
    }

    /** Whether most words outside ASCII are letters of another alphabet read as accented Latin. */
    private static function readsAsAnotherAlphabet(string $text): bool
    {
        $words = self::foreignWords($text);
        if (count($words) < self::MIN_JUDGED_WORDS) {
            return false;
        }
        $foreign = 0;
        foreach ($words as $word) {
            $letters = mb_strlen($word);
            $outside = (int) preg_match_all('/[^\x00-\x7F]/u', $word);
            $foreign += $letters >= 3 && $outside / $letters > self::FOREIGN_LETTER_SHARE ? 1 : 0;
        }

        return $foreign / count($words) >= self::UNSURE_WORD_SHARE;
    }

    /** @return list<string> the words of the text with a letter outside ASCII */
    private static function foreignWords(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}]+/u', $text, $matches);

        return array_values(array_filter($matches[0], static fn(string $word): bool => preg_match('/[^\x00-\x7F]/', $word) === 1));
    }

    /** The same spelling {@see \App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector} compares words in. */
    private static function normalize(string $word): string
    {
        $word = \Normalizer::normalize($word, \Normalizer::FORM_C) ?: $word;

        return strtr(mb_strtolower($word), ['ș' => 'ş', 'ț' => 'ţ', "i\u{0307}" => 'i']);
    }

    /** @return array<string, true> every listed word that has a letter outside ASCII */
    private static function vocabulary(): array
    {
        $words = [];
        foreach ((new LanguageVocabulary())->lists() as $list) {
            foreach ($list['words'] as $word) {
                if (preg_match('/[^\x00-\x7F]/', $word) === 1) {
                    $words[self::normalize($word)] = true;
                }
            }
        }

        return $words;
    }

    /** The ISO 639-1 code a dot segment of the file name names, such as `el` in `Movie.el.srt`, or ''. */
    private static function nameLanguage(string $fileName): string
    {
        $segments = array_slice(explode('.', strtolower(basename($fileName))), 1, -1);
        $languages = new LanguageUtils();
        foreach (array_slice(array_reverse($segments), 0, self::NAME_SEGMENTS_READ) as $segment) {
            $code = $languages->normalizeToIso2(explode('-', $segment)[0]);
            if ($code !== null && strtolower($code) !== 'hi' && !LanguageUtils::isFileNameWord($segment)) {
                return strtolower($code);
            }
        }

        return '';
    }
}

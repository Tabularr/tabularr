<?php

declare(strict_types=1);

namespace App\MediaProcessing\Formats;

/**
 * The track languages a MOV keeps when FFmpeg writes it, and the code each is written with.
 *
 * FFmpeg's MOV muxer keeps a track's language only as a number of QuickTime's own table of
 * Macintosh languages, and it finds the number by the exact three letters its table gives the
 * language, which for some languages are not the ISO 639-2 code Tabularr writes into an MP4:
 * German is `ger` there and not `deu`, Swedish `sve` and not `swe`, and Irish `iri` and not `gle`.
 * A code the table does not hold, such as `fil` or `zul`, is written as no language at all. The
 * MP4 muxer keeps every ISO 639-2 code. Measured with FFmpeg 7.1.6 and MediaInfo 25.04, and the
 * table is FFmpeg's `mov_mdhd_language_map` in `libavformat/isom.c`.
 *
 * Twelve languages of the table are left out, because MediaInfo, which Tabularr reads a file with,
 * reads them as other languages: from Welsh on it reads each as the one before it in the table, so
 * Welsh as Esperanto, Basque as Welsh, Catalan as Basque, and Latin as Catalan, and Tigrinya as no
 * language. FFmpeg writes and reads each of them right, but Tabularr would show the wrong language
 * and write it again at every run. Measured with MediaInfo 25.04.
 */
final class QuickTimeLanguages
{
    /**
     * The codes of FFmpeg's table that it writes and MediaInfo reads as the same language. Its
     * Croatian, Faroese, Serbian, and Punjabi entries are two letters and a space, which no
     * three-letter code matches, so a MOV keeps none of those four.
     *
     * @var list<string>
     */
    public const array CODES = [
        'eng', 'fra', 'ger', 'ita', 'dut', 'sve', 'spa', 'dan', 'por', 'nor', 'heb', 'jpn', 'ara', 'fin', 'gre',
        'ice', 'mlt', 'tur', 'chi', 'urd', 'hin', 'tha', 'kor', 'lit', 'pol', 'hun', 'est', 'lav', 'smi', 'per',
        'rus', 'iri', 'alb', 'ron', 'ces', 'slk', 'slv', 'yid', 'mac', 'bul', 'ukr', 'bel', 'uzb', 'kaz', 'aze',
        'arm', 'geo', 'mol', 'kir', 'tgk', 'tuk', 'mon', 'pus', 'kur', 'kas', 'snd', 'tib', 'nep', 'san', 'mar',
        'ben', 'asm', 'guj', 'ori', 'mal', 'kan', 'tam', 'tel', 'sin', 'bur', 'khm', 'lao', 'vie', 'ind', 'tgl',
        'may', 'amh', 'orm', 'som', 'swa', 'kin', 'run', 'nya', 'mlg', 'epo',
    ];

    /**
     * The ISO 639-2 codes of a language the table holds under its other code, which is the other
     * one of the language's two ISO 639-2 codes, or for Swedish and Irish the table's own.
     *
     * @var array<string, string>
     */
    private const array SAME_LANGUAGE = [
        'fre' => 'fra', 'deu' => 'ger', 'nld' => 'dut', 'swe' => 'sve', 'ell' => 'gre', 'isl' => 'ice',
        'zho' => 'chi', 'fas' => 'per', 'gle' => 'iri', 'sqi' => 'alb', 'rum' => 'ron', 'cze' => 'ces',
        'slo' => 'slk', 'mkd' => 'mac', 'hye' => 'arm', 'kat' => 'geo', 'bod' => 'tib', 'mya' => 'bur',
        'msa' => 'may',
    ];

    private function __construct() {}

    /**
     * Every three-letter code FFmpeg writes into a MOV as a language, the table's own and the
     * other ISO 639-2 code of a language it holds.
     *
     * @return list<string>
     */
    public static function heldCodes(): array
    {
        return [...self::CODES, ...array_keys(self::SAME_LANGUAGE)];
    }

    /**
     * The code FFmpeg writes into a MOV for a three-letter ISO 639-2 code, such as `ger` for `deu`,
     * or null for a language the table does not hold.
     */
    public static function code(string $iso639): ?string
    {
        $code = strtolower(trim($iso639));
        if (in_array($code, self::CODES, true)) {
            return $code;
        }

        return self::SAME_LANGUAGE[$code] ?? null;
    }
}

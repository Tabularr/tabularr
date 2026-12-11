<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Finds Greek text that a wrong character set broke and turns it back into the Greek it was.
 *
 * Greek written as UTF-8 and read as Windows-1253 keeps every byte, because each letter is two
 * bytes, a first byte that Windows-1253 reads as a capital Xi or Omicron and a second byte that
 * it reads as a symbol, such as `Ξ±` for `α`. {@see RUN} finds two such pairs in a row, or a
 * capital Xi before a symbol of the Latin-1 range or a capital with an accent, which no Greek
 * word holds, so a Greek word that starts with Xi, such as `Ξέρω`, is kept. {@see repaired()}
 * writes each character of a run as the byte Windows-1253 gives it and reads the bytes as UTF-8.
 * A run that holds a character no byte of Windows-1253 stands for, such as the replacement
 * character a reader writes for a byte it could not read, cannot turn back.
 */
final class MisreadGreek
{
    /**
     * The symbols Windows-1253 reads its bytes 0x80 to 0xBF as, which every second byte of a Greek
     * letter in UTF-8 is, with the control characters a reader may keep for the bytes Windows-1253
     * leaves unassigned, and the replacement character a reader writes for them instead.
     */
    private const string SECOND = '\x{0080}-\x{00BF}\x{0192}\x{0384}-\x{038F}\x{2013}\x{2014}\x{2015}\x{2018}-\x{201E}\x{2020}-\x{2022}\x{2026}\x{2030}\x{2039}\x{203A}\x{20AC}\x{2122}\x{FFFD}';

    /** A run of broken Greek, as the doc of the class says. */
    public const string RUN = '/(?:[ΞΟ][' . self::SECOND . ']){2,}|Ξ[\x{00A0}-\x{00BF}\x{0384}-\x{038F}\x{FFFD}]/u';

    /** The code point of each character Windows-1253 reads its bytes 0x80 to 0xBF as, in byte order. */
    private const array BYTES_80_TO_BF = [
        0x20AC, 0x0081, 0x201A, 0x0192, 0x201E, 0x2026, 0x2020, 0x2021, 0x0088, 0x2030, 0x008A, 0x2039, 0x008C, 0x008D, 0x008E, 0x008F,
        0x0090, 0x2018, 0x2019, 0x201C, 0x201D, 0x2022, 0x2013, 0x2014, 0x0098, 0x2122, 0x009A, 0x203A, 0x009C, 0x009D, 0x009E, 0x009F,
        0x00A0, 0x0385, 0x0386, 0x00A3, 0x00A4, 0x00A5, 0x00A6, 0x00A7, 0x00A8, 0x00A9, 0x00AA, 0x00AB, 0x00AC, 0x00AD, 0x00AE, 0x2015,
        0x00B0, 0x00B1, 0x00B2, 0x00B3, 0x0384, 0x00B5, 0x00B6, 0x00B7, 0x0388, 0x0389, 0x038A, 0x00BB, 0x038C, 0x00BD, 0x038E, 0x038F,
    ];

    /**
     * Each character a run may hold, with the byte Windows-1253 gives it, built once.
     *
     * @var array<string, string>|null
     */
    private static ?array $bytes = null;

    /**
     * A run of {@see RUN} as the Greek it was, or as it stands when it cannot turn back, for
     * `preg_replace_callback()`.
     *
     * @param array<array-key, string> $match
     */
    public static function repairRun(array $match): string
    {
        return self::repaired($match[0]) ?? $match[0];
    }

    /**
     * Nothing for a run of {@see RUN} that cannot turn back, and the run as it stands otherwise,
     * for `preg_replace_callback()`.
     *
     * @param array<array-key, string> $match
     */
    public static function removeLostRun(array $match): string
    {
        return self::repaired($match[0]) === null ? '' : $match[0];
    }

    /**
     * The Greek a run was, or null when a character of it stands for no byte, or its bytes are
     * not Greek letters written as UTF-8.
     */
    public static function repaired(string $run): ?string
    {
        $bytes = self::byteOf();
        $text = '';
        foreach (mb_str_split($run) as $char) {
            if (!isset($bytes[$char])) {
                return null;
            }
            $text .= $bytes[$char];
        }

        return mb_check_encoding($text, 'UTF-8') && preg_match('/^[\x{0370}-\x{03FF}]+$/u', $text) === 1 ? $text : null;
    }

    /**
     * Each character a run may hold, with the byte Windows-1253 gives it.
     *
     * @return array<string, string>
     */
    private static function byteOf(): array
    {
        if (self::$bytes === null) {
            $bytes = ['Ξ' => "\xCE", 'Ο' => "\xCF"];
            foreach (self::BYTES_80_TO_BF as $i => $codePoint) {
                $bytes[(string) mb_chr($codePoint, 'UTF-8')] = chr(0x80 + $i);
            }
            self::$bytes = $bytes;
        }

        return self::$bytes;
    }
}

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

    /** The characters of Windows-1253 that a run may hold, by the byte each stands for, from 0x80. */
    private const string BYTES_80_TO_BF = "\u{20AC}\u{0081}\u{201A}\u{0192}\u{201E}\u{2026}\u{2020}\u{2021}\u{0088}\u{2030}\u{008A}\u{2039}\u{008C}\u{008D}\u{008E}\u{008F}"
        . "\u{0090}\u{2018}\u{2019}\u{201C}\u{201D}\u{2022}\u{2013}\u{2014}\u{0098}\u{2122}\u{009A}\u{203A}\u{009C}\u{009D}\u{009E}\u{009F}"
        . "\u{00A0}\u{0385}\u{0386}\u{00A3}\u{00A4}\u{00A5}\u{00A6}\u{00A7}\u{00A8}\u{00A9}\u{00AA}\u{00AB}\u{00AC}\u{00AD}\u{00AE}\u{2015}"
        . "\u{00B0}\u{00B1}\u{00B2}\u{00B3}\u{0384}\u{00B5}\u{00B6}\u{00B7}\u{0388}\u{0389}\u{038A}\u{00BB}\u{038C}\u{00BD}\u{038E}\u{038F}";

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
        static $bytes = null;
        if ($bytes === null) {
            $bytes = ['Ξ' => "\xCE", 'Ο' => "\xCF"];
            foreach (mb_str_split(self::BYTES_80_TO_BF) as $i => $char) {
                $bytes[$char] = chr(0x80 + $i);
            }
        }

        return $bytes;
    }
}

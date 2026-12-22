<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

/**
 * Writes the blocks of a subtitle track into the bytes `mkvextract tracks` writes for its codec, so a
 * track read by the index is the same file a read of the whole video gives.
 *
 * Each format follows mkvextract 92.0's own code: `xtr_hdmv_pgs.cpp` for PGS, and `xtr_srt_c` and
 * `xtr_ssa_c` in `xtr_textsubs.cpp` for SubRip, SSA, and ASS. A text file starts with the UTF-8 byte
 * order mark mkvextract writes, and every line ends as mkvextract ends it on Linux and macOS, where
 * its `puts()` turns a carriage return and line feed into a line feed. On Windows `puts()` turns every
 * line feed into a carriage return and line feed instead, which no byte comparison has checked, so a
 * text track on Windows is read from the whole file ({@see MatroskaSubtitleIndex}).
 *
 * {@see self::text()} and {@see self::ssa()} answer null where mkvextract's output would depend on
 * what they do not copy, such as two SSA lines of one ReadOrder, which mkvextract's unstable sort
 * puts in an order no other code can promise.
 */
final class MkvExtractFormat
{
    public const string PGS = 'S_HDMV/PGS';

    /** The codecs mkvextract writes as SubRip. */
    public const array SRT_CODECS = ['S_TEXT/UTF8', 'S_TEXT/ASCII'];

    /** The codecs mkvextract writes as SSA or ASS. `S_TEXT/SSA` alone gets the SSA Format line by default. */
    public const array SSA_CODECS = ['S_TEXT/SSA', 'S_TEXT/ASS', 'S_SSA', 'S_ASS'];

    private const string SSA = 'S_TEXT/SSA';

    private const string BOM = "\xEF\xBB\xBF";

    /** Whether the index read takes a track of this codec. */
    public static function takes(string $codecId): bool
    {
        return $codecId === self::PGS || self::isText($codecId);
    }

    /** Whether the codec is one of the text codecs, whose blocks must be UTF-8 text. */
    public static function isText(string $codecId): bool
    {
        return in_array($codecId, self::SRT_CODECS, true) || in_array($codecId, self::SSA_CODECS, true);
    }

    /**
     * The file for the track, null when it cannot be written as mkvextract writes it.
     *
     * @param list<MatroskaSubtitleFrame> $frames
     */
    public static function write(MatroskaSubtitleTrack $track, array $frames): ?string
    {
        return match (true) {
            $track->codecId === self::PGS => self::pgs($frames),
            in_array($track->codecId, self::SRT_CODECS, true) => self::srt($frames),
            in_array($track->codecId, self::SSA_CODECS, true) => self::ssa($track->codecId, $track->codecPrivate, $frames),
            default => null,
        };
    }

    /**
     * Each segment of each block behind a ten-byte header: "PG", the time in 90 kHz ticks cut to 32
     * bits, and a decoding time of 0.
     *
     * @param list<MatroskaSubtitleFrame> $frames
     */
    public static function pgs(array $frames): string
    {
        $out = '';
        foreach ($frames as $frame) {
            $header = 'PG' . pack('N', intdiv($frame->timestampNs * 9, 100000) & 0xFFFFFFFF) . "\0\0\0\0";
            $size = strlen($frame->data);
            $offset = 0;
            while ($offset + 3 <= $size) {
                $length = min(((ord($frame->data[$offset + 1]) << 8) | ord($frame->data[$offset + 2])) + 3, $size - $offset);
                $out .= $header . substr($frame->data, $offset, $length);
                $offset += $length;
            }
        }

        return $out;
    }

    /**
     * A numbered entry for each block. A block without a duration lasts until the next block starts,
     * and the last such block is left out, as mkvextract leaves it out.
     *
     * @param list<MatroskaSubtitleFrame> $frames
     */
    public static function srt(array $frames): string
    {
        $out = self::BOM;
        $number = 0;
        $pending = null;
        foreach ($frames as $frame) {
            if ($pending !== null && $pending['text'] !== '') {
                $out .= self::srtEntry(++$number, $pending['timestamp'], abs($frame->timestampNs - $pending['timestamp']), $pending['text']);
                $pending = null;
            }
            $pending = ['timestamp' => $frame->timestampNs, 'duration' => $frame->durationNs, 'text' => str_replace("\r", '', $frame->data)];
            if ($pending['duration'] !== 0 && $pending['text'] !== '') {
                $out .= self::srtEntry(++$number, $pending['timestamp'], $pending['duration'], $pending['text']);
                $pending = null;
            }
        }

        return $out;
    }

    private static function srtEntry(int $number, int $timestampNs, int $durationNs, string $text): string
    {
        return self::puts($number . "\n" . self::srtTime(intdiv($timestampNs, 1000000)) . ' --> '
            . self::srtTime(intdiv($timestampNs + $durationNs, 1000000)) . "\n" . $text . "\n\n");
    }

    private static function srtTime(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }

    /**
     * The CodecPrivate with its Events Format line, then one Dialogue line for each block in the
     * order of its ReadOrder, then whatever sections the CodecPrivate holds after its Events.
     *
     * @param list<MatroskaSubtitleFrame> $frames
     */
    public static function ssa(string $codecId, string $codecPrivate, array $frames): ?string
    {
        if (str_starts_with($codecPrivate, self::BOM)) {
            $codecPrivate = substr($codecPrivate, 3);
        }
        $nul = strpos($codecPrivate, "\0");
        $header = $nul === false ? $codecPrivate : substr($codecPrivate, 0, $nul);
        $events = strpos($header, '[Events]');
        if ($events === false || !str_contains(substr($header, $events), 'Format:')) {
            $header .= $codecId === self::SSA
                ? "\n[Events]\nFormat: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
                : "\n[Events]\nFormat: Layer, Start, End, Style, Actor, MarginL, MarginR, MarginV, Effect, Text\n";
        }
        $header = rtrim($header, " \t\r\n\0") . "\n";
        $events = (int) strpos($header, '[Events]');
        $formatAt = (int) strpos($header, 'Format:', $events);
        $lineEnd = (int) strpos($header, "\n", $formatAt);
        $formatLine = strtolower(substr($header, $formatAt + 7, $lineEnd - $formatAt - 7));
        if (!str_contains($formatLine, 'text')) {
            if ($formatLine === '') {
                return null;
            }
            if (str_ends_with($formatLine, "\r")) {
                $formatLine = substr($formatLine, 0, -1);
                $lineEnd--;
            }
            $formatLine .= ',text';
            $header = substr($header, 0, $lineEnd) . ', Text' . substr($header, $lineEnd);
        }
        $format = array_map(static fn(string $field): string => trim($field, " \t\r\n\0"), self::split($formatLine, PHP_INT_MAX));
        $fieldCount = 1;
        foreach ($format as $field) {
            if ($field !== 'start' && $field !== 'end') {
                $fieldCount++;
            }
        }
        $afterEvents = strpos($header, "\n[", (int) strpos($header, '[Events]'));
        $postEvents = '';
        if ($afterEvents !== false) {
            $postEvents = substr($header, $afterEvents);
            $header = substr($header, 0, $afterEvents + 1);
        }

        $lines = [];
        foreach ($frames as $frame) {
            $line = self::ssaLine($frame, $format, $fieldCount);
            if ($line === null) {
                continue;
            }
            if (isset($lines[$line['order']])) {
                return null;
            }
            $lines[$line['order']] = $line['text'];
        }
        ksort($lines, SORT_NUMERIC);

        $out = self::BOM . self::puts($header);
        foreach ($lines as $line) {
            $out .= self::puts($line);
        }

        return $out . ($postEvents === '' ? '' : self::puts($postEvents));
    }

    /**
     * One Dialogue line and its ReadOrder, null for a block whose ReadOrder is no whole number,
     * which mkvextract leaves out with a warning.
     *
     * @param list<string> $format
     * @return array{order: int, text: string}|null
     */
    private static function ssaLine(MatroskaSubtitleFrame $frame, array $format, int $fieldCount): ?array
    {
        $start = intdiv($frame->timestampNs, 1000000);
        $end = $start + intdiv($frame->durationNs, 1000000);
        $fields = self::split($frame->data, $fieldCount);
        while (count($fields) < $fieldCount) {
            $fields[] = '';
        }
        if (preg_match('/^[+-]?\d+$/', $fields[0]) !== 1 || (int) $fields[0] > 2147483647 || (int) $fields[0] < -2147483648 || strlen(ltrim($fields[0], '+-0')) > 10) {
            return null;
        }
        $line = 'Dialogue: ';
        $index = 1;
        foreach ($format as $i => $name) {
            if ($i > 0) {
                $line .= ',';
            }
            if ($name === 'marked') {
                $line .= 'Marked=' . ($index < $fieldCount && $fields[$index] !== '' ? $fields[$index] : '0');
                $index++;
            } elseif ($name === 'start') {
                $line .= self::ssaTime($start);
            } elseif ($name === 'end') {
                $line .= self::ssaTime($end);
            } elseif ($index < $fieldCount) {
                $line .= $fields[$index++];
            }
        }

        return ['order' => (int) $fields[0], 'text' => $line . "\n"];
    }

    private static function ssaTime(int $ms): string
    {
        return sprintf('%d:%02d:%02d.%02d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, intdiv($ms % 1000, 10));
    }

    /**
     * Splits at each comma into at most `$max` parts, the last one holding the rest, as mkvtoolnix's
     * `split()` does: an empty text is one empty part, and a text that ends at a comma ends with one.
     *
     * @return list<string>
     */
    private static function split(string $text, int $max): array
    {
        if ($text === '') {
            return [''];
        }
        $parts = [];
        $consumed = 0;
        $position = strpos($text, ',');
        while ($position !== false && count($parts) + 1 < $max) {
            $parts[] = substr($text, $consumed, $position - $consumed);
            $consumed = $position + 1;
            $position = strpos($text, ',', $consumed);
        }
        $parts[] = substr($text, $consumed);

        return $parts;
    }

    /** What mkvextract's `puts()` writes of a text on Linux and macOS: a carriage return before a line feed is dropped. */
    private static function puts(string $text): string
    {
        return str_replace("\r\n", "\n", $text);
    }
}

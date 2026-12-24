<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

/**
 * Image-based subtitle tracks made of own pictures, byte for byte as a disc or a broadcast carries them, for
 * the tests that read a track rather than one of its packets.
 *
 * A picture is rows of pixel values: 0 is clear, 1 the color of the letters, 2 that of their edge, and 3 a
 * second color of letters.
 */
final class PictureTrackBytes
{
    /** The colors of the values 1, 2, and 3 as red, green, and blue: white, black, and yellow. */
    private const array COLORS = [1 => [255, 255, 255], 2 => [0, 0, 0], 3 => [255, 255, 0]];

    /**
     * Lines of upright strokes with an edge around each, which stand for lines of text: `[5, 3]` is a line of
     * five strokes over one of three.
     *
     * @param non-empty-list<int> $strokes
     * @param array<int, int> $values The value of the letters of a line that are not in the first color.
     * @return list<list<int>>
     */
    public static function lines(array $strokes, array $values = [], int $height = 12): array
    {
        $width = 6 * max($strokes);
        $rows = [];
        foreach ($strokes as $line => $count) {
            for ($y = 0; $y < $height + 4; $y++) {
                $row = array_fill(0, $width, 0);
                for ($stroke = 0; $stroke < $count && $y < $height + 2; $stroke++) {
                    $isEdge = $y === 0 || $y === $height + 1;
                    foreach ([2, $isEdge ? 2 : 1, $isEdge ? 2 : 1, 2] as $x => $value) {
                        $row[6 * $stroke + $x] = $value === 1 ? $values[$line] ?? 1 : $value;
                    }
                }
                $rows[] = array_values($row);
            }
        }

        return $rows;
    }

    /**
     * A PGS stream that shows each picture from its start to its end. With `$perEpoch` above 1 only every
     * so many-th display set sends everything again, and the others go on with its colors.
     *
     * @param list<array{0: int, 1: int, 2: list<list<int>>}> $cues Start and end in milliseconds, and the picture.
     */
    public static function pgs(array $cues, int $perEpoch = 1): string
    {
        $out = '';
        foreach ($cues as $index => [$start, $end, $rows]) {
            $starts = $index % $perEpoch === 0;
            [$height, $width] = [count($rows), count($rows[0])];
            $out .= self::pgsSegment(0x16, $start, pack('nnCnCCCC', 1920, 1080, 0x10, 1, $starts ? 0x80 : 0, 0, 0, 1) . pack('nCCnn', 1, 0, 0, 100, 900));
            if ($starts) {
                $palette = "\0\0";
                foreach (self::COLORS as $value => [$red, $green, $blue]) {
                    $y = 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
                    $palette .= pack('CCCCC', $value, (int) round(16 + $y * 219 / 255), (int) round(128 + ($red - $y) / 1.5748 * 224 / 255), (int) round(128 + ($blue - $y) / 1.8556 * 224 / 255), 255);
                }
                $out .= self::pgsSegment(0x14, $start, $palette);
            }
            $code = '';
            foreach ($rows as $row) {
                foreach ($row as $value) {
                    $code .= $value === 0 ? "\0\1" : chr($value & 0xFF);
                }
                $code .= "\0\0";
            }
            $data = pack('nn', $width, $height) . $code;
            $out .= self::pgsSegment(0x15, $start, pack('nCC', 1, 0, 0xC0) . substr(pack('N', strlen($data)), 1) . $data) . self::pgsSegment(0x80, $start, '');
            $out .= self::pgsSegment(0x16, $end, pack('nnCnCCCC', 1920, 1080, 0x10, 2, 0, 0, 0, 0)) . self::pgsSegment(0x80, $end, '');
        }

        return $out;
    }

    /**
     * The `.idx` and the `.sub` file of a VobSub track.
     *
     * @param list<array{0: int, 1: int, 2: list<list<int>>}> $cues
     * @return array{0: string, 1: string}
     */
    public static function vobSub(array $cues): array
    {
        $hex = implode(', ', [...array_map(static fn(array $color): string => sprintf('%02x%02x%02x', ...$color), [[0, 0, 0], ...self::COLORS]), ...array_fill(0, 12, '808080')]);
        $idx = "# VobSub index file, v7\nsize: 720x480\npalette: " . $hex . "\nid: en, index: 0\n";
        $sub = '';
        foreach ($cues as [$start, $end, $rows]) {
            $idx .= sprintf("timestamp: %02d:%02d:%02d:%03d, filepos: %09x\n", intdiv($start, 3_600_000), intdiv($start, 60_000) % 60, intdiv($start, 1000) % 60, $start % 1000, strlen($sub));
            $fields = ['', ''];
            foreach ($rows as $y => $row) {
                $fields[$y % 2] .= self::vobSubLine($row);
            }
            [$right, $bottom] = [count($rows[0]) - 1, count($rows) - 1];
            $second = 4 + strlen($fields[0]);
            $control = $second + strlen($fields[1]);
            $commands = "\x03\x32\x10\x04\xFF\xF0\x05" . pack('CCCCCC', 0, $right >> 8, $right & 0xFF, 0, $bottom >> 8, $bottom & 0xFF) . "\x06" . pack('nn', 4, $second) . "\x01\xFF";
            $stop = $control + 4 + strlen($commands);
            $body = implode('', $fields) . pack('nn', 0, $stop) . $commands . pack('nn', intdiv(($end - $start) * 90, 1024), $stop) . "\x02\xFF";
            $pes = "\x81\x80\x05\x21\x00\x01\x00\x01\x20" . pack('nn', 4 + strlen($body), $control) . $body;
            $sub .= "\0\0\1\xBA\x44\x00\x04\x00\x04\x01\x01\x89\xC3\xF8\0\0\1\xBD" . pack('n', strlen($pes)) . $pes;
        }

        return [$idx, $sub];
    }

    /**
     * A transport stream of one DVB subtitle track, as FFmpeg copies one out of a recording.
     *
     * @param list<array{0: int, 1: int, 2: list<list<int>>}> $cues
     */
    public static function dvb(array $cues): string
    {
        $out = self::tsPackets(0, "\0\x00\xB0\x0D\x00\x01\xC1\x00\x00\x00\x01\xF0\x00\0\0\0\0")
            . self::tsPackets(0x1000, "\0\x02\xB0\x1C\x00\x01\xC1\x00\x00\xE1\x00\xF0\x00\x06\xE1\x00\xF0\x0A\x59\x08eng\x10\x00\x01\x00\x01\0\0\0\0");
        foreach ($cues as [$start, $end, $rows]) {
            $fields = ['', ''];
            foreach ($rows as $y => $row) {
                $bits = '';
                foreach ($row as $value) {
                    $bits .= $value === 0 ? '0001' : sprintf('%02b', $value);
                }
                $bits .= '000000';
                $fields[$y % 2] .= "\x10" . implode('', array_map(static fn(string $byte): string => chr((int) bindec(str_pad($byte, 8, '0')) & 0xFF), str_split($bits, 8))) . "\xF0";
            }
            $table = "\0\0";
            foreach (self::COLORS as $value => [$red, $green, $blue]) {
                $y = 0.299 * $red + 0.587 * $green + 0.114 * $blue;
                $table .= pack('CCCCCC', $value, 0x81, max(1, (int) round(16 + $y * 219 / 255)), (int) round(128 + ($red - $y) / 1.402 * 224 / 255), (int) round(128 + ($blue - $y) / 1.772 * 224 / 255), 0);
            }
            $out .= self::tsSet($start, self::dvbSegment(0x10, "\x0A\x04\x01\0\0\x32\0\x64")
                . self::dvbSegment(0x11, "\x01\0" . pack('nn', count($rows[0]), count($rows)) . "\x04\0\0\0\0\x01\0\0\0\0")
                . self::dvbSegment(0x12, $table)
                . self::dvbSegment(0x13, "\0\x01\0" . pack('nn', strlen($fields[0]), strlen($fields[1])) . $fields[0] . $fields[1])
                . self::dvbSegment(0x80, ''));
            $out .= self::tsSet($end, self::dvbSegment(0x10, "\x0A\0") . self::dvbSegment(0x80, ''));
        }

        return $out;
    }

    private static function pgsSegment(int $type, int $ms, string $body): string
    {
        return 'PG' . pack('NNCn', $ms * 90, 0, $type, strlen($body)) . $body;
    }

    /** @param list<int> $row */
    private static function vobSubLine(array $row): string
    {
        $digits = '';
        for ($x = 0; $x < count($row); $x += $run) {
            for ($run = 1; $x + $run < count($row) && $row[$x + $run] === $row[$x] && $run < 63; $run++);
            $digits .= str_pad(dechex(($run << 2) | $row[$x]), $run < 4 ? 1 : ($run < 16 ? 2 : 3), '0', STR_PAD_LEFT);
        }

        return (string) hex2bin(strlen($digits) % 2 === 0 ? $digits : $digits . '0');
    }

    private static function dvbSegment(int $type, string $body): string
    {
        return "\x0F" . chr($type & 0xFF) . "\0\1" . pack('n', strlen($body)) . $body;
    }

    private static function tsSet(int $ms, string $segments): string
    {
        $pts = $ms * 90;
        $data = "\x20\0" . $segments . "\xFF";
        $time = pack('CCCCC', 0x21 | (($pts >> 29) & 0x0E), ($pts >> 22) & 0xFF, (($pts >> 14) & 0xFE) | 1, ($pts >> 7) & 0xFF, (($pts << 1) & 0xFE) | 1);

        return self::tsPackets(0x100, "\0\0\1\xBD" . pack('n', strlen($data) + 8) . "\x81\x80\x05" . $time . $data);
    }

    private static function tsPackets(int $pid, string $payload): string
    {
        $out = '';
        foreach (str_split($payload, 184) as $index => $chunk) {
            $head = "\x47" . chr((($index === 0 ? 0x40 : 0) | ($pid >> 8)) & 0xFF) . chr($pid & 0xFF);
            $stuffing = 183 - strlen($chunk);
            $out .= match (true) {
                $stuffing < 0 => $head . "\x10" . $chunk,
                $stuffing === 0 => $head . "\x30\0" . $chunk,
                default => $head . "\x30" . chr($stuffing & 0xFF) . "\0" . str_repeat("\xFF", $stuffing - 1) . $chunk,
            };
        }

        return $out;
    }
}

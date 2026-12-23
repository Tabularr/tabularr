<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

/**
 * The bytes of a small DVD title set for a test: the packs of a VOB file, and the IFO file that
 * describes it, each laid out as dvdauthor writes them.
 */
final class DvdFiles
{
    /** A palette whose first color is bright yellow, its second near black, and its third near white, as brightness, red, and blue differences. */
    public const array PALETTE = [[201, 140, 51], [30, 128, 128], [222, 128, 128]];

    /** A navigation pack that opens a unit of video at this sector of the title set, from `$start` to `$end` in 90,000ths of a second. */
    public static function navigation(int $sector, int $start, int $end): string
    {
        $pack = str_pad(self::packHeader() . "\0\0\1\xBB\0\x12", 0x26, "\0") . "\0\0\1\xBF\x03\xD4\0" . pack('N', $sector);

        return str_pad(str_pad($pack, 0x39, "\0") . pack('NN', $start, $end), 2048, "\0");
    }

    /** A pack of a subtitle, whose picture starts in it at `$at` in 90,000ths of a second, or goes on from the pack before when null. */
    public static function subtitle(int $substream, ?int $at, string $data): string
    {
        $time = $at === null ? '' : pack('C5', 0x21 | (($at >> 29) & 0x0E), ($at >> 22) & 0xFF, (($at >> 14) & 0xFE) | 1, ($at >> 7) & 0xFF, (($at << 1) & 0xFE) | 1);
        $body = "\x81" . ($at === null ? "\0" : "\x80") . pack('C', strlen($time)) . $time . pack('C', $substream) . $data;

        return str_pad(self::packHeader() . "\0\0\1\xBD" . pack('n', strlen($body)) . $body, 2048, "\0");
    }

    /** A pack of video, which the subtitle reader steps over. */
    public static function video(): string
    {
        return str_pad(self::packHeader() . "\0\0\1\xE0", 2048, "\0");
    }

    /**
     * An IFO file.
     *
     * @param list<string> $languages the two-letter code of each subtitle of the title set
     * @param list<array{palette?: list<array{int, int, int}>, streams: array<int, list<int>>, cells: list<array{int, int}>}> $chains
     *     each program chain: its colors, the four substream numbers of each subtitle it plays, for a
     *     4:3, a wide, a letterbox, and a pan and scan screen, and the first and last sector of each cell
     * @param list<int> $units the sector of each unit of video
     * @param int $video the first byte of the video's description, a wide PAL video that may be shown in letterbox by default
     */
    public static function ifo(array $languages, array $chains, array $units, int $video = 0x5E): string
    {
        $header = str_pad('DVDVIDEO-VTS', 2048, "\0");
        $header = substr_replace($header, pack('N', 1), 0xCC, 4);
        $header = substr_replace($header, pack('C', $video), 0x200, 1);
        $header = substr_replace($header, pack('n', count($languages)), 0x254, 2);
        foreach ($languages as $i => $language) {
            $header = substr_replace($header, "\x01\0" . str_pad($language, 2, "\0") . "\0\0", 0x256 + 6 * $i, 6);
        }
        $table = pack('nnN', count($chains), 0, 0);
        $bodies = '';
        $offset = 8 + 8 * count($chains);
        foreach ($chains as $chain) {
            $table .= pack('NN', 0x81000000, $offset + strlen($bodies));
            $body = str_pad("\0\0\1" . pack('C', count($chain['cells'])), 0xEC, "\0");
            foreach ($chain['streams'] as $subtitle => $numbers) {
                $body = substr_replace($body, pack('C4', 0x80 | $numbers[0], $numbers[1], $numbers[2], $numbers[3]), 0x1C + 4 * $subtitle, 4);
            }
            foreach (array_pad($chain['palette'] ?? self::PALETTE, 16, [16, 128, 128]) as $i => [$y, $cr, $cb]) {
                $body = substr_replace($body, pack('C4', 0, $y, $cr, $cb), 0xA4 + 4 * $i, 4);
            }
            $body = substr_replace($body, pack('n', 0xEC), 0xE8, 2);
            foreach ($chain['cells'] as [$first, $last]) {
                $body .= pack('N6', 0, 0, $first, 0, 0, $last);
            }
            $bodies .= $body;
        }
        $table = $table . $bodies;
        $table = str_pad($table, 2048 * (intdiv(strlen($table) - 1, 2048) + 1), "\0");
        $header = substr_replace($header, pack('N', 1 + intdiv(strlen($table), 2048)), 0xE4, 4);

        return $header . $table . pack('N', 4 * count($units) + 3) . pack('N*', ...$units);
    }

    private static function packHeader(): string
    {
        return "\0\0\1\xBA\x44\0\4\0\4\1\1\x89\xC3\xF8";
    }
}

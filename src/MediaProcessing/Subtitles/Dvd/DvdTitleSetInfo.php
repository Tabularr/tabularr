<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Dvd;

/**
 * What a DVD title set's IFO file, such as `VTS_01_0.IFO`, says of the subtitles of its VOB files.
 *
 * The file's first sector lists the languages of the title set's subtitles in the order a player
 * offers them. Each program chain, the DVD's word for a title or a part of one, then gives the 16
 * colors its subtitles are drawn with, which substream of the VOB files each subtitle of that list
 * is, and the sectors of the VOB files it plays. A map lists the sector of every unit of video, so
 * a VOB file from another disc is told apart by it.
 *
 * The file comes from a person's disk and may be damaged or made to do harm, so it is only ever
 * read, every offset it gives is checked against its size before it is followed, and the number of
 * cells read is limited. A chain that points outside the file is left out.
 */
final readonly class DvdTitleSetInfo
{
    /** The largest IFO file read. A disc's own is under 1 MB. */
    public const int LARGEST_FILE = 8 * 1024 * 1024;

    private const int SECTOR = 2048;

    /** The bytes of the first sector up to the end of its list of 32 subtitles. */
    private const int HEADER_BYTES = 0x256 + 32 * 6;

    /** The bytes of a program chain up to the end of its table of offsets. */
    private const int CHAIN_BYTES = 0xEC;

    /** The bytes one cell takes in a chain's list of the cells it plays. */
    private const int CELL_BYTES = 24;

    /** The most cells read of one file, which no disc comes near, so chains that share one list many times over end the read. */
    private const int MOST_CELLS = 200_000;

    /** The codes older discs hold for Hebrew, Indonesian, and Yiddish. */
    private const array OLD_CODES = ['iw' => 'he', 'in' => 'id', 'ji' => 'yi'];

    private function __construct(private string $ifo) {}

    /** The IFO file of these bytes, or null when they are not one of a title set. */
    public static function of(string $ifo): ?self
    {
        return str_starts_with($ifo, 'DVDVIDEO-VTS') && strlen($ifo) >= self::HEADER_BYTES && strlen($ifo) <= self::LARGEST_FILE ? new self($ifo) : null;
    }

    /** Whether a unit of the title set's video starts at this sector of its VOB files, from the file's own sorted map. */
    public function hasUnitAt(int $sector): bool
    {
        $map = $this->long(0xE4) * self::SECTOR;
        if ($map === 0 || $map + 4 > strlen($this->ifo)) {
            return false;
        }
        $low = 0;
        $high = min(intdiv($this->long($map) - 3, 4), intdiv(strlen($this->ifo) - $map - 4, 4)) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            $at = $this->long($map + 4 + 4 * $middle);
            if ($at === $sector) {
                return true;
            }
            if ($at < $sector) {
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return false;
    }

    /**
     * The subtitles a player shows from the sectors `$first` to `$last` of the title set's VOB
     * files, by their substream number. Where several chains play those sectors, such as an episode
     * and a chain that plays every episode, a subtitle takes the colors of the chain that plays the
     * most of them, because a VobSub track holds one set of colors.
     *
     * @return array<int, DvdSubtitleStream>
     */
    public function subtitlesOf(int $first, int $last): array
    {
        $chains = $this->chainsPlaying($first, $last);
        arsort($chains);
        $height = ((ord($this->ifo[0x200]) >> 4) & 0x03) === 1 ? 576 : 480;
        $streams = [];
        foreach (array_keys($chains) as $chain) {
            $palette = $this->palette($chain);
            // A chain with one color for everything has none set, and its pictures cannot be read.
            if (count(array_unique($palette)) === 1) {
                continue;
            }
            foreach ($this->substreams($chain) as $substream => $subtitle) {
                $streams[$substream] ??= new DvdSubtitleStream($substream, $this->language($subtitle), $palette, $height);
            }
        }
        ksort($streams);

        return $streams;
    }

    /**
     * How many of the sectors each program chain plays, by the chain's place in the file, for the
     * chains that play any of them.
     *
     * @return array<int, int>
     */
    private function chainsPlaying(int $first, int $last): array
    {
        $size = strlen($this->ifo);
        $table = $this->long(0xCC) * self::SECTOR;
        if ($table === 0 || $table + 8 > $size) {
            return [];
        }
        $playing = [];
        $seen = [];
        $cells = 0;
        $count = min($this->word($table), intdiv($size - $table - 8, 8));
        for ($i = 0; $i < $count; $i++) {
            $chain = $table + $this->long($table + 8 + 8 * $i + 4);
            if (isset($seen[$chain]) || $chain + self::CHAIN_BYTES > $size) {
                continue;
            }
            $seen[$chain] = true;
            $list = $chain + $this->word($chain + 0xE8);
            $held = ord($this->ifo[$chain + 3]);
            $cells += $held;
            if ($list === $chain || $list + $held * self::CELL_BYTES > $size) {
                continue;
            }
            if ($cells > self::MOST_CELLS) {
                return [];
            }
            $sectors = 0;
            for ($cell = $list; $cell < $list + $held * self::CELL_BYTES; $cell += self::CELL_BYTES) {
                $sectors += max(0, min($last, $this->long($cell + 20)) - max($first, $this->long($cell + 8)) + 1);
            }
            if ($sectors > 0) {
                $playing[$chain] = $sectors;
            }
        }

        return $playing;
    }

    /**
     * Which subtitle of the title set each substream is in a chain, by substream number. A chain
     * names a substream for each shape of screen, so a wide video may hold a wide and a letterbox
     * form of one subtitle, and the wide form is taken first, because a subtitle with no letterbox
     * form of its own names the first substream there.
     *
     * @return array<int, int>
     */
    private function substreams(int $chain): array
    {
        $video = ord($this->ifo[0x200]);
        $shapes = [0];
        if ((($video >> 2) & 0x03) === 3) {
            // 0 allows letterbox and pan and scan, 1 pan and scan alone, and 2 letterbox alone.
            $shapes = match ($video & 0x03) {
                0 => [1, 2, 3],
                1 => [1, 3],
                2 => [1, 2],
                default => [1],
            };
        }
        $found = [];
        foreach ($shapes as $shape) {
            for ($subtitle = 0; $subtitle < 32; $subtitle++) {
                $control = $chain + 0x1C + 4 * $subtitle;
                if ((ord($this->ifo[$control]) & 0x80) !== 0) {
                    $found[0x20 + (ord($this->ifo[$control + $shape]) & 0x1F)] ??= $subtitle;
                }
            }
        }

        return $found;
    }

    /** The language of a subtitle of the title set, or '' where the file names none. */
    private function language(int $subtitle): string
    {
        $attributes = 0x256 + 6 * $subtitle;
        $code = strtolower(substr($this->ifo, $attributes + 2, 2));
        if ($subtitle >= $this->word(0x254) || preg_match('/^[a-z]{2}$/', $code) !== 1 || $code === 'xx') {
            return '';
        }

        return self::OLD_CODES[$code] ?? $code;
    }

    /**
     * A chain's 16 colors as RGB. The file holds each as a zero byte, its brightness, its red
     * difference, and its blue difference, in the ranges of standard definition video.
     *
     * @return list<int>
     */
    private function palette(int $chain): array
    {
        $colors = [];
        for ($i = 0; $i < 16; $i++) {
            $at = $chain + 0xA4 + 4 * $i;
            $y = 1.164 * (ord($this->ifo[$at + 1]) - 16);
            $cr = ord($this->ifo[$at + 2]) - 128;
            $cb = ord($this->ifo[$at + 3]) - 128;
            $rgb = 0;
            foreach ([$y + 1.596 * $cr, $y - 0.813 * $cr - 0.391 * $cb, $y + 2.018 * $cb] as $part) {
                $rgb = ($rgb << 8) | max(0, min(255, (int) round($part)));
            }
            $colors[] = $rgb;
        }

        return $colors;
    }

    private function word(int $at): int
    {
        return (ord($this->ifo[$at]) << 8) | ord($this->ifo[$at + 1]);
    }

    private function long(int $at): int
    {
        return ($this->word($at) << 16) | $this->word($at + 2);
    }
}

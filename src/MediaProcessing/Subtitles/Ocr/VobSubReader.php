<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * Reads the cues of a DVD's VobSub subtitle track, as mkvextract writes it to an `.idx` file and
 * the `.sub` file beside it, and draws each one on black, as {@see PgsReader} draws a Blu-ray cue.
 *
 * The `.idx` file is text: the frame size, a palette of 16 colors as RGB, an optional delay, and a
 * `timestamp:` line for each cue with the byte in the `.sub` file where its packet starts. The
 * `.sub` file is an MPEG program stream whose private stream 1 packets carry each cue's subpicture
 * unit, split across packets when it is long. A unit holds a run-length coded picture of two bits
 * a pixel, its even and odd lines coded apart, and control sequences that say when the cue starts
 * and stops, where it is drawn, and which of the 16 colors and which of 16 opacities each of the
 * four pixel values takes.
 *
 * Every pixel is turned into gray with the same luminance weights as a PGS cue, times its opacity,
 * and the cue is cropped to what it shows, so Tesseract reads both kinds of picture the same way.
 *
 * Both files come from a person's video, which may be damaged, so the reader never draws more than
 * the index says: a line of the index whose time or file position has more digits than any video
 * needs is left out, and a unit drawn over more than the frame the index's `size:` line names is
 * no cue.
 */
final class VobSubReader
{
    /** A cue whose unit sets no stop shows until the next cue, but no longer than this. */
    private const int LONGEST_OPEN_CUE_MS = 5000;

    /** The frame of an index that names none, and the largest one names, which is larger than any disc's. */
    private const int LARGEST_FRAME = 4096;

    /** A time of the index: hours, minutes, seconds, and milliseconds, each with no more digits than a video needs. */
    private const string TIME = '(\d{1,4}):(\d{1,2}):(\d{1,2}):(\d{1,3})';

    /**
     * Every cue of the track, or why the track could not be read.
     *
     * @param string $idx The `.idx` file's text.
     * @param string $sub The `.sub` file's bytes.
     * @param null|CuePictures $pictures What each cue keeps of its picture, the gray one when it is null.
     * @return list<PictureCue>|string
     */
    public function read(string $idx, string $sub, ?CuePictures $pictures = null): array|string
    {
        $pictures ??= CuePictures::gray();
        $palette = self::palette($idx);
        if ($palette === null) {
            return 'its index file names no palette';
        }
        $entries = self::entries($idx);
        if ($entries === []) {
            return 'its index file lists no cue';
        }
        $frame = self::frame($idx);
        /** @var list<array{0: int, 1: ?int, 2: PictureCue}> $drawn start, stop if set, and picture */
        $drawn = [];
        foreach ($entries as [$time, $filePos]) {
            $unit = self::unit($sub, $filePos);
            if ($unit === null) {
                continue;
            }
            $cue = self::draw($unit, $time, $palette, $frame, $pictures->colors);
            if ($cue !== null) {
                $drawn[] = [$cue[0], $cue[1], $pictures->keep($cue[2]->drawnFrom($filePos, $filePos))];
            }
        }
        $cues = [];
        foreach ($drawn as $index => [$start, $stop, $picture]) {
            if ($stop === null) {
                $next = $drawn[$index + 1][0] ?? PHP_INT_MAX;
                $stop = min($next, $start + self::LONGEST_OPEN_CUE_MS);
            }
            $previous = $cues === [] ? null : $cues[array_key_last($cues)];
            if ($previous !== null && abs($previous->endMs - $start) < 50 && $previous->samePicture($picture)) {
                array_pop($cues);
                $start = $previous->startMs;
            }
            $cues[] = $picture->shownBetween($start, max($stop, $start + 1));
        }

        return $cues;
    }

    /**
     * The index with the lines of these cues alone, each named by the byte its picture starts at, so a page
     * that shows a few cues draws only those.
     *
     * @param array<int, true> $places
     */
    public static function indexOf(string $idx, array $places): string
    {
        return implode("\n", array_filter(
            preg_split('/\r?\n/', $idx) ?: [],
            static fn(string $line): bool => preg_match('/^timestamp:.*filepos:\s*([0-9a-f]{1,12})\b/i', $line, $match) !== 1 || isset($places[(int) hexdec($match[1])]),
        ));
    }

    /**
     * The 16 colors as gray, from the `palette:` line, or from `custom colors:` when it is on, which
     * gives the four pixel values their colors directly.
     *
     * @return array{colors: list<array{0: int, 1: int, 2: int, 3: int}>, custom: ?list<array{0: int, 1: int, 2: int, 3: int}>}|null
     */
    private static function palette(string $idx): ?array
    {
        if (preg_match('/^palette:\s*(.+)$/mi', $idx, $match) !== 1) {
            return null;
        }
        $colors = self::grays($match[1]);
        if (count($colors) < 16) {
            return null;
        }
        $custom = null;
        if (preg_match('/^custom colors:\s*ON\b.*?colors:\s*(.+)$/mi', $idx, $match) === 1) {
            $four = self::grays($match[1]);
            $custom = count($four) >= 4 ? array_slice($four, 0, 4) : null;
        }

        return ['colors' => $colors, 'custom' => $custom];
    }

    /**
     * The width and height of the video frame from the index's `size:` line, no larger than
     * {@see self::LARGEST_FRAME}, or that size when the index names none.
     *
     * @return array{0: int, 1: int}
     */
    private static function frame(string $idx): array
    {
        if (preg_match('/^size:\s*(\d{1,5})\s*x\s*(\d{1,5})\s*$/mi', $idx, $match) !== 1) {
            return [self::LARGEST_FRAME, self::LARGEST_FRAME];
        }

        return [min(self::LARGEST_FRAME, (int) $match[1]), min(self::LARGEST_FRAME, (int) $match[2])];
    }

    /**
     * Each RGB color of a comma-separated list as Leptonica's luminance, with its red, green, and blue.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int}>
     */
    private static function grays(string $list): array
    {
        $grays = [];
        foreach (explode(',', $list) as $hex) {
            $hex = trim($hex);
            if (preg_match('/^[0-9a-f]{6}$/i', $hex) !== 1) {
                break;
            }
            $rgb = (int) hexdec($hex);
            $grays[] = [(int) round(0.3 * ($rgb >> 16) + 0.5 * (($rgb >> 8) & 0xFF) + 0.2 * ($rgb & 0xFF)), $rgb >> 16, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
        }

        return $grays;
    }

    /**
     * Every cue's time in milliseconds, with the delay lines before it added, and the byte its
     * packet starts at.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function entries(string $idx): array
    {
        $entries = [];
        $delay = 0;
        foreach (preg_split('/\r?\n/', $idx) ?: [] as $line) {
            if (preg_match('/^delay:\s*(-?)' . self::TIME . '\s*$/i', $line, $match) === 1) {
                $ms = (((int) $match[2] * 60 + (int) $match[3]) * 60 + (int) $match[4]) * 1000 + (int) $match[5];
                $delay += $match[1] === '-' ? -$ms : $ms;
                continue;
            }
            if (preg_match('/^delay:\s*(-?\d{1,9})\s*$/i', $line, $match) === 1) {
                $delay += (int) $match[1];
                continue;
            }
            if (preg_match('/^timestamp:\s*(-)?' . self::TIME . ',\s*filepos:\s*([0-9a-f]{1,12})\b/i', $line, $match) === 1) {
                $ms = (((int) $match[2] * 60 + (int) $match[3]) * 60 + (int) $match[4]) * 1000 + (int) $match[5];
                $entries[] = [max(0, ($match[1] === '-' ? -$ms : $ms) + $delay), (int) hexdec($match[6])];
            }
        }

        return $entries;
    }

    /**
     * The subpicture unit whose first packet starts at `$pos`, put back together from the private
     * stream 1 packets that carry it, or null when the bytes there are not one.
     */
    private static function unit(string $sub, int $pos): ?string
    {
        $length = strlen($sub);
        $unit = '';
        $size = null;
        while ($pos + 6 <= $length && ($size === null || strlen($unit) < $size)) {
            if (substr($sub, $pos, 3) !== "\0\0\1") {
                return null;
            }
            $code = ord($sub[$pos + 3]);
            if ($code === 0xBA) {
                // A pack header: 14 bytes and its stuffing in MPEG-2, 12 bytes in MPEG-1.
                $pos += (ord($sub[$pos + 4]) & 0xC0) === 0x40 ? 14 + (ord($sub[$pos + 13] ?? "\0") & 0x07) : 12;
                continue;
            }
            $packetLength = (ord($sub[$pos + 4]) << 8) | ord($sub[$pos + 5]);
            $body = $pos + 6;
            $pos = $body + $packetLength;
            if ($code !== 0xBD) {
                continue;
            }
            if ($body + 3 > $length) {
                return null;
            }
            $start = $body + 3 + ord($sub[$body + 2]) + 1;
            $unit .= substr($sub, $start, $body + $packetLength - $start);
            if ($size === null && strlen($unit) >= 2) {
                $size = (ord($unit[0]) << 8) | ord($unit[1]);
            }
        }
        if ($size === null || $size < 4 || strlen($unit) < $size) {
            return null;
        }

        return substr($unit, 0, $size);
    }

    /**
     * The cue a unit shows, from its control sequences and its two coded fields, with its start,
     * its stop when the unit sets one, and its picture cropped to what shows, or null when it shows
     * nothing.
     *
     * @param array{colors: list<array{0: int, 1: int, 2: int, 3: int}>, custom: ?list<array{0: int, 1: int, 2: int, 3: int}>} $palette
     * @param array{0: int, 1: int} $frame The video frame's width and height, which the unit's area must fit in.
     * @return array{0: int, 1: ?int, 2: PictureCue}|null
     */
    private static function draw(string $unit, int $time, array $palette, array $frame, bool $keepsColors): ?array
    {
        $size = strlen($unit);
        $at = (ord($unit[2]) << 8) | ord($unit[3]);
        $start = null;
        $stop = null;
        $colors = [0, 0, 0, 0];
        $alphas = [0, 0, 0, 0];
        $area = null;
        $fields = null;
        $seen = [];
        while ($at + 4 <= $size && !isset($seen[$at])) {
            $seen[$at] = true;
            $date = intdiv(((ord($unit[$at]) << 8) | ord($unit[$at + 1])) * 1024, 90);
            $next = (ord($unit[$at + 2]) << 8) | ord($unit[$at + 3]);
            $pos = $at + 4;
            while ($pos < $size) {
                $command = ord($unit[$pos++]);
                if ($command === 0xFF) {
                    break;
                }
                if ($command === 0x00 || $command === 0x01) {
                    $start ??= $date;
                } elseif ($command === 0x02) {
                    $stop ??= $date;
                } elseif (($command === 0x03 || $command === 0x04) && $pos + 2 <= $size) {
                    $nibbles = [ord($unit[$pos + 1]) & 0x0F, ord($unit[$pos + 1]) >> 4, ord($unit[$pos]) & 0x0F, ord($unit[$pos]) >> 4];
                    if ($command === 0x03) {
                        $colors = $nibbles;
                    } else {
                        $alphas = $nibbles;
                    }
                    $pos += 2;
                } elseif ($command === 0x05 && $pos + 6 <= $size) {
                    $b = array_map(static fn(int $offset): int => ord($unit[$pos + $offset]), [0, 1, 2, 3, 4, 5]);
                    $area = [($b[0] << 4) | ($b[1] >> 4), (($b[1] & 0x0F) << 8) | $b[2], ($b[3] << 4) | ($b[4] >> 4), (($b[4] & 0x0F) << 8) | $b[5]];
                    $pos += 6;
                } elseif ($command === 0x06 && $pos + 4 <= $size) {
                    $fields = [(ord($unit[$pos]) << 8) | ord($unit[$pos + 1]), (ord($unit[$pos + 2]) << 8) | ord($unit[$pos + 3])];
                    $pos += 4;
                } elseif ($command === 0x07 && $pos + 2 <= $size) {
                    $pos += (ord($unit[$pos]) << 8) | ord($unit[$pos + 1]);
                } else {
                    break;
                }
            }
            if ($next === $at) {
                break;
            }
            $at = $next;
        }
        if ($area === null || $fields === null) {
            return null;
        }
        [$x1, $x2, $y1, $y2] = $area;
        $width = $x2 - $x1 + 1;
        $height = $y2 - $y1 + 1;
        if ($width <= 0 || $height <= 0 || $x2 >= $frame[0] || $y2 >= $frame[1]) {
            return null;
        }
        $even = self::field($unit, $fields[0], $width, intdiv($height + 1, 2));
        $odd = self::field($unit, $fields[1], $width, intdiv($height, 2));
        $indexes = '';
        for ($row = 0; $row < $height; $row++) {
            $indexes .= $row % 2 === 0 ? $even[intdiv($row, 2)] : $odd[intdiv($row, 2)];
        }
        $shown = [];
        for ($value = 0; $value < 4; $value++) {
            [$gray, $red, $green, $blue] = $palette['custom'][$value] ?? $palette['colors'][$colors[$value]] ?? [0, 0, 0, 0];
            $shown[$value] = [(int) round($gray * $alphas[$value] / 15), $alphas[$value] * 17, $red, $green, $blue];
        }
        [$all, $grayMap, $opaqueMap] = PictureCanvas::maps($shown);
        $picture = PictureCanvas::cue($time + ($start ?? 0), $time + ($start ?? 0), [[0, $y1, $width, $height, strtr($indexes, $all, $grayMap), strtr($indexes, $all, $opaqueMap)]], $keepsColors ? [[$indexes, $shown]] : null);
        if ($picture === null) {
            return null;
        }

        return [$time + ($start ?? 0), $stop === null ? null : $time + $stop, $picture];
    }

    /**
     * One field's lines as pixel values 0 to 3, a byte each, from its run-length code: a code of
     * one to four nibbles holds a run length and a value, a run of 0 fills the rest of the line,
     * and each line starts on a whole byte.
     *
     * @return list<string>
     */
    private static function field(string $unit, int $offset, int $width, int $lines): array
    {
        $nibble = $offset * 2;
        $end = strlen($unit) * 2;
        $read = static function () use ($unit, &$nibble, $end): int {
            if ($nibble >= $end) {
                return 0;
            }
            $byte = ord($unit[$nibble >> 1]);
            $value = ($nibble & 1) === 0 ? $byte >> 4 : $byte & 0x0F;
            $nibble++;

            return $value;
        };
        $rows = [];
        for ($line = 0; $line < $lines; $line++) {
            $row = '';
            $x = 0;
            while ($x < $width && $nibble < $end) {
                $code = $read();
                if ($code < 0x4) {
                    $code = ($code << 4) | $read();
                    if ($code < 0x10) {
                        $code = ($code << 4) | $read();
                        if ($code < 0x40) {
                            $code = ($code << 4) | $read();
                        }
                    }
                }
                $run = $code >> 2;
                if ($run === 0 || $x + $run > $width) {
                    $run = $width - $x;
                }
                $row .= str_repeat(chr($code & 0x03), $run);
                $x += $run;
            }
            if (($nibble & 1) === 1) {
                $nibble++;
            }
            $rows[] = str_pad($row, $width, "\0");
        }

        return $rows;
    }
}

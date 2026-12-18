<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * Reads the cues of a Blu-ray PGS subtitle stream, as mkvextract and FFmpeg write it to a `.sup`
 * file, and draws each one on black.
 *
 * The stream is a list of segments, each `PG`, a presentation time in 90 kHz ticks, a decoding
 * time, a type, and a size: a presentation segment names the objects a display set shows and where,
 * a palette segment gives colors as Y, Cr, Cb, and opacity, an object segment holds a run-length
 * coded picture split across segments, and an end segment closes the display set. A display set
 * that shows objects starts a cue, and the next display set ends it. One that only changes the
 * palette of what is shown, as a fade does, continues the cue, and a cue whose picture equals the
 * one before it and follows it at once joins it, so a cue counts once however a disc draws it.
 *
 * Every pixel is turned into gray with Leptonica's luminance weights, which Tesseract itself uses
 * on a color picture, times its opacity, and the cue is cropped to what it shows. The run-length
 * code is unpacked with `str_repeat` and the palette applied with `strtr`, so a film's cues read in
 * a few seconds of PHP.
 *
 * The bytes come from a person's file, which may be damaged, so the reader never draws more than
 * the stream says: an object larger than the video frame its presentation segment names is no
 * cue, an object takes no more code than its first segment names, and a line of an object never
 * grows past the object's width, however long the runs its code holds.
 */
final class PgsReader
{
    private const int PALETTE = 0x14;
    private const int OBJECT = 0x15;
    private const int PRESENTATION = 0x16;
    private const int END = 0x80;

    /** A cue with no later display set shows for this long, as a player shows it. */
    private const int LAST_CUE_MS = 3000;

    /** The largest frame a presentation segment may name, which is larger than any disc's. */
    private const int LARGEST_FRAME = 4096;

    /**
     * Every cue of the stream, or why the stream could not be read.
     *
     * @return list<PictureCue>|string
     */
    public function read(string $data): array|string
    {
        $length = strlen($data);
        $pos = 0;
        /** @var array<int, array<int, array{0: int, 1: int}>> $palettes gray and opacity by palette and index */
        $palettes = [];
        /** @var array<int, string> $objects each object's width, height, and run-length code */
        $objects = [];
        /** @var array<int, int> $objectLengths the bytes of width, height, and code each object's first segment names */
        $objectLengths = [];
        $presentation = null;
        $shown = null;
        $cues = [];
        while ($pos + 13 <= $length) {
            if (substr($data, $pos, 2) !== 'PG') {
                return 'it is not a PGS stream at byte ' . $pos;
            }
            $header = unpack('Npts/Ndts/Ctype/nsize', $data, $pos + 2);
            if ($header === false) {
                return 'its segment at byte ' . $pos . ' cannot be read';
            }
            $size = self::int($header['size']);
            $body = substr($data, $pos + 13, $size);
            $pos += 13 + $size;
            $type = self::int($header['type']);
            if ($type === self::PRESENTATION) {
                $presentation = self::presentation($body, intdiv(self::int($header['pts']), 90));
            } elseif ($type === self::PALETTE && strlen($body) >= 2) {
                $id = ord($body[0]);
                for ($at = 2; $at + 5 <= strlen($body); $at += 5) {
                    $palettes[$id][ord($body[$at])] = self::gray(ord($body[$at + 1]), ord($body[$at + 2]), ord($body[$at + 3]), ord($body[$at + 4]));
                }
            } elseif ($type === self::OBJECT && strlen($body) >= 4) {
                $id = (ord($body[0]) << 8) | ord($body[1]);
                if ((ord($body[3]) & 0x80) !== 0 && strlen($body) >= 7) {
                    $objectLengths[$id] = (ord($body[4]) << 16) | (ord($body[5]) << 8) | ord($body[6]);
                    $objects[$id] = substr($body, 7, $objectLengths[$id]);
                } elseif (isset($objects[$id], $objectLengths[$id])) {
                    // A segment after the first adds code only up to the length the first one named.
                    $objects[$id] .= substr($body, 4, max(0, $objectLengths[$id] - strlen($objects[$id])));
                }
            } elseif ($type === self::END && $presentation !== null) {
                [$time, $placed, $paletteId, $paletteOnly, $frame] = $presentation;
                $presentation = null;
                if ($placed !== [] && $paletteOnly && $shown !== null) {
                    continue;
                }
                if ($shown !== null) {
                    $cues[] = $shown->endingAt($time);
                    $shown = null;
                }
                if ($placed === []) {
                    continue;
                }
                $cue = self::draw($time, $placed, $objects, $palettes[$paletteId] ?? [], $frame);
                if ($cue === null) {
                    continue;
                }
                $previous = $cues === [] ? null : $cues[array_key_last($cues)];
                if ($previous !== null && abs($previous->endMs - $time) < 50 && $previous->samePicture($cue)) {
                    array_pop($cues);
                    $cue = $cue->shownBetween($previous->startMs, $time);
                }
                $shown = $cue;
            }
        }
        if ($shown !== null) {
            $cues[] = $shown->endingAt($shown->startMs + self::LAST_CUE_MS);
        }

        return $cues;
    }

    /**
     * The display set's time, its objects with where they go and their crop, its palette, whether
     * it only changes the palette of what is shown, and the width and height of the video frame.
     *
     * @return array{0: int, 1: list<array{0: int, 1: int, 2: int, 3: ?array{0: int, 1: int, 2: int, 3: int}}>, 2: int, 3: bool, 4: array{0: int, 1: int}}
     */
    private static function presentation(string $body, int $time): array
    {
        if (strlen($body) < 11) {
            return [$time, [], 0, false, [0, 0]];
        }
        $frame = [
            min(self::LARGEST_FRAME, (ord($body[0]) << 8) | ord($body[1])),
            min(self::LARGEST_FRAME, (ord($body[2]) << 8) | ord($body[3])),
        ];
        $paletteOnly = (ord($body[8]) & 0x80) !== 0;
        $paletteId = ord($body[9]);
        $count = ord($body[10]);
        $placed = [];
        $at = 11;
        for ($i = 0; $i < $count && $at + 8 <= strlen($body); $i++) {
            $id = (ord($body[$at]) << 8) | ord($body[$at + 1]);
            $cropped = (ord($body[$at + 3]) & 0x80) !== 0;
            $x = (ord($body[$at + 4]) << 8) | ord($body[$at + 5]);
            $y = (ord($body[$at + 6]) << 8) | ord($body[$at + 7]);
            $at += 8;
            $crop = null;
            if ($cropped && $at + 8 <= strlen($body)) {
                $crop = [
                    (ord($body[$at]) << 8) | ord($body[$at + 1]),
                    (ord($body[$at + 2]) << 8) | ord($body[$at + 3]),
                    (ord($body[$at + 4]) << 8) | ord($body[$at + 5]),
                    (ord($body[$at + 6]) << 8) | ord($body[$at + 7]),
                ];
                $at += 8;
            }
            $placed[] = [$id, $x, $y, $crop];
        }

        return [$time, $placed, $paletteId, $paletteOnly, $frame];
    }

    /**
     * The cue a display set shows, its objects placed on one canvas and cropped to what shows, or
     * null when it shows nothing. An object larger than the frame, or placed past it, is left out.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: ?array{0: int, 1: int, 2: int, 3: int}}> $placed
     * @param array<int, string> $objects
     * @param array<int, array{0: int, 1: int}> $palette
     * @param array{0: int, 1: int} $frame The video frame's width and height.
     */
    private static function draw(int $time, array $placed, array $objects, array $palette, array $frame): ?PictureCue
    {
        $all = '';
        $grayMap = '';
        $opaqueMap = '';
        for ($i = 0; $i < 256; $i++) {
            $all .= chr($i);
            $grayMap .= chr(max(0, min(255, $palette[$i][0] ?? 0)));
            $opaqueMap .= ($palette[$i][1] ?? 0) > 0 ? "\x01" : "\0";
        }
        $parts = [];
        foreach ($placed as [$id, $x, $y, $crop]) {
            $raw = $objects[$id] ?? '';
            if (strlen($raw) < 4) {
                continue;
            }
            $width = (ord($raw[0]) << 8) | ord($raw[1]);
            $height = (ord($raw[2]) << 8) | ord($raw[3]);
            if ($width === 0 || $height === 0 || $x + $width > $frame[0] || $y + $height > $frame[1]) {
                continue;
            }
            $indexes = self::indexes(substr($raw, 4), $width, $height);
            if ($crop !== null) {
                [$cx, $cy, $cw, $ch] = $crop;
                $cw = max(0, min($cw, $width - $cx));
                $ch = max(0, min($ch, $height - $cy));
                $cut = '';
                for ($row = $cy; $row < $cy + $ch; $row++) {
                    $cut .= substr($indexes, $row * $width + $cx, $cw);
                }
                [$indexes, $width, $height] = [$cut, $cw, $ch];
            }
            if ($width === 0 || $height === 0) {
                continue;
            }
            $parts[] = [$x, $y, $width, $height, strtr($indexes, $all, $grayMap), strtr($indexes, $all, $opaqueMap)];
        }
        if ($parts === []) {
            return null;
        }
        $left = min(array_map(static fn(array $part): int => $part[0], $parts));
        $top = min(array_map(static fn(array $part): int => $part[1], $parts));
        $right = max(array_map(static fn(array $part): int => $part[0] + $part[2], $parts));
        $bottom = max(array_map(static fn(array $part): int => $part[1] + $part[3], $parts));
        $canvasWidth = $right - $left;
        $grayRows = array_fill(0, $bottom - $top, str_repeat("\0", $canvasWidth));
        $opaqueRows = $grayRows;
        foreach ($parts as [$x, $y, $width, $height, $gray, $opaque]) {
            for ($row = 0; $row < $height; $row++) {
                $at = $y - $top + $row;
                $grayRows[$at] = substr_replace($grayRows[$at], substr($gray, $row * $width, $width), $x - $left, $width);
                $opaqueRows[$at] = substr_replace($opaqueRows[$at], substr($opaque, $row * $width, $width), $x - $left, $width);
            }
        }
        // Cropped to the pixels that show, as an outline counts though it is black.
        $first = null;
        $last = null;
        $minX = $canvasWidth;
        $maxX = 0;
        foreach ($opaqueRows as $row => $mask) {
            $start = strspn($mask, "\0");
            if ($start === $canvasWidth) {
                continue;
            }
            $first ??= $row;
            $last = $row;
            $minX = min($minX, $start);
            $maxX = max($maxX, strlen(rtrim($mask, "\0")));
        }
        if ($first === null || $last === null) {
            return null;
        }
        $gray = '';
        for ($row = $first; $row <= $last; $row++) {
            $gray .= substr($grayRows[$row], $minX, $maxX - $minX);
        }

        return new PictureCue($time, $time + self::LAST_CUE_MS, $maxX - $minX, $last - $first + 1, $gray, $top + $first);
    }

    /**
     * The palette index of every pixel of an object, `$width * $height` bytes, from its run-length
     * code: a byte that is not 0 is one pixel of that index, and a 0 starts a run, of index 0 or of
     * the index that follows, short or long as its flags say, or ends the line. Pixels past the
     * width before a line ends are dropped, so a line is never longer than the object.
     */
    private static function indexes(string $code, int $width, int $height): string
    {
        $out = '';
        $row = '';
        $y = 0;
        $at = 0;
        $length = strlen($code);
        while ($at < $length && $y < $height) {
            $byte = ord($code[$at++]);
            if ($byte !== 0) {
                if (strlen($row) < $width) {
                    $row .= chr($byte);
                }
                continue;
            }
            if ($at >= $length) {
                break;
            }
            $flags = ord($code[$at++]);
            if ($flags === 0) {
                $out .= str_pad(substr($row, 0, $width), $width, "\0");
                $row = '';
                $y++;
                continue;
            }
            $run = $flags & 0x3F;
            if (($flags & 0x40) !== 0 && $at < $length) {
                $run = ($run << 8) | ord($code[$at++]);
            }
            $index = "\0";
            if (($flags & 0x80) !== 0 && $at < $length) {
                $index = $code[$at++];
            }
            $row .= str_repeat($index, max(0, min($run, $width - strlen($row))));
        }
        for (; $y < $height; $y++) {
            $out .= str_pad(substr($row, 0, $width), $width, "\0");
            $row = '';
        }

        return $out;
    }

    /**
     * A palette entry as gray over black and its opacity: BT.709 studio-range Y, Cr, and Cb to
     * RGB, as Blu-ray writes them, then Leptonica's luminance, times the opacity.
     *
     * @return array{0: int, 1: int}
     */
    private static function gray(int $y, int $cr, int $cb, int $alpha): array
    {
        $luma = ($y - 16) * 255 / 219;
        $pb = ($cb - 128) * 255 / 224;
        $pr = ($cr - 128) * 255 / 224;
        $r = max(0.0, min(255.0, round($luma + 1.5748 * $pr)));
        $g = max(0.0, min(255.0, round($luma - 0.1873 * $pb - 0.4681 * $pr)));
        $b = max(0.0, min(255.0, round($luma + 1.8556 * $pb)));
        $gray = 0.3 * $r + 0.5 * $g + 0.2 * $b;

        return [(int) round($gray * $alpha / 255), $alpha];
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }
}

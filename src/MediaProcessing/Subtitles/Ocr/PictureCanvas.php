<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * Puts the parts of one cue's picture on one canvas and crops it to what shows, for the readers
 * whose cue is drawn from several pictures placed on the video frame: the objects of a Blu-ray
 * display set and the regions of a DVB page.
 *
 * Each part is already gray over black, with a mask of the pixels that show, because an outline
 * counts as part of the picture though it is black.
 */
final class PictureCanvas
{
    /**
     * The cue the parts show from `$startMs` to `$endMs`, or null when no pixel of them shows.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: string}> $parts Each part's
     *     left edge and top on the frame, its width and height, its gray bytes, and its mask, a
     *     byte that is not 0 for each pixel that shows.
     */
    public static function cue(int $startMs, int $endMs, array $parts): ?PictureCue
    {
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

        return new PictureCue($startMs, $endMs, $maxX - $minX, $last - $first + 1, $gray, $top + $first);
    }

    /**
     * The 256-byte tables `strtr` turns a picture of palette indexes with, into gray and into its
     * mask: every index from 0 to 255 in order, its gray, and 1 where it shows.
     *
     * @param array<int, array{0: int, 1: int}> $palette Gray and opacity by index. An index the
     *     palette leaves out is transparent.
     * @return array{0: string, 1: string, 2: string}
     */
    public static function maps(array $palette): array
    {
        $all = '';
        $grayMap = '';
        $opaqueMap = '';
        for ($i = 0; $i < 256; $i++) {
            $all .= chr($i);
            $grayMap .= chr(max(0, min(255, $palette[$i][0] ?? 0)));
            $opaqueMap .= ($palette[$i][1] ?? 0) > 0 ? "\x01" : "\0";
        }

        return [$all, $grayMap, $opaqueMap];
    }
}

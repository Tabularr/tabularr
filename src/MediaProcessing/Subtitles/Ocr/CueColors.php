<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * The colors of one cue's picture: a byte for each pixel that names its color, and the colors, each as
 * red, green, blue, and opacity from 0 to 255. Pixel 0 is clear, and color 1 is the first of the list.
 *
 * Tesseract reads the picture as gray over black, which cannot tell a black letter from a black edge, so
 * a page that shows the letters alone needs the colors, which {@see CueInk} reads.
 */
final readonly class CueColors
{
    /** The most colors a picture names, because a byte names a pixel's and 0 is a clear one. */
    private const int MOST = 255;

    private string $packed;

    /** @param list<array{0: int, 1: int, 2: int, 3: int}> $colors */
    public function __construct(string $pixels, public array $colors)
    {
        $this->packed = (string) gzcompress($pixels, 1);
    }

    public function pixels(): string
    {
        return (string) gzuncompress($this->packed);
    }

    /**
     * The pixels of a part of the picture with each index of its own palette changed for the number of its
     * color, adding the colors the list does not hold yet. A picture with more colors than a byte can name,
     * which only regions with different palettes give, takes the nearest color for each one too many.
     *
     * @param array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}> $palette Gray, opacity, red, green, and blue by index.
     * @param array<string, int> $numbers The number of each color named so far, by its four values.
     * @param list<array{0: int, 1: int, 2: int, 3: int}> $colors
     */
    public static function numbered(string $indexes, array $palette, array &$numbers, array &$colors): string
    {
        $from = '';
        $to = '';
        foreach (array_keys(count_chars($indexes, 1)) as $index) {
            [, $opacity, $red, $green, $blue] = $palette[$index] ?? [0, 0, 0, 0, 0];
            $number = 0;
            if ($opacity > 0) {
                $key = $red . '.' . $green . '.' . $blue . '.' . $opacity;
                if (!isset($numbers[$key])) {
                    if (count($colors) < self::MOST) {
                        $colors[] = [$red, $green, $blue, $opacity];
                        $numbers[$key] = count($colors);
                    } else {
                        $numbers[$key] = self::nearest([$red, $green, $blue, $opacity], $colors);
                    }
                }
                $number = $numbers[$key];
            }
            $from .= chr($index & 0xFF);
            $to .= chr($number & 0xFF);
        }

        return strtr($indexes, $from, $to);
    }

    /**
     * @param array{0: int, 1: int, 2: int, 3: int} $color
     * @param list<array{0: int, 1: int, 2: int, 3: int}> $colors
     */
    private static function nearest(array $color, array $colors): int
    {
        $best = 0;
        $least = PHP_INT_MAX;
        foreach ($colors as $index => $other) {
            $far = abs($color[0] - $other[0]) + abs($color[1] - $other[1]) + abs($color[2] - $other[2]) + abs($color[3] - $other[3]);
            if ($far < $least) {
                [$best, $least] = [$index, $far];
            }
        }

        return $best + 1;
    }
}

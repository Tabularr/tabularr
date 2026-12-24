<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * The letters of a cue's picture as plain ink: how much of each pixel is letter, from 0 to 255, with no
 * edge and no ground, so a page can paint its own text color through it in a light and in a dark theme.
 *
 * The rule reads the color table, because gray over black cannot tell a black letter from a black edge.
 * The edge is the color that touches what is clear most often, which is the outline of a letter or the box
 * behind it. Of the other colors that fill a real part of the picture the bright ones are the letters, or
 * the dark one where no other is there. The ink of a pixel is how far its color lies from the edge's toward
 * the letters'.
 *
 * A cue with letters in two colors has no ink, because the colors say who speaks, so a page shows its own
 * look. Two colors are two speakers when the letters of one do not touch those of the other. A shade
 * between a letter and its edge, which a DVD draws in a color of its own, touches its letter everywhere.
 */
final class CueInk
{
    /** The share of the shown pixels a color has to fill to be more than a shade of another. */
    private const float SOLID = 0.04;

    /** The color of a pixel that names none. */
    private const array CLEAR = [0, 0, 0, 0];

    /** How much brighter than the edge a color is that is a letter's, out of 255. */
    private const int BRIGHTER = 25;

    /** How far apart red, green, and blue lie in a color that is no gray, as a speaker's yellow is. */
    private const int TINTED = 40;

    /** How far apart two colors are that a person tells apart, added up over red, green, and blue. */
    private const int APART = 90;

    /** The share of a color's pixels that touch the letters where the color is only a shade of them. */
    private const float SHADE_TOUCHES = 0.3;

    /** The ink of each pixel, `width * height` bytes, or null for a cue that keeps its own look. */
    public static function of(PictureCue $cue): ?string
    {
        if ($cue->colors === null) {
            return null;
        }
        $pixels = $cue->colors->pixels();
        // The colors by their number, because pixel 0 is clear and color 1 the first of the list.
        $colors = array_combine(range(1, max(1, count($cue->colors->colors))), $cue->colors->colors ?: [[0, 0, 0, 0]]);
        $counts = count_chars($pixels, 1);
        unset($counts[0]);
        $shown = array_sum($counts);
        if ($shown === 0) {
            return null;
        }
        arsort($counts);
        $solid = array_keys(array_filter($counts, static fn(int $count): bool => $count > $shown * self::SOLID));
        if ($solid === []) {
            return null;
        }

        // Each row gets a clear column after it, so the pixels at its end touch what is clear and not the next row.
        $wide = $cue->width + 1;
        $padded = implode("\0", str_split($pixels, max(1, $cue->width))) . "\0";
        $mask = strtr($padded, implode('', array_map(static fn(int $value): string => chr($value & 0xFF), range(1, 255))), str_repeat("\xFF", 255));
        $inner = $mask & self::moved($mask, 1) & self::moved($mask, -1) & self::moved($mask, $wide) & self::moved($mask, -$wide);
        $border = count_chars($padded & ~$inner, 1);
        $edge = $solid[0];
        foreach ($solid as $color) {
            if (($border[$color] ?? 0) > ($border[$edge] ?? 0)) {
                $edge = $color;
            }
        }
        $rest = array_values(array_filter($solid, static fn(int $color): bool => $color !== $edge));
        $letters = self::letters($rest, $colors, $edge);
        $letter = $letters[0] ?? null;
        if ($letter === null) {
            return strtr($pixels, ...self::table($colors, static fn(array $color): int => $color[3]));
        }
        foreach (array_slice($letters, 1) as $other) {
            if (self::apart($colors[$other] ?? self::CLEAR, $colors[$letter] ?? self::CLEAR) > self::APART && self::touching($padded, $other, $letter, $wide) < self::SHADE_TOUCHES) {
                return null;
            }
        }

        $from = self::over($colors[$edge] ?? self::CLEAR);
        $to = self::over($colors[$letter] ?? self::CLEAR);
        $way = [$to[0] - $from[0], $to[1] - $from[1], $to[2] - $from[2]];
        $length = $way[0] ** 2 + $way[1] ** 2 + $way[2] ** 2 ?: 1.0;
        $isDark = self::brightness($colors[$edge] ?? self::CLEAR) > self::brightness($colors[$letter] ?? self::CLEAR);

        return strtr($pixels, ...self::table($colors, static function (array $color) use ($from, $way, $length, $isDark): int {
            // The clear rim of a light edge is as dark as a dark letter once it is laid over black.
            if ($isDark && $color[3] < 255) {
                return 0;
            }
            $at = self::over($color);

            return (int) round(255 * (($at[0] - $from[0]) * $way[0] + ($at[1] - $from[1]) * $way[1] + ($at[2] - $from[2]) * $way[2]) / $length);
        }));
    }

    /**
     * The colors of the letters among the solid ones, the farthest from the edge first: the bright ones, but
     * for a gray under half as bright as the brightest, which is a shadow, or every one where none is bright.
     *
     * @param list<int> $rest
     * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $colors
     * @return list<int>
     */
    private static function letters(array $rest, array $colors, int $edge): array
    {
        $ground = self::brightness($colors[$edge] ?? self::CLEAR);
        $bright = array_values(array_filter($rest, static fn(int $color): bool => self::brightness($colors[$color] ?? self::CLEAR) > $ground + self::BRIGHTER));
        $top = max([0.0, ...array_map(static fn(int $color): float => self::brightness($colors[$color] ?? self::CLEAR), $bright)]);
        $bright = array_values(array_filter($bright, static function (int $color) use ($colors, $top): bool {
            $rgb = array_slice($colors[$color] ?? self::CLEAR, 0, 3);

            return self::brightness($colors[$color] ?? self::CLEAR) >= $top / 2 || max($rgb) - min($rgb) > self::TINTED;
        }));
        $letters = $bright !== [] ? $bright : $rest;
        usort($letters, static fn(int $a, int $b): int => self::apart($colors[$b] ?? self::CLEAR, $colors[$edge] ?? self::CLEAR) <=> self::apart($colors[$a] ?? self::CLEAR, $colors[$edge] ?? self::CLEAR));

        return $letters;
    }

    /** The share of the pixels of one color that have a pixel of the other above, below, or beside them. */
    private static function touching(string $padded, int $color, int $other, int $wide): float
    {
        $own = self::maskOf($padded, $color);
        $near = self::maskOf($padded, $other);
        $near = self::moved($near, 1) | self::moved($near, -1) | self::moved($near, $wide) | self::moved($near, -$wide);

        return substr_count($own & $near, "\xFF") / max(1, substr_count($own, "\xFF"));
    }

    private static function maskOf(string $padded, int $color): string
    {
        $all = implode('', array_map(static fn(int $value): string => chr($value & 0xFF), range(0, 255)));

        return strtr($padded, $all, substr_replace(str_repeat("\0", 256), "\xFF", $color, 1));
    }

    /** The bytes moved on by `$by`, with zeros where nothing comes from. */
    private static function moved(string $bytes, int $by): string
    {
        $length = strlen($bytes);

        return $by > 0
            ? substr(str_repeat("\0", $by) . $bytes, 0, $length)
            : str_pad(substr($bytes, -$by), $length, "\0");
    }

    /**
     * The two tables `strtr` changes the number of each color with, for the ink of the color.
     *
     * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $colors
     * @param callable(array{0: int, 1: int, 2: int, 3: int}): int $ink
     * @return array{0: string, 1: string}
     */
    private static function table(array $colors, callable $ink): array
    {
        $from = '';
        $to = '';
        foreach ($colors as $index => $color) {
            $from .= chr($index & 0xFF);
            $to .= chr(max(0, min(255, $ink($color))));
        }

        return [$from, $to];
    }

    /** @param array{0: int, 1: int, 2: int, 3: int} $color */
    private static function brightness(array $color): float
    {
        return (0.3 * $color[0] + 0.5 * $color[1] + 0.2 * $color[2]) * $color[3] / 255;
    }

    /**
     * How far apart two colors are over black.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $one
     * @param array{0: int, 1: int, 2: int, 3: int} $other
     */
    private static function apart(array $one, array $other): float
    {
        [$a, $b] = [self::over($one), self::over($other)];

        return abs($a[0] - $b[0]) + abs($a[1] - $b[1]) + abs($a[2] - $b[2]);
    }

    /**
     * A color laid over black.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $color
     * @return array{0: float, 1: float, 2: float}
     */
    private static function over(array $color): array
    {
        return [$color[0] * $color[3] / 255, $color[1] * $color[3] / 255, $color[2] * $color[3] / 255];
    }
}

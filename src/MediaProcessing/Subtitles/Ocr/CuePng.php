<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

/**
 * Writes the image of a cue as a PNG: its ink in 16 levels, or its own look in its own colors.
 *
 * It is written here rather than with an image library, because a PNG of one gray or one color number a
 * pixel is a few lines of bytes, and the PHP a person runs Tabularr with may have no such library.
 */
final class CuePng
{
    /** The kind of PNG whose pixels are numbers of a color table. */
    private const int PALETTE = 3;

    /**
     * The ink of a picture in 16 levels, each a white that is that much opaque. A page paints its own color
     * through it as a mask, which every browser reads from the opacity of an image.
     */
    public static function ink(string $ink, int $width, int $height): string
    {
        // Two pixels share a byte, which is what two hexadecimal digits are.
        $digits = strtr($ink, self::levels(), implode('', array_map(static fn(int $value): string => dechex(intdiv($value + 8, 17)), range(0, 255))));
        $rows = '';
        foreach (str_split($digits, max(1, $width)) as $row) {
            $rows .= "\0" . hex2bin($width % 2 === 0 ? $row : $row . '0');
        }

        $opacity = implode('', array_map(static fn(int $level): string => chr($level * 17), range(0, 15)));

        return self::file($width, $height, 4, self::chunk('PLTE', str_repeat("\xFF", 48)) . self::chunk('tRNS', $opacity), $rows);
    }

    /** A picture in its own colors, clear where the cue shows nothing. */
    public static function own(CueColors $colors, int $width, int $height): string
    {
        $palette = "\0\0\0";
        $opacity = "\0";
        foreach ($colors->colors as [$red, $green, $blue, $alpha]) {
            $palette .= chr($red & 0xFF) . chr($green & 0xFF) . chr($blue & 0xFF);
            $opacity .= chr($alpha & 0xFF);
        }
        $rows = '';
        foreach (str_split($colors->pixels(), max(1, $width)) as $row) {
            $rows .= "\0" . $row;
        }

        return self::file($width, $height, 8, self::chunk('PLTE', $palette) . self::chunk('tRNS', $opacity), $rows);
    }

    /**
     * The ink at half its size, each pixel the mean of the four it stands for, for a disc whose letters are
     * more than twice as high as a page shows them.
     *
     * @return array{0: string, 1: int, 2: int} The ink, its width, and its height.
     */
    public static function halved(string $ink, int $width, int $height): array
    {
        $wide = intdiv($width + 1, 2);
        $high = intdiv($height + 1, 2);
        $half = '';
        $blank = str_repeat("\0", $width);
        for ($y = 0; $y < $high; $y++) {
            $upper = substr($ink, 2 * $y * $width, $width);
            $lower = 2 * $y + 1 < $height ? substr($ink, (2 * $y + 1) * $width, $width) : $blank;
            if (trim($upper . $lower, "\0") === '') {
                $half .= str_repeat("\0", $wide);
                continue;
            }
            $upper .= "\0";
            $lower .= "\0";
            for ($x = 0; $x < $width; $x += 2) {
                $half .= chr((ord($upper[$x]) + ord($upper[$x + 1]) + ord($lower[$x]) + ord($lower[$x + 1])) >> 2);
            }
        }

        return [$half, $wide, $high];
    }

    private static function file(int $width, int $height, int $depth, string $colors, string $rows): string
    {
        return "\x89PNG\r\n\x1A\n"
            . self::chunk('IHDR', pack('NNCCCCC', $width, $height, $depth, self::PALETTE, 0, 0, 0))
            . $colors
            . self::chunk('IDAT', (string) gzcompress($rows, 6))
            . self::chunk('IEND', '');
    }

    private static function chunk(string $name, string $bytes): string
    {
        return pack('N', strlen($bytes)) . $name . $bytes . pack('N', crc32($name . $bytes));
    }

    private static function levels(): string
    {
        return implode('', array_map(static fn(int $value): string => chr($value & 0xFF), range(0, 255)));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Ocr\PictureCue;
use App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr;
use PHPUnit\Framework\TestCase;

/**
 * A cue whose picture holds only dots, as a French broadcaster writes "..." alone, is kept as
 * "...", which Tesseract reads as no text, while a blank page, a fade, noise, or a picture of
 * letters Tesseract could not read stays a cue with no text, which is left out.
 */
final class DotsPictureTest extends TestCase
{
    public function testAPictureOfThreeDotsIsKeptAsDots(): void
    {
        self::assertSame('...', PictureSubtitleOcr::cueText('', self::dots(3), 'fra', true));
        self::assertSame('...', PictureSubtitleOcr::cueText('', self::dots(3, size: 4, gap: 5), 'eng', false));
        self::assertSame('...', PictureSubtitleOcr::cueText(" \n", self::dots(3, size: 12, gap: 14), 'deu', false));
    }

    public function testAReadingIsKeptAsItIs(): void
    {
        self::assertSame('Bonjour.', PictureSubtitleOcr::cueText('Bonjour.', self::dots(3), 'fra', true));
    }

    public function testABlankPageAFadeAndNoiseStayWithoutText(): void
    {
        self::assertSame('', PictureSubtitleOcr::cueText('', self::picture(60, 20, static fn(int $x, int $y): int => 0), 'fra', true), 'a blank page');
        self::assertSame('', PictureSubtitleOcr::cueText('', self::picture(200, 40, static fn(int $x, int $y): int => 40), 'fra', true), 'a faded box');
        self::assertSame('', PictureSubtitleOcr::cueText('', self::picture(200, 40, static fn(int $x, int $y): int => crc32($x . ',' . $y) % 9 === 0 ? 255 : 0), 'fra', true), 'noise');
        self::assertSame('', PictureSubtitleOcr::cueText('', self::dots(1), 'fra', true), 'one dot');
        self::assertSame('', PictureSubtitleOcr::cueText('', self::dots(2), 'fra', true), 'two dots');
        self::assertSame('', PictureSubtitleOcr::cueText('', self::dots(6), 'fra', true), 'a row of six');
    }

    public function testMarksThatAreNotDotsStayWithoutText(): void
    {
        // Three dashes in a row, as long as they are tall.
        self::assertSame('', PictureSubtitleOcr::cueText('', self::picture(60, 20, static fn(int $x, int $y): int => $y >= 9 && $y < 12 && in_array(intdiv($x, 16), [0, 1, 2], true) && $x % 16 < 12 ? 255 : 0), 'fra', true));
        // Three dots of different sizes.
        self::assertSame('', PictureSubtitleOcr::cueText('', self::picture(60, 30, static fn(int $x, int $y): int => (($x < 4 && $y >= 13 && $y < 17) || ($x >= 12 && $x < 16 && $y >= 13 && $y < 17) || ($x >= 24 && $x < 40 && $y >= 7 && $y < 23)) ? 255 : 0), 'fra', true));
        // Three dots on three heights.
        self::assertSame('', PictureSubtitleOcr::cueText('', self::picture(40, 40, static fn(int $x, int $y): int => (($x < 4 && $y < 4) || ($x >= 10 && $x < 14 && $y >= 18 && $y < 22) || ($x >= 20 && $x < 24 && $y >= 34 && $y < 38)) ? 255 : 0), 'fra', true));
    }

    /** `$count` round dots of `$size` pixels in a row, `$gap` pixels apart, with soft edges, as a broadcast draws them. */
    private static function dots(int $count, int $size = 6, int $gap = 7): PictureCue
    {
        $width = $count * $size + ($count - 1) * $gap + 4;

        return self::picture($width, $size + 4, static function (int $x, int $y) use ($size, $gap): int {
            $at = $x - 2;
            $in = $at >= 0 && $at % ($size + $gap) < $size && $y >= 2 && $y < $size + 2;
            if (!$in) {
                return 0;
            }
            $cx = $at % ($size + $gap) - ($size - 1) / 2;
            $cy = $y - 2 - ($size - 1) / 2;

            return $cx * $cx + $cy * $cy <= ($size / 2) ** 2 + 1 ? 230 : 70;
        });
    }

    /** @param callable(int, int): int<0, 255> $gray */
    private static function picture(int $width, int $height, callable $gray): PictureCue
    {
        $bytes = '';
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $bytes .= chr($gray($x, $y));
            }
        }

        return new PictureCue(0, 1000, $width, $height, $bytes);
    }
}

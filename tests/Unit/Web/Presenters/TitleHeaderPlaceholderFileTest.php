<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TitleBackdrop;
use PHPUnit\Framework\TestCase;

/**
 * docs/STYLE_GUIDELINES.md "Title header placeholder" names the placeholder's size, ratio, and
 * weight, and the measurements that follow from them, so this test reads the file the page
 * draws and fails when the section no longer describes it, as after a new export.
 */
final class TitleHeaderPlaceholderFileTest extends TestCase
{
    public function testTheStyleGuideNamesThePlaceholdersRealSizeRatioAndWeight(): void
    {
        $root = dirname(__DIR__, 4);
        $file = $root . '/web' . TitleBackdrop::PLACEHOLDER;
        $size = getimagesize($file);
        self::assertIsArray($size);
        [$width, $height] = $size;
        $divisor = self::greatestCommonDivisor($width, $height);
        $section = self::section((string) file_get_contents($root . '/docs/STYLE_GUIDELINES.md'));

        self::assertStringContainsString(
            sprintf('%d by %d pixels, %d:%d', $width, $height, $width / $divisor, $height / $divisor),
            self::oneLine($section),
        );
        self::assertStringContainsString(sprintf('of %d KB', (int) round((int) filesize($file) / 1024)), self::oneLine($section));
    }

    private static function section(string $guide): string
    {
        $start = strpos($guide, "#### Title header placeholder\n");
        self::assertNotFalse($start);
        $end = strpos($guide, "\n#", $start + 1);

        return substr($guide, $start, $end === false ? null : $end - $start);
    }

    private static function oneLine(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', $text);
    }

    private static function greatestCommonDivisor(int $a, int $b): int
    {
        return $b === 0 ? $a : self::greatestCommonDivisor($b, $a % $b);
    }
}

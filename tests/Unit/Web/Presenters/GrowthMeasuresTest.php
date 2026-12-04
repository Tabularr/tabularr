<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\GrowthMeasures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The names and values of a growth chart's measures. */
final class GrowthMeasuresTest extends TestCase
{
    /** @param array{0: string, 1: string} $noun */
    private static function measures(array $noun = GrowthMeasures::TITLES): GrowthMeasures
    {
        return new GrowthMeasures(static fn(int $bytes): string => $bytes . ' B', $noun);
    }

    public function testTheMeasuresAreNamedInTheOrderTheirSwitchShowsThem(): void
    {
        self::assertSame(['titles' => 'Titles', 'files' => 'Files', 'size' => 'Storage'], self::measures()->labels());
        self::assertSame(array_keys(GrowthMeasures::SLOTS), array_keys(self::measures()->labels()));
    }

    public function testAMusicLibraryCountsAlbums(): void
    {
        self::assertSame(['titles' => 'Albums', 'files' => 'Files', 'size' => 'Storage'], self::measures(GrowthMeasures::ALBUMS)->labels());
        self::assertSame('2 albums', self::measures(GrowthMeasures::ALBUMS)->text('titles', 2));
    }

    #[DataProvider('values')]
    public function testAValueReadsWithItsNoun(string $measure, int $value, string $expected): void
    {
        self::assertSame($expected, self::measures()->text($measure, $value));
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function values(): iterable
    {
        yield 'one title' => ['titles', 1, '1 title'];
        yield 'many titles' => ['titles', 1412, '1,412 titles'];
        yield 'one file' => ['files', 1, '1 file'];
        yield 'no files' => ['files', 0, '0 files'];
        yield 'storage' => ['size', 6, '6 B'];
    }
}

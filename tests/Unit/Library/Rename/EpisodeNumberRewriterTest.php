<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\EpisodeNumberRewriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(EpisodeNumberRewriter::class)]
final class EpisodeNumberRewriterTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: int, 2: non-empty-list<int>, 3: int, 4: non-empty-list<int>, 5: string|null, 6?: list<int>}> */
    public static function names(): iterable
    {
        yield 'one episode' => ['Lanternfish - S02E01 - Deep Water.mkv', 2, [1], 1, [13], 'Lanternfish - S01E13 - Deep Water.mkv'];
        yield 'a range' => ['Lanternfish - S02E03-E04 - Drift.mkv', 2, [3, 4], 1, [15, 16], 'Lanternfish - S01E15-E16 - Drift.mkv'];
        yield 'a range of three' => ['Show.S01E01-E03.mkv', 1, [1, 2, 3], 2, [7, 8, 9], 'Show.S02E07-E09.mkv'];
        yield 'lowercase letters stay' => ['show.s02e01.1080p.mkv', 2, [1], 1, [13], 'show.s01e13.1080p.mkv'];
        yield 'three digits stay' => ['Show S02E001.mkv', 2, [1], 1, [13], 'Show S01E013.mkv'];
        yield 'an unpadded number grows' => ['Show S2E1.mkv', 2, [1], 10, [113], 'Show S10E113.mkv'];
        yield 'a year as a season' => ['Show S2009E01.mkv', 2009, [1], 1, [13], 'Show S0001E13.mkv'];
        yield 'two episodes become one' => ['Show S02E03-E04.mkv', 2, [3, 4], 1, [9], 'Show S01E09.mkv'];
        yield 'one episode becomes two' => ['Show S02E03 - Both.mkv', 2, [3], 1, [9, 10], 'Show S01E09-E10 - Both.mkv'];
        yield 'one episode becomes two in lowercase' => ['show.s02e03.mkv', 2, [3], 1, [9, 10], 'show.s01e09-e10.mkv'];
        yield '1x02' => ['Show 2x01 Deep.mkv', 2, [1], 1, [13], 'Show 1x13 Deep.mkv'];
        yield '01x02' => ['Show 02x01.mkv', 2, [1], 1, [13], 'Show 01x13.mkv'];
        yield 'E02 takes its season from the folder' => ['Show E01.mkv', 2, [1], 1, [13], 'Show E13.mkv'];
        yield 'Ep02' => ['Show Ep01 Deep.mkv', 2, [1], 1, [13], 'Show Ep13 Deep.mkv'];
        yield 'the bare number' => ['Show - 01 - Deep.mkv', 2, [1], 1, [13], 'Show - 13 - Deep.mkv'];
        yield 'an absolute number is written over' => ['Show - S02E01 - 013 - Deep.mkv', 2, [1], 1, [13], 'Show - S01E13 - 013 - Deep.mkv', [13]];
        yield 'an absolute range' => ['Show - S01E01-E02 - 001-002 - Deep.mkv', 1, [1, 2], 1, [13, 14], 'Show - S01E13-E14 - 013-014 - Deep.mkv', [13, 14]];
        yield 'an absolute number stays in another order' => ['Show - S02E01 - 013 - Deep.mkv', 2, [1], 1, [5], 'Show - S01E05 - 013 - Deep.mkv'];
        yield 'a title with a number is no absolute number' => ['Show - S02E01 - 101 Dalmatians.mkv', 2, [1], 1, [5], 'Show - S01E05 - 101 Dalmatians.mkv'];
        yield 'no extension' => ['Show S02E01', 2, [1], 1, [13], 'Show S01E13'];
        yield 'a resolution is no number' => ['Show 1920x1080 S02E01.mkv', 2, [1], 1, [13], 'Show 1920x1080 S01E13.mkv'];

        yield 'no number at all' => ['Show - Deep Water.mkv', 2, [1], 1, [13], null];
        yield 'another episode than the library holds' => ['Show S02E05.mkv', 2, [1], 1, [13], null];
        yield 'another season than the library holds' => ['Show S03E01.mkv', 2, [1], 1, [13], null];
        yield 'two numbers the scan reads as one' => ['Show S02E03E04.mkv', 2, [3], 1, [13], null];
        yield 'a bare number cannot become a range' => ['Show - 01 - Deep.mkv', 2, [1], 1, [13, 14], null];
        yield '1x02 cannot become a range' => ['Show 2x01.mkv', 2, [1], 1, [13, 14], null];
        yield '1x02 with a second number' => ['Show 2x01-2x02.mkv', 2, [1], 1, [13], null];
    }

    /**
     * @param non-empty-list<int> $from
     * @param non-empty-list<int> $to
     * @param list<int> $absolute
     */
    #[DataProvider('names')]
    public function testOnlyTheNumberChanges(string $name, int $season, array $from, int $toSeason, array $to, ?string $expected, array $absolute = []): void
    {
        self::assertSame($expected, EpisodeNumberRewriter::rewrite($name, $season, $from, $toSeason, $to, $absolute));
    }

    #[TestWith(['Show - S01E01 - Day One.mkv', 'Show - S01E02 - Get Out!.mkv', true])]
    #[TestWith(['Show - S01E01.mkv', 'Show - S02E01.mkv', true])]
    #[TestWith(['Show - S01E01-E02.mkv', 'Show - S01E01.mkv', true])]
    #[TestWith(['Show - 1x01.mkv', 'Show - S01E02.mkv', true])]
    #[TestWith(['Show - 1x01.mkv', 'Show - S01E01 - Day One.mkv', false])]
    #[TestWith(['Show - S01E01 - TBA.mkv', 'Show - S01E01 - Day One.mkv', false])]
    #[TestWith(['release.mkv', 'Show - S01E01.mkv', false])]
    public function testItSaysWhetherANameGetsAnotherNumber(string $name, string $newName, bool $changes): void
    {
        self::assertSame($changes, EpisodeNumberRewriter::changesNumber($name, $newName));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cover;

use App\MediaProcessing\Subtitles\Cover\CoverTiming;
use App\MediaProcessing\Subtitles\Cover\CoverTimingOptions;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each measured timing rule of the cover plan's Findings table, on cue lists that isolate it.
 *
 * The defaults are the measured values: 200 ms earlier, 200 ms later, and gaps up to 1000 ms
 * closed to 0 ms.
 */
final class CoverTimingTest extends TestCase
{
    public function testShiftMovesEveryStartEarlier(): void
    {
        $timed = $this->timed([[10_000, 12_000], [20_000, 22_000]]);

        self::assertSame([9_800, 19_800], array_column($timed, 0));
    }

    public function testExtendMovesAnIsolatedEndLaterSoTheCueGains400Ms(): void
    {
        $timed = $this->timed([[10_000, 12_000], [20_000, 22_000]]);

        self::assertSame([[9_800, 12_200], [19_800, 22_200]], $timed);
    }

    public function testAnExtendedEndStopsAtTheNextShiftedStart(): void
    {
        $timed = $this->timed([[10_000, 12_000], [12_300, 14_000]], new CoverTimingOptions(closeGaps: false));

        self::assertSame([[9_800, 12_100], [12_100, 14_200]], $timed);
    }

    public function testNoOverlapCutsAnAbuttingCueToTheNextShiftedStart(): void
    {
        $timed = $this->timed([[10_000, 12_000], [12_000, 14_000]], new CoverTimingOptions(closeGaps: false));

        self::assertSame(11_800, $timed[0][1]);
    }

    /** @return iterable<string, array{int, int}> */
    public static function bridgeGaps(): iterable
    {
        yield 'a 600 ms gap closes' => [600, 12_400];
        yield 'a gap equal to the limit closes' => [1_000, 12_800];
        yield 'a gap over the limit stays, less the 400 ms the cues gain' => [1_001, 12_200];
    }

    #[DataProvider('bridgeGaps')]
    public function testBridgeClosesAGapUpToItsLimit(int $gapMs, int $expectedEndMs): void
    {
        $outcome = (new CoverTiming())->apply(
            $this->cues([[10_000, 12_000], [12_000 + $gapMs, 14_000 + $gapMs]]),
            new CoverTimingOptions(),
        );

        self::assertSame($expectedEndMs, $outcome->cues->cues[0]->endMs);
        $nextStart = $outcome->cues->cues[1]->startMs;
        self::assertSame($gapMs <= 1_000 ? 0 : 601, $nextStart - $expectedEndMs);
        self::assertSame($gapMs <= 1_000 ? [1] : [], $outcome->bridgedIndexes);
    }

    public function testTheBridgeReadsTheGapBeforeTheShift(): void
    {
        $timed = $this->timed([[10_000, 12_000], [13_100, 15_000]], new CoverTimingOptions(closeGapsUpToMs: 900));

        self::assertSame(12_200, $timed[0][1], 'A 1100 ms input gap is over a 900 ms limit, though the shift leaves 900 ms.');
    }

    public function testATopCueMovesEarlierAndKeepsItsLength(): void
    {
        $timed = $this->timed([[10_000, 12_000, '{\an8}SIGN']]);

        self::assertSame([[9_800, 11_800]], $timed);
    }

    public function testATopCueStaysOutsideTheBottomChain(): void
    {
        $timed = $this->timed([
            [10_000, 12_000],
            [12_200, 15_000, '{\an8}SIGN'],
            [12_500, 14_000],
        ]);

        self::assertSame([[9_800, 12_300], [12_000, 14_800], [12_300, 14_200]], $timed);
    }

    /** @return iterable<string, array{string}> */
    public static function raisedTags(): iterable
    {
        yield 'top left' => ['{\an7}SIGN'];
        yield 'top right' => ['{\an9}SIGN'];
        yield 'middle' => ['{\an5}SIGN'];
    }

    #[DataProvider('raisedTags')]
    public function testEveryAlignmentAboveTheBottomBandIsATopCue(string $markup): void
    {
        $timed = $this->timed([
            [10_000, 12_000],
            [12_200, 15_000, $markup],
            [12_500, 14_000],
        ]);

        self::assertSame([[9_800, 12_300], [12_000, 14_800], [12_300, 14_200]], $timed);
    }

    public function testABottomAlignmentStaysInTheChain(): void
    {
        $timed = $this->timed([[10_000, 12_000], [12_200, 15_000, '{\an2}Line']]);

        self::assertSame([[9_800, 12_000], [12_000, 15_200]], $timed);
    }

    public function testACueWithNoTextStaysOutOfTheChain(): void
    {
        $timed = $this->timed([[10_000, 12_000], [12_300, 12_400, ' '], [12_500, 14_000]]);

        self::assertSame([[9_800, 12_300], [12_300, 12_400], [12_300, 14_200]], $timed);
    }

    public function testIncludeTopLinesExtendsAndBridgesTopCuesInTheirOwnChain(): void
    {
        $timed = $this->timed([
            [10_000, 12_000, '{\an8}ONE'],
            [11_000, 13_000],
            [12_500, 14_000, '{\an8}TWO'],
        ], new CoverTimingOptions(includeTopLines: true));

        self::assertSame([[9_800, 12_300], [10_800, 13_200], [12_300, 14_200]], $timed);
    }

    public function testGapLeftStaysBeforeTheNextStartAfterABridgeAndAnOverlap(): void
    {
        $timed = $this->timed(
            [[10_000, 12_000], [12_500, 14_000], [14_100, 16_000]],
            new CoverTimingOptions(gapLeftMs: 40),
        );

        self::assertSame([[9_800, 12_260], [12_300, 13_860], [13_900, 16_200]], $timed);
    }

    public function testZerosAndSwitchesOffLeaveTheTimingAlone(): void
    {
        $cues = [[10_000, 12_000], [12_500, 14_000], [20_000, 21_000, '{\an8}SIGN']];

        $timed = $this->timed($cues, new CoverTimingOptions(startEarlierMs: 0, endLaterMs: 0, closeGaps: false));

        self::assertSame([[10_000, 12_000], [12_500, 14_000], [20_000, 21_000]], $timed);
    }

    public function testANegativeValueCountsAsZero(): void
    {
        $timed = $this->timed(
            [[10_000, 12_000], [12_000, 14_000]],
            new CoverTimingOptions(startEarlierMs: -100, endLaterMs: -100, closeGaps: false, gapLeftMs: -100),
        );

        self::assertSame([[10_000, 12_000], [12_000, 14_000]], $timed);
    }

    public function testEachStepRunsAlone(): void
    {
        $cues = [[10_000, 12_000], [12_500, 14_000]];

        self::assertSame([[9_800, 12_000], [12_300, 14_000]], $this->timed($cues, new CoverTimingOptions(endLaterMs: 0, closeGaps: false)));
        self::assertSame([[10_000, 12_200], [12_500, 14_200]], $this->timed($cues, new CoverTimingOptions(startEarlierMs: 0, closeGaps: false)));
        self::assertSame([[10_000, 12_500], [12_500, 14_000]], $this->timed($cues, new CoverTimingOptions(startEarlierMs: 0, endLaterMs: 0)));
    }

    public function testAStartNeverMovesBeforeTheVideo(): void
    {
        $timed = $this->timed([[100, 1_000], [150, 900, '{\an8}SIGN']]);

        self::assertSame([[0, 1_200], [0, 750]], $timed);
    }

    public function testCuesKeepSourceOrderWhileTheChainFollowsTime(): void
    {
        $outcome = (new CoverTiming())->apply($this->cues([[12_500, 14_000], [10_000, 12_000]]), new CoverTimingOptions());

        self::assertSame([1, 2], array_map(static fn(Cue $cue): int => $cue->index, $outcome->cues->cues));
        self::assertSame([[12_300, 14_200], [9_800, 12_300]], $this->pairs($outcome->cues));
        self::assertSame([2], $outcome->bridgedIndexes);
    }

    public function testAGapTheExtensionClosesIsNotCountedAsBridged(): void
    {
        $outcome = (new CoverTiming())->apply($this->cues([[10_000, 12_000], [12_400, 14_000]]), new CoverTimingOptions());

        self::assertSame(12_200, $outcome->cues->cues[0]->endMs);
        self::assertSame([], $outcome->bridgedIndexes);
    }

    public function testNoStepEndsACueAtOrBeforeItsStart(): void
    {
        $timed = $this->timed([[10_000, 12_000], [10_000, 11_000]]);

        self::assertSame([[9_800, 12_200], [9_800, 11_200]], $timed);
    }

    public function testACueKeepsItsTextAndFlags(): void
    {
        $cue = new Cue(7, 10_000, 12_000, 'Hello', '<i>Hello</i>', true, false, true);

        $timed = (new CoverTiming())->apply(new CueList([$cue]), new CoverTimingOptions())->cues->cues[0];

        self::assertSame([7, 'Hello', '<i>Hello</i>', true, false, true], [
            $timed->index, $timed->text, $timed->markup, $timed->italic, $timed->soundDescription, $timed->lyrics,
        ]);
    }

    /**
     * @param list<array{0: int, 1: int, 2?: string}> $cues
     * @return list<array{int, int}>
     */
    private function timed(array $cues, CoverTimingOptions $options = new CoverTimingOptions()): array
    {
        return $this->pairs((new CoverTiming())->apply($this->cues($cues), $options)->cues);
    }

    /** @param list<array{0: int, 1: int, 2?: string}> $cues */
    private function cues(array $cues): CueList
    {
        $list = [];
        foreach ($cues as $position => $cue) {
            $markup = $cue[2] ?? 'Line ' . ($position + 1);
            $list[] = new Cue($position + 1, $cue[0], $cue[1], $markup, $markup, false, false, false);
        }

        return new CueList($list);
    }

    /** @return list<array{int, int}> */
    private function pairs(CueList $cues): array
    {
        return array_map(static fn(Cue $cue): array => [$cue->startMs, $cue->endMs], $cues->cues);
    }
}

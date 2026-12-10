<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\MediaProcessing\Subtitles\Facts\SubtitleLineGap;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineGaps;
use PHPUnit\Framework\TestCase;

/**
 * A stretch of a subtitle with no line for a minute or more, where another subtitle in its
 * language has at least 20, is flagged, and nothing else is: a shorter stretch, one where the
 * other subtitle is quiet too, and the stretch after the last line.
 */
final class SubtitleLineGapsTest extends TestCase
{
    /**
     * A line every three seconds, a second and a half long, from `$fromMs` up to `$toMs`.
     *
     * @return list<array{start: int, end: int, text: string}>
     */
    private static function dense(int $fromMs, int $toMs, string $word = 'Line'): array
    {
        $lines = [];
        for ($start = $fromMs; $start + 1_500 <= $toMs; $start += 3_000) {
            $lines[] = ['start' => $start, 'end' => $start + 1_500, 'text' => $word . $start];
        }

        return $lines;
    }

    /**
     * @param list<array{start: int, end: int, text: string}> $lines
     * @return list<array{start: int, end: int, text: string}>
     */
    private static function without(array $lines, int $fromMs, int $toMs): array
    {
        return array_values(array_filter($lines, static fn(array $line): bool => $line['start'] < $fromMs || $line['start'] >= $toMs));
    }

    public function testAStretchTheOtherSubtitleFillsIsFlaggedWithItsLines(): void
    {
        $reference = self::dense(0, 600_000);
        $lines = self::without($reference, 120_000, 240_000);

        $gaps = SubtitleLineGaps::find($lines, $reference);

        // The line before the stretch starts at 117 s and ends at 118.5 s, and the other subtitle's lines
        // from 123 s to 234 s lie two seconds inside it.
        self::assertEquals([new SubtitleLineGap(118_500, 240_000, 38)], $gaps);
    }

    public function testAStretchUnderAMinuteIsNotFlagged(): void
    {
        $reference = self::dense(0, 600_000);
        // The line before the stretch ends at 121.5 s, and the next starts at 180 s, 58.5 s later.
        $lines = self::without($reference, 123_000, 180_000);

        self::assertSame([], SubtitleLineGaps::find($lines, $reference));
    }

    public function testAStretchWithNineteenLinesOfTheOtherIsNotFlagged(): void
    {
        $lines = self::without(self::dense(0, 600_000), 120_000, 240_000);
        $reference = [...$lines, ...array_slice(self::dense(122_000, 240_000, 'Other'), 0, 19)];

        self::assertSame([], SubtitleLineGaps::find($lines, $reference));
        $reference[] = ['start' => 200_000, 'end' => 201_000, 'text' => 'The twentieth'];
        self::assertCount(1, SubtitleLineGaps::find($lines, $reference));
    }

    public function testAQuietStretchIsNotFlagged(): void
    {
        $lines = self::without(self::dense(0, 600_000), 120_000, 240_000);

        self::assertSame([], SubtitleLineGaps::find($lines, $lines));
    }

    public function testTheStretchAfterTheLastLineIsNeverFlagged(): void
    {
        $reference = self::dense(0, 600_000);

        self::assertSame([], SubtitleLineGaps::find(self::without($reference, 300_000, 700_000), $reference));
    }

    public function testTheStretchBeforeTheFirstLineIsFlagged(): void
    {
        $reference = self::dense(0, 600_000);

        self::assertEquals([new SubtitleLineGap(0, 180_000, 58)], SubtitleLineGaps::find(self::without($reference, 0, 180_000), $reference));
    }

    /** A line of the other subtitle that reaches into the last two seconds of a stretch does not count. */
    public function testALineAtTheEdgeOfAStretchDoesNotCount(): void
    {
        $lines = [['start' => 0, 'end' => 1_000, 'text' => 'a'], ['start' => 100_000, 'end' => 101_000, 'text' => 'b']];
        $reference = [];
        for ($i = 0; $i < 20; $i++) {
            $reference[] = ['start' => 3_000 + $i * 4_000, 'end' => 4_000 + $i * 4_000];
        }
        self::assertCount(1, SubtitleLineGaps::find($lines, $reference));

        $reference[19] = ['start' => 97_000, 'end' => 98_500];
        self::assertSame([], SubtitleLineGaps::find($lines, $reference), 'The line ends within two seconds of the next line.');
    }

    /** Two stretches are each flagged, and a long line that runs into a stretch shortens it to where the line ends. */
    public function testEachStretchIsFlaggedOnItsOwn(): void
    {
        $reference = self::dense(0, 900_000);
        $lines = self::without(self::without($reference, 100_000, 200_000), 500_000, 650_000);
        $lines[] = ['start' => 95_000, 'end' => 110_000, 'text' => 'A long line that runs into the stretch'];

        $gaps = SubtitleLineGaps::find($lines, $reference);

        self::assertSame([[110_000, 201_000], [499_500, 651_000]], array_map(static fn(SubtitleLineGap $gap): array => [$gap->fromMs, $gap->toMs], $gaps));
    }

    public function testNoLinesFindNothing(): void
    {
        self::assertSame([], SubtitleLineGaps::find([], self::dense(0, 600_000)));
        self::assertSame([], SubtitleLineGaps::find(self::dense(0, 600_000), []));
    }
}

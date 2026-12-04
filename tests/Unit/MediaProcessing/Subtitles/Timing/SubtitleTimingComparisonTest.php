<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingComparison;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The timing comparison on made-up subtitles whose true offset and speed are known, checked
 * against that truth and against a slow search that scores every offset of every speed.
 *
 * A reference is a run of spoken lines with random lengths and gaps, a few short lines said
 * often, and long silences. A subject is the reference moved back by the inverse of a Basic
 * Sync change, so the change that lines it up is the truth, with a little jitter, lines dropped,
 * credits added, and for another language every text changed and some lines split in two.
 */
final class SubtitleTimingComparisonTest extends TestCase
{
    /** The step of the slow search, finer than the vote's bins. */
    private const int SEARCH_STEP_MS = 50;

    /**
     * @return iterable<string, array{SubtitleSpeed, int, float, int, bool}>
     */
    public static function changes(): iterable
    {
        yield 'late, same language' => [SubtitleSpeed::None, -1400, 0.0, 0, true];
        yield 'early, same language' => [SubtitleSpeed::None, 2600, 0.0, 0, true];
        yield 'in place, same language' => [SubtitleSpeed::None, 0, 0.0, 0, true];
        yield 'PAL subtitle on a film video' => [SubtitleSpeed::PalToFilm, -300, 0.0, 0, true];
        yield 'film subtitle on a PAL video' => [SubtitleSpeed::FilmToPal, 900, 0.0, 0, true];
        yield '23.976 against 24' => [SubtitleSpeed::FilmToCinema, 0, 0.0, 0, true];
        yield 'a fifth of the lines dropped' => [SubtitleSpeed::None, -4100, 0.2, 0, true];
        yield 'credits added' => [SubtitleSpeed::None, 1800, 0.0, 30, true];
        yield 'dropped lines, credits, and a speed' => [SubtitleSpeed::CinemaToPal, 2200, 0.15, 25, true];
        yield 'late, another language' => [SubtitleSpeed::None, -1400, 0.0, 0, false];
        yield 'PAL, another language' => [SubtitleSpeed::PalToFilm, 700, 0.1, 0, false];
        yield 'credits, another language' => [SubtitleSpeed::None, 3300, 0.1, 20, false];
    }

    #[DataProvider('changes')]
    public function testFindsTheChangeThatMadeTheSubtitle(SubtitleSpeed $speed, int $offset, float $dropped, int $credits, bool $sameLanguage): void
    {
        $reference = self::dialogue(7, 320);
        $subject = self::subject($reference, $speed, $offset, $dropped, $credits, $sameLanguage, 11);

        $match = SubtitleTimingComparison::compare($subject, $reference);

        self::assertTrue($match->found, 'Confidence ' . $match->confidence . ', ' . $match->agreeing . ' agreeing.');
        self::assertSame($sameLanguage ? SubtitleTimingMethod::Text : SubtitleTimingMethod::Timing, $match->method);
        self::assertSame($speed, $match->speed);
        self::assertEqualsWithDelta($offset, $match->offsetMs, 150);
        self::assertGreaterThan(0.3, $match->confidence);
    }

    #[DataProvider('changes')]
    public function testScoresAsWellAsTheSlowSearchOverEveryOffset(SubtitleSpeed $speed, int $offset, float $dropped, int $credits, bool $sameLanguage): void
    {
        $reference = self::dialogue(23, 180);
        $subject = self::subject($reference, $speed, $offset, $dropped, $credits, $sameLanguage, 29);
        $comparison = new SubtitleTimingComparison($subject, $reference);
        $match = $comparison->best();
        self::assertNotNull($match->method);

        [$searchedSpeed, $searchedOffset, $searchedScore] = self::slowSearch($comparison, $match->method, 30_000);
        $fitScore = $comparison->score($match->speed, $match->offsetMs, $match->method)['score'];

        self::assertGreaterThanOrEqual((int) floor($searchedScore * 0.98), $fitScore, 'The slow search found ' . $searchedSpeed->value . ' at ' . $searchedOffset . ' ms.');
        self::assertSame($searchedSpeed, $match->speed);
        self::assertEqualsWithDelta($searchedOffset, $match->offsetMs, SubtitleTimingComparison::TOLERANCE_MS);
    }

    public function testAShiftOfAMinuteIsFound(): void
    {
        $reference = self::dialogue(41, 260);
        $subject = self::subject($reference, SubtitleSpeed::None, 61_000, 0.1, 0, true, 43);

        $match = SubtitleTimingComparison::compare($subject, $reference);

        self::assertTrue($match->found);
        self::assertEqualsWithDelta(61_000, $match->offsetMs, 150);
    }

    /**
     * A subtitle made for a cut with a longer opening is minutes off, and one offset still mends
     * it, so a shift of five or nine minutes is found, in one language by text and in two
     * languages by timing.
     */
    #[DataProvider('longShifts')]
    public function testAShiftOfSeveralMinutesIsFound(int $offset, bool $sameLanguage): void
    {
        $reference = self::dialogue(41, 260);
        $subject = self::subject($reference, SubtitleSpeed::None, $offset, 0.1, 0, $sameLanguage, 43);

        $match = SubtitleTimingComparison::compare($subject, $reference);

        self::assertTrue($match->found);
        self::assertSame(SubtitleSpeed::None, $match->speed);
        self::assertEqualsWithDelta($offset, $match->offsetMs, 150);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function longShifts(): iterable
    {
        yield 'five minutes late, one language' => [300_000, true];
        yield 'nine minutes early, one language' => [-540_000, true];
        yield 'five minutes late, two languages' => [300_000, false];
        yield 'nine minutes early, two languages' => [-540_000, false];
    }

    public function testAnUnrelatedSubtitleGetsNoAnswer(): void
    {
        $match = SubtitleTimingComparison::compare(self::dialogue(3, 300), self::dialogue(5, 300));

        self::assertFalse($match->found);
        self::assertLessThan(0.3, $match->confidence);
    }

    public function testAnUnrelatedSubtitleInAnotherLanguageGetsNoAnswer(): void
    {
        $other = self::subject(self::dialogue(5, 300), SubtitleSpeed::None, 0, 0.0, 0, false, 9);

        self::assertFalse(SubtitleTimingComparison::compare(self::dialogue(3, 300), $other)->found);
    }

    public function testTooFewLinesGetNoAnswerAndNoMethod(): void
    {
        $reference = self::dialogue(13, 300);
        $subject = array_slice(self::subject($reference, SubtitleSpeed::None, -1000, 0.0, 0, true, 2), 0, SubtitleTimingComparison::MIN_AGREEING - 1);

        $match = SubtitleTimingComparison::compare($subject, $reference);

        self::assertFalse($match->found);
        self::assertNull($match->method);
        self::assertSame(SubtitleTimingComparison::MIN_AGREEING - 1, $match->subjectLines);
    }

    /**
     * An ASS subtitle draws a moving sign as one event a frame, which in the lab library made
     * 33,511 events of 100 texts and took 81 seconds to compare. Events of one text that follow
     * each other without a gap are one line on the screen, so they count once.
     */
    public function testASignDrawnFrameByFrameCountsAsOneLine(): void
    {
        $reference = self::withSign(self::dialogue(61, 300), 'sign', 0);
        $subject = self::withSign(self::subject(self::dialogue(61, 300), SubtitleSpeed::None, -2_300, 0.0, 0, true, 62), 'sign', 2_300);

        $started = hrtime(true);
        $match = SubtitleTimingComparison::compare($subject, $reference);
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertTrue($match->found);
        self::assertEqualsWithDelta(-2_300, $match->offsetMs, 150);
        self::assertSame(301, $match->subjectLines, 'The sign\'s 6,000 frames count as one line.');
        self::assertSame(301, $match->referenceLines);
        self::assertLessThan(5.0, $seconds);
    }

    /**
     * Two events of one text with a gap between them are two lines, and events of other texts
     * between them change nothing.
     */
    public function testTheSameTextShownTwiceIsTwoLines(): void
    {
        $lines = self::dialogue(71, 30);
        $lines[] = ['start' => 1_000, 'end' => 2_000, 'text' => 'yes'];
        $lines[] = ['start' => 2_000, 'end' => 3_000, 'text' => 'yes'];
        $lines[] = ['start' => 9_000, 'end' => 10_000, 'text' => 'yes'];

        self::assertSame(32, SubtitleTimingComparison::compare($lines, $lines)->subjectLines);
    }

    public function testAnEmptySubtitleGetsNoAnswer(): void
    {
        self::assertFalse(SubtitleTimingComparison::compare([], self::dialogue(1, 100))->found);
        self::assertFalse(SubtitleTimingComparison::compare(self::dialogue(1, 100), [])->found);
    }

    /**
     * Over many made-up subtitles with random changes, the comparison either finds the true
     * change or says nothing, and it says something for most of them.
     */
    public function testNeverAnswersWrongOverManyRandomSubtitles(): void
    {
        $wrong = [];
        $found = 0;
        $runs = 40;
        for ($seed = 100; $seed < 100 + $runs; $seed++) {
            mt_srand($seed);
            $speed = SubtitleTimingComparison::SPEEDS[mt_rand(0, count(SubtitleTimingComparison::SPEEDS) - 1)];
            $offset = mt_rand(-20_000, 20_000);
            $dropped = mt_rand(0, 30) / 100;
            $credits = mt_rand(0, 1) === 1 ? mt_rand(5, 40) : 0;
            $sameLanguage = $seed % 2 === 0;
            $reference = self::dialogue($seed, mt_rand(120, 400));
            $subject = self::subject($reference, $speed, $offset, $dropped, $credits, $sameLanguage, $seed + 1000);

            $match = SubtitleTimingComparison::compare($subject, $reference);
            if (!$match->found) {
                continue;
            }
            $found++;
            if ($match->speed !== $speed || abs($match->offsetMs - $offset) > SubtitleTimingComparison::TOLERANCE_MS) {
                $wrong[] = sprintf('seed %d: %s %d ms answered as %s %d ms', $seed, $speed->value, $offset, $match->speed->value, $match->offsetMs);
            }
        }

        self::assertSame([], $wrong);
        self::assertGreaterThanOrEqual((int) ($runs * 0.8), $found);
    }

    /**
     * A subtitle in the same language that is further off than the largest offset tried gets no
     * answer. Its true offset casts no vote, so the comparison once took a speed change that
     * crosses the truth in the middle of the video, where a third or more of the lines agree, and
     * called it sure, although it left the first and the last line seconds off.
     */
    public function testASubtitleFurtherOffThanTheLargestOffsetGetsNoAnswer(): void
    {
        $answered = [];
        for ($seed = 1; $seed <= 80; $seed++) {
            mt_srand($seed * 11);
            $offset = mt_rand(SubtitleTimingComparison::MAX_OFFSET_MS + 600, SubtitleTimingComparison::MAX_OFFSET_MS + 300_000) * (mt_rand(0, 1) === 1 ? 1 : -1);
            $reference = self::dialogue($seed, mt_rand(120, 400));
            $subject = self::subject($reference, SubtitleSpeed::None, $offset, 0.1, 0, true, $seed + 5000);

            $match = SubtitleTimingComparison::compare($subject, $reference);
            if ($match->found) {
                $answered[] = sprintf('seed %d: %d ms answered as %s %d ms', $seed, $offset, $match->speed->value, $match->offsetMs);
            }
        }

        self::assertSame([], $answered);
    }

    public function testTheMatchMapsATimeAsBasicSyncDoes(): void
    {
        $match = new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, -1400, SubtitleSpeed::PalToFilm, 20, 20, 20, 1.0);

        self::assertSame((int) round(60_000 * SubtitleSpeed::PalToFilm->factor(1.0)) - 1400, $match->map(60_000));
    }

    /**
     * The best speed and offset of every speed and every offset within `$range` of zero, one
     * step apart, as the comparison scores them, with ties going to No Change and the smaller
     * offset.
     *
     * @return array{SubtitleSpeed, int, int}
     */
    private static function slowSearch(SubtitleTimingComparison $comparison, SubtitleTimingMethod $method, int $range): array
    {
        $best = [SubtitleSpeed::None, 0, -1];
        foreach (SubtitleTimingComparison::SPEEDS as $speed) {
            for ($offset = -$range; $offset <= $range; $offset += self::SEARCH_STEP_MS) {
                $score = $comparison->score($speed, $offset, $method)['score'];
                if ($score > $best[2] || ($score === $best[2] && $speed === SubtitleSpeed::None && $best[0] !== SubtitleSpeed::None)) {
                    $best = [$speed, $offset, $score];
                }
            }
        }
        // Every offset across a plateau scores the same, so the middle of the best one is the
        // offset to compare with.
        [$speed, $offset, $score] = $best;
        $end = $offset;
        while ($end + self::SEARCH_STEP_MS <= $range && $comparison->score($speed, $end + self::SEARCH_STEP_MS, $method)['score'] === $score) {
            $end += self::SEARCH_STEP_MS;
        }

        return [$speed, intdiv($offset + $end, 2), $score];
    }

    /**
     * The lines with a sign of `$text` drawn as one event every 40 ms for four minutes, from
     * 300 seconds plus `$shift` on, as an ASS subtitle draws a moving sign.
     *
     * @param list<array{start: int, end: int, text: string}> $lines
     * @return list<array{start: int, end: int, text: string}>
     */
    private static function withSign(array $lines, string $text, int $shift): array
    {
        for ($at = 300_000; $at < 540_000; $at += 40) {
            $lines[] = ['start' => $at + $shift, 'end' => $at + $shift + 40, 'text' => hash('sha256', $text)];
        }

        return $lines;
    }

    /**
     * A made-up subtitle of spoken lines from one seed.
     *
     * @return list<array{start: int, end: int, text: string}>
     */
    private static function dialogue(int $seed, int $lines): array
    {
        mt_srand($seed);
        $often = ['yes.', 'no.', 'what?', 'okay.', 'come on.'];
        $time = mt_rand(20_000, 90_000);
        $dialogue = [];
        for ($i = 0; $i < $lines; $i++) {
            $time += mt_rand(1, 100) <= 5 ? mt_rand(20_000, 60_000) : mt_rand(150, 5_000);
            $length = mt_rand(800, 4_500);
            $text = mt_rand(1, 100) <= 8 ? $often[mt_rand(0, count($often) - 1)] : 'line ' . $seed . ' ' . $i;
            $dialogue[] = ['start' => $time, 'end' => $time + $length, 'text' => hash('sha256', $text)];
            $time += $length;
        }

        return $dialogue;
    }

    /**
     * The subtitle that the change `$speed` and `$offset` lines up with the reference: each line
     * moved by the inverse of the change and jittered by up to 40 ms, a share dropped, credits
     * added after the last line, and for another language every text changed and one line in
     * eight split in two.
     *
     * @param list<array{start: int, end: int, text: string}> $reference
     * @return list<array{start: int, end: int, text: string}>
     */
    private static function subject(array $reference, SubtitleSpeed $speed, int $offset, float $dropped, int $credits, bool $sameLanguage, int $seed): array
    {
        mt_srand($seed);
        $factor = $speed->factor(1.0);
        $back = static fn(int $ms): int => (int) round(($ms - $offset) / $factor) + mt_rand(-40, 40);
        $subject = [];
        foreach ($reference as $i => $line) {
            if (mt_rand(1, 1000) <= (int) ($dropped * 1000)) {
                continue;
            }
            $start = $back($line['start']);
            $end = max($start + 1, $back($line['end']));
            $text = $sameLanguage ? $line['text'] : hash('sha256', 'other ' . $seed . ' ' . $i);
            if (!$sameLanguage && mt_rand(1, 8) === 1) {
                $middle = intdiv($start + $end, 2);
                $subject[] = ['start' => $start, 'end' => $middle, 'text' => $text];
                $subject[] = ['start' => $middle + 80, 'end' => $end, 'text' => hash('sha256', 'split ' . $seed . ' ' . $i)];
                continue;
            }
            $subject[] = ['start' => $start, 'end' => $end, 'text' => $text];
        }
        $time = $subject === [] ? 0 : $subject[count($subject) - 1]['end'] + 30_000;
        for ($i = 0; $i < $credits; $i++) {
            $subject[] = ['start' => $time, 'end' => $time + 2_000, 'text' => hash('sha256', 'credit ' . $seed . ' ' . $i)];
            $time += 2_500;
        }

        return $subject;
    }
}

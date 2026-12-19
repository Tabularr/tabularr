<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTimingFit;
use App\MediaProcessing\Subtitles\Facts\SubtitleTimingKind;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleTimingFitTest extends TestCase
{
    private const int MINUTE = 60_000;

    private static function facts(int $firstStartMs, int $lastEndMs, int $cues = 400): SubtitleContentFacts
    {
        return new SubtitleContentFacts($cues, $firstStartMs, $lastEndMs, 0, '', '');
    }

    /** A subtitle whose last cue ends before the credits reads as what was measured, and never as in sync. */
    public function testCuesThatEndBeforeTheVideoSayHowMuchEarlier(): void
    {
        $reading = SubtitleTimingFit::measure(self::facts(62_000, 42 * self::MINUTE + 10_000), 43 * self::MINUTE + 5_000, 23.976);

        self::assertSame(SubtitleTimingKind::Fits, $reading->kind);
        self::assertSame('The last cue ends 55 seconds before the video ends.', $reading->sentence);
        self::assertSame('Ends with video', $reading->label);
        self::assertFalse($reading->isWarning());
        self::assertNull($reading->speed);
    }

    /** The prompt's own example: the last cue ends 41 minutes after the video does. */
    public function testALastCueFarPastTheEndSaysHowFar(): void
    {
        $reading = SubtitleTimingFit::measure(self::facts(5_000, 85 * self::MINUTE), 44 * self::MINUTE, 23.976);

        self::assertSame(SubtitleTimingKind::EndsAfterVideo, $reading->kind);
        self::assertSame('The last cue ends 41 minutes after the video ends.', $reading->sentence);
        self::assertSame('Ends 41 min late', $reading->label);
        self::assertTrue($reading->isWarning());
        self::assertNull($reading->speed);
    }

    /**
     * A subtitle timed for a 23.976 release on a 25 frames per second video runs about 4% long,
     * so its last cue lands past the end, and Basic Sync's 23.976 to 25 brings it back inside.
     */
    public function testAnOverrunThatMatchesAFrameRatePairNamesThePair(): void
    {
        $video = 42 * self::MINUTE;
        $contentEnd = (int) round(($video - 20_000) * 25 / (24000 / 1001));
        $reading = SubtitleTimingFit::measure(self::facts(3_000, $contentEnd), $video, 25.0);

        self::assertSame(SubtitleTimingKind::EndsAfterVideo, $reading->kind);
        self::assertSame(SubtitleSpeed::FilmToPal, $reading->speed);
        self::assertSame(
            NameMark::fromStars('The last cue ends 1 minute 27 seconds after the video ends, as a subtitle timed for 23.976 frames per second does on a video of 25 frames per second. The speed 23.976 to 25 in *Basic Sync* changes that.'),
            $reading->sentence,
        );
        self::assertSame('Speed 23.976 to 25', $reading->label);
    }

    /** Without the video's frame rate the same overrun names no pair, because the pair would be a guess. */
    public function testAnOverrunNamesNoPairWithoutTheVideosFrameRate(): void
    {
        $video = 42 * self::MINUTE;
        $contentEnd = (int) round(($video - 20_000) * 25 / (24000 / 1001));
        $reading = SubtitleTimingFit::measure(self::facts(3_000, $contentEnd), $video, null);

        self::assertNull($reading->speed);
        self::assertSame('The last cue ends 1 minute 27 seconds after the video ends.', $reading->sentence);
        self::assertSame('Ends 1 min 27 s late', $reading->label);
    }

    /** A video of another frame rate than the pair's target names no pair either. */
    public function testAnOverrunOnAFilmRateVideoNamesNoPalPair(): void
    {
        $video = 42 * self::MINUTE;
        $reading = SubtitleTimingFit::measure(self::facts(3_000, $video + 83_000), $video, 23.976);

        self::assertNull($reading->speed);
    }

    /**
     * A subtitle timed for 24 overruns a 25 frames per second video 0.1% less than one timed for
     * 23.976, which a length cannot tell apart, so it names the far more common 23.976 pair,
     * whose speed brings the last cue inside all the same.
     */
    public function testACinemaRateOverrunNamesTheFilmPair(): void
    {
        $video = 100 * self::MINUTE;
        $contentEnd = (int) round(($video - 60_000) * 25 / 24);
        $reading = SubtitleTimingFit::measure(self::facts(3_000, $contentEnd), $video, 25.0);

        self::assertSame(SubtitleSpeed::FilmToPal, $reading->speed);
        self::assertLessThanOrEqual($video, (int) round($contentEnd * SubtitleSpeed::FilmToPal->factor(1.0)));
    }

    /** An overrun far larger than any pair explains names no pair. */
    public function testAnOverrunLargerThanAnyPairNamesNone(): void
    {
        $video = 42 * self::MINUTE;
        $reading = SubtitleTimingFit::measure(self::facts(3_000, $video + 10 * self::MINUTE), $video, 25.0);

        self::assertNull($reading->speed);
        self::assertSame('The last cue ends 10 minutes after the video ends.', $reading->sentence);
    }

    /** A last cue a few seconds past the end is how many subtitles close, and is not flagged. */
    public function testAFewSecondsPastTheEndStillFits(): void
    {
        $reading = SubtitleTimingFit::measure(self::facts(3_000, 42 * self::MINUTE + 4_000), 42 * self::MINUTE, 25.0);

        self::assertSame(SubtitleTimingKind::Fits, $reading->kind);
        self::assertSame('The last cue ends 4 seconds after the video ends.', $reading->sentence);
        self::assertSame('Ends with video', $reading->label);
    }

    public function testALastCueAtTheEndSaysSo(): void
    {
        $reading = SubtitleTimingFit::measure(self::facts(3_000, 42 * self::MINUTE + 400), 42 * self::MINUTE, 25.0);

        self::assertSame('The last cue ends when the video ends.', $reading->sentence);
        self::assertSame('Ends with video', $reading->label);
    }

    public function testAllCuesAfterTheEndSayWhereTheFirstStarts(): void
    {
        $reading = SubtitleTimingFit::measure(self::facts(25 * self::MINUTE, 50 * self::MINUTE), 22 * self::MINUTE, 23.976);

        self::assertSame(SubtitleTimingKind::StartsAfterVideo, $reading->kind);
        self::assertSame('The first cue starts 3 minutes after the video ends.', $reading->sentence);
        self::assertSame('Starts after video', $reading->label);
        self::assertTrue($reading->isWarning());
    }

    /** Cues that stop long before the end give the share of the video they reach. */
    public function testCuesThatStopEarlySayTheShareTheyReach(): void
    {
        $reading = SubtitleTimingFit::measure(self::facts(3_000, 60 * self::MINUTE), 120 * self::MINUTE, 23.976);

        self::assertSame(SubtitleTimingKind::EndsEarly, $reading->kind);
        self::assertSame('The last cue ends 60 minutes before the video ends, so the cues reach only the first 50% of the video.', $reading->sentence);
        self::assertSame('Stops at 50%', $reading->label);
        self::assertTrue($reading->isWarning());
    }

    /**
     * A forced subtitle or one of signs and songs shows only some lines, so cues that stop
     * early say where they stop without asking for a look.
     */
    public function testASubtitleOfSomeLinesThatStopsEarlyAsksForNoLook(): void
    {
        $reading = SubtitleTimingFit::measure(self::facts(3_000, 48 * self::MINUTE), 120 * self::MINUTE, 23.976, wholeVideo: false);

        self::assertSame(SubtitleTimingKind::EndsEarlyBySubtitle, $reading->kind);
        self::assertFalse($reading->isWarning());
        self::assertSame('Ends early', $reading->label);
        self::assertSame(
            'The last cue ends 72 minutes before the video ends, which a forced subtitle or a subtitle of signs and songs does, because it shows only some of the lines.',
            $reading->sentence,
        );
    }

    /** A subtitle of some lines that runs past the video still asks for a look, because nothing explains that. */
    public function testASubtitleOfSomeLinesThatEndsLateStillWarns(): void
    {
        $reading = SubtitleTimingFit::measure(self::facts(3_000, 150 * self::MINUTE), 120 * self::MINUTE, null, wholeVideo: false);

        self::assertSame(SubtitleTimingKind::EndsAfterVideo, $reading->kind);
        self::assertTrue($reading->isWarning());
    }

    public function testAnUnknownVideoLengthMeasuresNothing(): void
    {
        $reading = SubtitleTimingFit::measure(self::facts(3_000, 60 * self::MINUTE), null, null);

        self::assertSame(SubtitleTimingKind::NoVideoLength, $reading->kind);
        self::assertSame('Tabularr does not know the length of the video yet, so the cues were not measured against it.', $reading->sentence);
        self::assertSame('Video not measured', $reading->label);
        self::assertFalse($reading->isWarning());
    }

    public function testASubtitleWithNoCuesSaysSo(): void
    {
        $reading = SubtitleTimingFit::measure(new SubtitleContentFacts(0, null, null, 0, '', ''), 42 * self::MINUTE, 25.0);

        self::assertSame(SubtitleTimingKind::NoCues, $reading->kind);
        self::assertSame('The subtitle holds no cues.', $reading->sentence);
        self::assertSame('No cues', $reading->label);
        self::assertTrue($reading->isWarning());
    }

    public function testAnUnreadableSubtitleGivesItsReason(): void
    {
        $facts = new SubtitleContentFacts(0, null, null, null, '', 'Tabularr cannot tell which text encoding the subtitle uses.');
        $reading = SubtitleTimingFit::measure($facts, 42 * self::MINUTE, 25.0);

        self::assertSame(SubtitleTimingKind::Unreadable, $reading->kind);
        self::assertSame('Tabularr could not read the cues of this subtitle. Tabularr cannot tell which text encoding the subtitle uses.', $reading->sentence);
        self::assertSame('Cues unreadable', $reading->label);
    }

    /**
     * No reading ever says the subtitle is in sync, because a subtitle two seconds late passes
     * every measure here.
     *
     * @return iterable<string, array{int, int, int, ?int, ?float}>
     */
    public static function everyShape(): iterable
    {
        yield 'fits' => [400, 1_000, 40 * self::MINUTE, 42 * self::MINUTE, 25.0];
        yield 'two seconds late fits' => [400, 3_000, 41 * self::MINUTE + 58_000, 42 * self::MINUTE, 25.0];
        yield 'overrun' => [400, 1_000, 50 * self::MINUTE, 42 * self::MINUTE, 25.0];
        yield 'pair' => [400, 1_000, 43 * self::MINUTE + 20_000, 42 * self::MINUTE, 25.0];
        yield 'after' => [400, 50 * self::MINUTE, 60 * self::MINUTE, 42 * self::MINUTE, 25.0];
        yield 'early' => [400, 1_000, 10 * self::MINUTE, 42 * self::MINUTE, 25.0];
        yield 'no length' => [400, 1_000, 10 * self::MINUTE, null, null];
        yield 'zero length' => [400, 1_000, 10 * self::MINUTE, 0, 25.0];
        yield 'no cues' => [0, 0, 0, 42 * self::MINUTE, 25.0];
    }

    #[DataProvider('everyShape')]
    public function testNoReadingClaimsSync(int $cues, int $first, int $last, ?int $video, ?float $fps): void
    {
        $facts = $cues === 0 ? new SubtitleContentFacts(0, null, null, 0, '', '') : self::facts($first, $last, $cues);
        $sentence = strtolower(SubtitleTimingFit::measure($facts, $video, $fps)->sentence);

        $label = SubtitleTimingFit::measure($facts, $video, $fps)->label;
        self::assertNotSame('', $label);
        self::assertStringNotContainsString('sync', strtolower($label));
        self::assertDoesNotMatchRegularExpression('/[.]$/', $label);
        self::assertStringNotContainsString(' %', $sentence);
        self::assertStringNotContainsString('in sync', $sentence);
        self::assertStringNotContainsString('synced', $sentence);
        self::assertStringNotContainsString('matches the video', $sentence);
        self::assertStringEndsWith('.', $sentence);
    }

    /**
     * Property: across made-up lengths and overruns, a named pair always brings the last cue
     * inside the video, and the video's frame rate is the pair's target.
     */
    public function testANamedPairAlwaysBringsTheLastCueInside(): void
    {
        mt_srand(20261128);
        for ($i = 0; $i < 2000; $i++) {
            $video = mt_rand(5, 180) * self::MINUTE + mt_rand(0, 59_999);
            $last = (int) ($video * (mt_rand(900, 1100) / 1000));
            $fps = [23.976, 24.0, 25.0, 29.97, null][mt_rand(0, 4)];
            $reading = SubtitleTimingFit::measure(self::facts(1_000, $last), $video, $fps);
            if ($reading->speed === null) {
                continue;
            }
            self::assertSame(SubtitleTimingKind::EndsAfterVideo, $reading->kind);
            self::assertLessThanOrEqual($video + SubtitleTimingFit::END_TOLERANCE_MS, (int) round($last * $reading->speed->factor(1.0)));
            self::assertNotNull($fps);
            self::assertEqualsWithDelta((float) ($reading->speed->rates()[1] ?? 0), $fps, 0.01);
        }
    }
}

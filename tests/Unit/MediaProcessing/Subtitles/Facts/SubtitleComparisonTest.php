<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonStatus;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The words of a timing comparison: each names the subtitle compared with, none says the
 * subtitle is in sync, and only an answer that moves the lines noticeably asks for a look and
 * fills in Basic Sync.
 */
final class SubtitleComparisonTest extends TestCase
{
    private const string ENGLISH = 'the English subtitle inside the video';

    /**
     * @return iterable<string, array{SubtitleComparison, string, string, bool, bool, bool}>
     */
    public static function answers(): iterable
    {
        yield 'late' => [
            self::found(-1400, SubtitleSpeed::None),
            'Runs 1.4 s late',
            'This subtitle is about 1.4 seconds late against the English subtitle inside the video. Moved 1.4 seconds earlier, 412 of its 450 spoken lines start within half a second of the same line there. Basic Sync opens with that offset filled in, so you can watch it on the video before you apply it.',
            true, false, false,
        ];
        yield 'early, paired by timing' => [
            self::found(2000, SubtitleSpeed::None, SubtitleTimingMethod::Timing),
            'Runs 2 s early',
            'This subtitle is about 2 seconds early against the English subtitle inside the video. Moved 2 seconds later, 412 of its 450 spoken lines start within half a second of a line there. Basic Sync opens with that offset filled in, so you can watch it on the video before you apply it.',
            true, false, false,
        ];
        yield 'lines up' => [
            self::found(-120, SubtitleSpeed::None),
            'Lines up',
            'The lines of this subtitle start within about 0.1 seconds of the English subtitle inside the video: 412 of its 450 spoken lines start within half a second of the same line there.',
            false, false, false,
        ];
        yield 'lines up exactly' => [
            self::found(30, SubtitleSpeed::None),
            'Lines up',
            'The lines of this subtitle start at the same moments as the English subtitle inside the video: 412 of its 450 spoken lines start within half a second of the same line there.',
            false, false, false,
        ];
        yield 'another speed' => [
            self::found(-1400, SubtitleSpeed::PalToFilm),
            'Speed 25 to 23.976',
            'This subtitle runs at another speed than the English subtitle inside the video. With the speed changed from 25 to 23.976 frames per second and the lines moved 1.4 seconds earlier, 412 of its 450 spoken lines start within half a second of the same line there. Basic Sync opens with that speed and offset filled in, so you can watch it on the video before you apply it.',
            true, false, false,
        ];
        yield 'another speed alone' => [
            self::found(100, SubtitleSpeed::FilmToPal),
            'Speed 23.976 to 25',
            'This subtitle runs at another speed than the English subtitle inside the video. With the speed changed from 23.976 to 25 frames per second, 412 of its 450 spoken lines start within half a second of the same line there. Basic Sync opens with that speed filled in, so you can watch it on the video before you apply it.',
            true, false, false,
        ];
        yield 'unsure' => [
            SubtitleComparison::of(new SubtitleTimingMatch(false, SubtitleTimingMethod::Timing, 900, SubtitleSpeed::None, 31, 450, 400, 0.1), self::ENGLISH, 'track:text:order:2', 5),
            'Timing unclear',
            'Tabularr compared this subtitle with the English subtitle inside the video, but no single offset lines up enough of their lines to say how far apart they are, which happens when the two were made for different cuts of the video or split their lines differently. Review plays it on the video, where you can judge its timing yourself.',
            false, false, true,
        ];
        yield 'too few lines' => [
            SubtitleComparison::of(SubtitleTimingMatch::tooFewLines(12, 400), self::ENGLISH, 'track:text:order:2', 5),
            'Too few lines',
            'Tabularr did not compare the timing of this subtitle with the English subtitle inside the video, because one of the two has fewer than 20 spoken lines. Review plays it on the video, where you can judge its timing yourself.',
            false, false, true,
        ];
        yield 'not compared yet' => [
            SubtitleComparison::pending(),
            'Timing check waiting',
            'Tabularr has not compared the timing of this subtitle with another subtitle of the video yet.',
            false, true, false,
        ];
        yield 'waiting for the extraction' => [
            SubtitleComparison::waiting(self::ENGLISH),
            'Timing check running',
            'Tabularr is extracting the English subtitle inside the video to compare the timing of this subtitle with it, and this row changes when that is done.',
            false, true, false,
        ];
    }

    /**
     * A video with no other subtitle to compare with shows nothing about the timing, because only
     * a comparison that ran has something to say, and most videos have no second subtitle.
     */
    public function testNothingToCompareWithShowsNothing(): void
    {
        $comparison = SubtitleComparison::noReference(5);

        self::assertFalse($comparison->shows());
        self::assertSame('', $comparison->label());
        self::assertSame('', $comparison->sentence());
        self::assertSame('', $comparison->syncNote());
        self::assertFalse($comparison->isPending(), 'The answer is kept, so the video is not looked at again on every request.');
        self::assertFalse($comparison->isNote());
        self::assertTrue(SubtitleComparison::pending()->shows());
    }

    #[DataProvider('answers')]
    public function testEachAnswerHasItsLabelAndSentence(SubtitleComparison $comparison, string $label, string $sentence, bool $warns, bool $pending, bool $note): void
    {
        self::assertSame($label, $comparison->label());
        self::assertSame($sentence, $comparison->sentence());
        self::assertSame($warns, $comparison->warns());
        self::assertSame($pending, $comparison->isPending());
        self::assertSame($note, $comparison->isNote());
        self::assertStringNotContainsStringIgnoringCase('in sync', $comparison->label() . ' ' . $comparison->sentence());
    }

    public function testOnlyAnAnswerThatMovesTheLinesFillsInBasicSync(): void
    {
        self::assertSame(['offset' => -1400, 'speed' => SubtitleSpeed::None], self::found(-1400, SubtitleSpeed::None)->basicSync());
        self::assertSame(['offset' => 0, 'speed' => SubtitleSpeed::FilmToPal], self::found(100, SubtitleSpeed::FilmToPal)->basicSync(), 'An offset too small to notice opens as none, as the sentence says only the speed is filled in.');
        self::assertSame(['offset' => -1400, 'speed' => SubtitleSpeed::PalToFilm], self::found(-1400, SubtitleSpeed::PalToFilm)->basicSync());
        self::assertNull(self::found(SubtitleComparison::NOTICEABLE_OFFSET_MS - 1, SubtitleSpeed::None)->basicSync());
        self::assertSame(SubtitleComparison::NOTICEABLE_OFFSET_MS, self::found(SubtitleComparison::NOTICEABLE_OFFSET_MS, SubtitleSpeed::None)->basicSync()['offset'] ?? null);
        self::assertNull(SubtitleComparison::of(new SubtitleTimingMatch(false, SubtitleTimingMethod::Text, -5000, SubtitleSpeed::None, 30, 450, 400, 0.2), self::ENGLISH, 'k', 5)->basicSync());
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function offsets(): iterable
    {
        yield 'a tenth' => [140, '0.1 seconds'];
        yield 'one' => [-1000, '1 second'];
        yield 'one and a half' => [1460, '1.5 seconds'];
        yield 'whole' => [-12_000, '12 seconds'];
        yield 'a minute and more' => [61_400, '1 minute 1 second'];
    }

    #[DataProvider('offsets')]
    public function testAnOffsetIsWordedToATenthOfASecond(int $ms, string $words): void
    {
        self::assertSame($words, SubtitleComparison::seconds($ms));
    }

    public function testOnlyASettledAnswerIsKept(): void
    {
        self::assertTrue(SubtitleComparisonStatus::Found->isSettled());
        self::assertTrue(SubtitleComparisonStatus::Unsure->isSettled());
        self::assertTrue(SubtitleComparisonStatus::NoReference->isSettled());
        self::assertFalse(SubtitleComparisonStatus::Pending->isSettled());
        self::assertFalse(SubtitleComparisonStatus::Waiting->isSettled());
    }

    private static function found(int $offset, SubtitleSpeed $speed, SubtitleTimingMethod $method = SubtitleTimingMethod::Text): SubtitleComparison
    {
        return SubtitleComparison::of(new SubtitleTimingMatch(true, $method, $offset, $speed, 412, 450, 430, 0.85), self::ENGLISH, 'track:text:order:2', 5);
    }
}

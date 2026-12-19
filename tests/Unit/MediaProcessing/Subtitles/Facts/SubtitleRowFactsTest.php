<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineCounts;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineGap;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTimingKind;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleTextLanguages;

/**
 * A row's facts as the approved mockup draws them, plans/mockups/new-subtitles-2026-11-28 in the
 * private notes, `lib.php`'s `timingFact()` and `cleanFact()`: one short label for each timing
 * kind and for the cleaner's count, with the whole sentence beside it.
 */
final class SubtitleRowFactsTest extends TestCase
{
    private const int MINUTE = 60_000;

    private static function facts(int $first, int $last, ?int $removals = 0, string $note = ''): SubtitleContentFacts
    {
        return new SubtitleContentFacts(400, $first, $last, $removals, $note, '');
    }

    /**
     * Each timing kind with its label, its sentence, whether it warns, whether it is pending, and
     * the speed its Basic Sync button opens.
     *
     * @return iterable<string, array{?SubtitleContentFacts, ?int, ?float, string, string, string, bool, bool, ?string}>
     */
    public static function timingKinds(): iterable
    {
        yield 'not read yet' => [null, 42 * self::MINUTE, 25.0,
            'not_read', 'Not read yet', 'Tabularr has not read the cues of this subtitle yet.', false, true, null];
        yield 'fits' => [self::facts(1_000, 41 * self::MINUTE + 22_000), 42 * self::MINUTE, 25.0,
            SubtitleTimingKind::Fits->value, 'Ends with video', 'The last cue ends 38 seconds before the video ends.', false, false, null];
        yield 'ends late' => [self::facts(1_000, 85 * self::MINUTE), 44 * self::MINUTE, 23.976,
            SubtitleTimingKind::EndsAfterVideo->value, 'Ends 41 min late', 'The last cue ends 41 minutes after the video ends.', true, false, null];
        yield 'frame rate' => [self::facts(1_000, 43 * self::MINUTE + 30_000), 42 * self::MINUTE, 25.0,
            SubtitleTimingKind::EndsAfterVideo->value, 'Speed 23.976 to 25',
            NameMark::fromStars('The last cue ends 1 minute 30 seconds after the video ends, as a subtitle timed for 23.976 frames per second does on a video of 25 frames per second. The speed 23.976 to 25 in *Basic Sync* changes that.'),
            true, false, '23.976_25'];
        yield 'starts after' => [self::facts(24 * self::MINUTE, 50 * self::MINUTE), 22 * self::MINUTE, 23.976,
            SubtitleTimingKind::StartsAfterVideo->value, 'Starts after video', 'The first cue starts 2 minutes after the video ends.', true, false, null];
        yield 'stops early' => [self::facts(1_000, 38 * self::MINUTE), 122 * self::MINUTE, 23.976,
            SubtitleTimingKind::EndsEarly->value, 'Stops at 31%',
            'The last cue ends 84 minutes before the video ends, so the cues reach only the first 31% of the video.', true, false, null];
        yield 'no cues' => [new SubtitleContentFacts(0, null, null, 0, '', ''), 42 * self::MINUTE, 25.0,
            SubtitleTimingKind::NoCues->value, 'No cues', 'The subtitle holds no cues.', true, false, null];
        yield 'video not measured' => [self::facts(1_000, 40 * self::MINUTE), null, null,
            SubtitleTimingKind::NoVideoLength->value, 'Video not measured',
            'Tabularr does not know the length of the video yet, so the cues were not measured against it.', false, true, null];
        yield 'cannot be read' => [new SubtitleContentFacts(0, null, null, null, 'The cleaner could not read this subtitle.', 'The file is not valid UTF-8, UTF-16, or a code page Tabularr knows.'), 42 * self::MINUTE, 25.0,
            SubtitleTimingKind::Unreadable->value, 'Cues unreadable',
            'Tabularr could not read the cues of this subtitle. The file is not valid UTF-8, UTF-16, or a code page Tabularr knows.', true, false, null];
    }

    #[DataProvider('timingKinds')]
    public function testEachTimingKindHasItsLabelAndSentence(?SubtitleContentFacts $facts, ?int $video, ?float $fps, string $kind, string $label, string $sentence, bool $warns, bool $pending, ?string $speed): void
    {
        $first = SubtitleRowFacts::describe($facts, $video, $fps, language: SubtitleTextLanguages::english())->facts()[0];

        self::assertSame(['kind' => $kind, 'label' => $label, 'sentence' => $sentence, 'warns' => $warns, 'pending' => $pending, 'speed' => $speed, 'notes' => false, 'offset' => null], $first);
    }

    /**
     * The cleaner's fact with its label, its sentence, and whether it warns.
     *
     * @return iterable<string, array{?int, string, string, string, bool}>
     */
    public static function cleanerCounts(): iterable
    {
        yield 'nothing to clean' => [0, '', 'Nothing to clean', 'The cleaner would remove no cues.', false];
        yield 'one cue' => [1, '', 'Ads found', 'The cleaner would remove 1 cue as an advertisement. Clean in Edit Subtitles removes it.', true];
        yield 'three cues' => [3, '', 'Ads found', 'The cleaner would remove 3 cues as advertisements. Clean in Edit Subtitles removes them.', true];
        yield 'thousands' => [1234, '', 'Ads found', 'The cleaner would remove 1,234 cues as advertisements. Clean in Edit Subtitles removes them.', true];
    }

    /**
     * A subtitle the cleaner did not run on, such as a WebVTT file, has no fact of the cleaner but
     * a muted Not all checked that says why, because the green check says that every check ran.
     */
    public function testACleanerThatDidNotRunIsNotAllChecked(): void
    {
        $sentence = 'The cleaner works on SRT and ASS subtitles, so it was not run on this WebVTT subtitle.';
        $facts = SubtitleRowFacts::describe(self::facts(1_000, 41 * self::MINUTE, null, $sentence), 42 * self::MINUTE, 25.0, language: SubtitleTextLanguages::english())->facts();

        self::assertCount(2, $facts);
        self::assertSame(['kind' => SubtitleRowFacts::NOT_ALL_CHECKED_KIND, 'label' => 'Not all checked', 'sentence' => $sentence, 'warns' => false, 'pending' => true, 'speed' => null, 'notes' => false, 'offset' => null], $facts[1]);
    }

    #[DataProvider('cleanerCounts')]
    public function testTheCleanersCountHasItsLabelAndSentence(?int $removals, string $note, string $label, string $sentence, bool $warns): void
    {
        $facts = SubtitleRowFacts::describe(self::facts(1_000, 41 * self::MINUTE, $removals, $note), 42 * self::MINUTE, 25.0, language: SubtitleTextLanguages::english())->facts();

        self::assertCount(2, $facts);
        self::assertSame(['kind' => SubtitleRowFacts::CLEAN_KIND, 'label' => $label, 'sentence' => $sentence, 'warns' => $warns, 'pending' => false, 'speed' => null, 'notes' => false, 'offset' => null], $facts[1]);
    }

    /** A row whose subtitle cannot be read, or has not been read, says so once and has no cleaner fact. */
    public function testAnUnreadOrUnreadableRowHasOneFact(): void
    {
        self::assertCount(1, SubtitleRowFacts::describe(null, 42 * self::MINUTE, 25.0, language: SubtitleTextLanguages::english())->facts());
        self::assertCount(1, SubtitleRowFacts::describe(new SubtitleContentFacts(0, null, null, null, '', 'It is not text.'), 42 * self::MINUTE, 25.0, language: SubtitleTextLanguages::english())->facts());
    }

    /** A comparison that found an offset is the row's second fact, asks for a look, and carries the Basic Sync change. */
    public function testAComparisonThatFoundAnOffsetCarriesItsBasicSyncChange(): void
    {
        $comparison = SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, -1400, SubtitleSpeed::None, 300, 320, 330, 0.9), 'the English subtitle inside the video', 'track:text:order:2', 5);

        $facts = SubtitleRowFacts::describe(self::facts(1_000, 41 * self::MINUTE, 0), 42 * self::MINUTE, 25.0, comparison: $comparison, language: SubtitleTextLanguages::english())->facts();

        self::assertSame(SubtitleRowFacts::COMPARE_KIND, $facts[1]['kind']);
        self::assertSame('Runs 1.4 s late', $facts[1]['label']);
        self::assertTrue($facts[1]['warns']);
        self::assertSame('none', $facts[1]['speed']);
        self::assertSame(-1400, $facts[1]['offset']);
        self::assertSame(SubtitleRowFacts::CLEAN_KIND, $facts[2]['kind']);
    }

    /** Once a comparison found its answer, the length's guess at a frame rate pair keeps its words but offers no Basic Sync of its own. */
    public function testAFoundComparisonTakesTheBasicSyncButtonFromTheLengthsGuess(): void
    {
        $long = self::facts(1_000, 43 * self::MINUTE + 30_000, 0);
        $comparison = SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, 0, SubtitleSpeed::FilmToPal, 300, 320, 330, 0.9), 'the English subtitle inside the video', 'k', 5);

        self::assertSame('23.976_25', SubtitleRowFacts::describe($long, 42 * self::MINUTE, 25.0, language: SubtitleTextLanguages::english())->facts()[0]['speed']);
        $facts = SubtitleRowFacts::describe($long, 42 * self::MINUTE, 25.0, comparison: $comparison, language: SubtitleTextLanguages::english())->facts();

        self::assertSame('Speed 23.976 to 25', $facts[0]['label']);
        self::assertNull($facts[0]['speed']);
        self::assertSame('23.976_25', $facts[1]['speed']);
    }

    /** A comparison not made yet keeps the row unread, so the page asks for it, and a settled one does not. */
    public function testAPendingComparisonKeepsTheRowUnread(): void
    {
        $facts = self::facts(1_000, 41 * self::MINUTE, 0);

        self::assertFalse(SubtitleRowFacts::describe($facts, 42 * self::MINUTE, 25.0, comparison: SubtitleComparison::pending(), language: SubtitleTextLanguages::english())->read);
        self::assertFalse(SubtitleRowFacts::describe($facts, 42 * self::MINUTE, 25.0, comparison: SubtitleComparison::waiting('the English subtitle inside the video'), language: SubtitleTextLanguages::english())->read);
        self::assertTrue(SubtitleRowFacts::describe($facts, 42 * self::MINUTE, 25.0, comparison: SubtitleComparison::noReference(5), language: SubtitleTextLanguages::english())->read);
        self::assertTrue(SubtitleRowFacts::describe($facts, 42 * self::MINUTE, 25.0, language: SubtitleTextLanguages::english())->read);
    }

    /** A video with no other subtitle gives the row no timing fact, because no comparison ran. */
    public function testNothingToCompareWithGivesNoComparisonFact(): void
    {
        $facts = SubtitleRowFacts::describe(self::facts(1_000, 41 * self::MINUTE, 0), 42 * self::MINUTE, 25.0, comparison: SubtitleComparison::noReference(5), language: SubtitleTextLanguages::english())->facts();

        self::assertNotContains(SubtitleRowFacts::COMPARE_KIND, array_column($facts, 'kind'));
        self::assertNotContains('', array_column($facts, 'label'));
    }

    /** A subtitle with no readable cues has no timing to compare, so it shows no comparison. */
    public function testASubtitleWithoutCuesShowsNoComparison(): void
    {
        $facts = SubtitleRowFacts::describe(new SubtitleContentFacts(0, null, null, 0, '', ''), 42 * self::MINUTE, 25.0, comparison: SubtitleComparison::noReference(5), language: SubtitleTextLanguages::english())->facts();

        self::assertNotContains(SubtitleRowFacts::COMPARE_KIND, array_column($facts, 'kind'));
    }
    /**
     * A comparison with the English track that found the subtitle in step, with what it counted
     * of the subtitle's lines.
     */
    private static function counted(SubtitleLineCounts $lines): SubtitleComparison
    {
        return SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, 0, SubtitleSpeed::None, 30, 31, 812, 0.9), 'the English subtitle inside the video', 'track:text:order:2', 5)->withLines($lines);
    }

    /**
     * @param list<array{kind: string, label: string, sentence: string, warns: bool, pending: bool, speed: ?string, notes: bool, offset: ?int}> $facts
     * @return array<string, array{label: string, sentence: string, warns: bool}>
     */
    private static function byKind(array $facts): array
    {
        $kinds = [];
        foreach ($facts as $fact) {
            $kinds[$fact['kind']] = ['label' => $fact['label'], 'sentence' => $fact['sentence'], 'warns' => $fact['warns']];
        }

        return $kinds;
    }

    /**
     * A subtitle nobody marked as forced whose lines stop early, with a subtitle in its language
     * that has many times its lines, says it may be forced in place of where it stops, because a
     * forced subtitle stops wherever its last sign is.
     */
    public function testAFewLinesBesideAFullSubtitleMayBeForcedInPlaceOfStopsAt(): void
    {
        $facts = self::byKind(SubtitleRowFacts::describe(self::facts(1_000, 38 * self::MINUTE), 122 * self::MINUTE, 23.976, comparison: self::counted(new SubtitleLineCounts(31, 812)), language: SubtitleTextLanguages::english())->facts());

        self::assertArrayNotHasKey(SubtitleTimingKind::EndsEarly->value, $facts, 'No Stops at.');
        self::assertFalse($facts[SubtitleTimingKind::EndsEarlyBySubtitle->value]['warns']);
        self::assertSame([
            'label' => 'May be forced',
            'sentence' => 'This subtitle has 31 spoken lines, and the subtitle track inside the video in its language has 812, so it may be a forced subtitle, which shows only signs and dialogue in another language. If it is one, Label in Edit Subtitles marks it as forced.',
            'warns' => true,
        ], $facts[SubtitleRowFacts::FORCED_KIND]);
    }

    /**
     * A subtitle that may be forced has too few lines for the timing comparison too, which May be
     * forced already says, so the row shows no second note that the comparison found too few lines.
     */
    public function testAComparisonWithTooFewLinesAddsNoNoteBesideMayBeForced(): void
    {
        $comparison = SubtitleComparison::of(SubtitleTimingMatch::tooFewLines(14, 477), 'the English subtitle inside the video', 'track:text:order:2', 5)->withLines(new SubtitleLineCounts(14, 477));
        $facts = self::byKind(SubtitleRowFacts::describe(self::facts(1_000, 120 * self::MINUTE), 122 * self::MINUTE, 23.976, comparison: $comparison, language: SubtitleTextLanguages::english())->facts());

        self::assertArrayHasKey(SubtitleRowFacts::FORCED_KIND, $facts);
        self::assertArrayNotHasKey(SubtitleRowFacts::COMPARE_KIND, $facts, 'No Too few lines beside May be forced.');
    }

    /**
     * A comparison that is not sure, Too few lines or Timing unclear, is a note only while the
     * audio has not checked the subtitle, because a check against the audio answers what the note
     * leaves open, whatever it found.
     */
    public function testAnUnsureComparisonIsANoteOnlyUntilTheAudioHasChecked(): void
    {
        $comparison = SubtitleComparison::of(SubtitleTimingMatch::tooFewLines(14, 477), 'the English subtitle inside the video', 'track:text:order:2', 5);
        $describe = static fn(bool $audioChecked): array => self::byKind(SubtitleRowFacts::describe(self::facts(1_000, 120 * self::MINUTE), 122 * self::MINUTE, 23.976, comparison: $comparison, language: SubtitleTextLanguages::english(), audioChecked: $audioChecked)->facts());

        self::assertSame('Too few lines', $describe(false)[SubtitleRowFacts::COMPARE_KIND]['label'] ?? null);
        self::assertArrayNotHasKey(SubtitleRowFacts::COMPARE_KIND, $describe(true));
    }

    /** A comparison that found an offset is a fact whether or not the audio has checked the subtitle. */
    public function testAComparisonThatFoundAnOffsetStaysAfterTheAudioCheck(): void
    {
        $comparison = SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, -1400, SubtitleSpeed::None, 300, 320, 330, 0.9), 'the English subtitle inside the video', 'track:text:order:2', 5);
        $facts = self::byKind(SubtitleRowFacts::describe(self::facts(1_000, 120 * self::MINUTE), 122 * self::MINUTE, 23.976, comparison: $comparison, language: SubtitleTextLanguages::english(), audioChecked: true)->facts());

        self::assertTrue($facts[SubtitleRowFacts::COMPARE_KIND]['warns'] ?? false);
    }

    /** A subtitle whose few lines spread over the whole video says it too, where the length alone said nothing. */
    public function testFewLinesOverTheWholeVideoMayBeForcedWithNoOtherSubtitle(): void
    {
        $facts = self::byKind(SubtitleRowFacts::describe(self::facts(1_000, 120 * self::MINUTE), 122 * self::MINUTE, 23.976, comparison: self::counted(new SubtitleLineCounts(48, null)), language: SubtitleTextLanguages::english())->facts());

        self::assertSame(SubtitleTimingKind::Fits->value, array_key_first($facts));
        self::assertSame(
            'This subtitle has 48 spoken lines over a video of 122 minutes, fewer than 2 a minute, so it may be a forced subtitle, which shows only signs and dialogue in another language. If it is one, Label in Edit Subtitles marks it as forced.',
            $facts[SubtitleRowFacts::FORCED_KIND]['sentence'],
        );
    }

    /** A subtitle marked forced, or one with as many lines as a full one, is never said to be forced. */
    public function testAMarkedOrFullSubtitleIsNotSaidToBeForced(): void
    {
        $marked = SubtitleRowFacts::describe(self::facts(1_000, 38 * self::MINUTE), 122 * self::MINUTE, 23.976, false, self::counted(new SubtitleLineCounts(31, 812)), language: SubtitleTextLanguages::english())->facts();
        $full = SubtitleRowFacts::describe(self::facts(1_000, 120 * self::MINUTE), 122 * self::MINUTE, 23.976, comparison: self::counted(new SubtitleLineCounts(800, 812)), language: SubtitleTextLanguages::english())->facts();
        $notCounted = SubtitleRowFacts::describe(self::facts(1_000, 38 * self::MINUTE), 122 * self::MINUTE, 23.976, comparison: self::counted(new SubtitleLineCounts(800)), language: SubtitleTextLanguages::english())->facts();

        self::assertArrayNotHasKey(SubtitleRowFacts::FORCED_KIND, self::byKind($marked));
        self::assertArrayNotHasKey(SubtitleRowFacts::FORCED_KIND, self::byKind($full));
        self::assertArrayHasKey(SubtitleTimingKind::EndsEarly->value, self::byKind($notCounted), 'A full subtitle that stops early still says where.');
    }

    public function testAStretchWithoutLinesSaysWhereAndHowManyTheOtherHas(): void
    {
        $one = new SubtitleLineCounts(700, 720, [new SubtitleLineGap(2_470_000, 2_692_000, 38)]);
        $three = new SubtitleLineCounts(600, 720, [
            new SubtitleLineGap(725_000, 870_000, 25),
            new SubtitleLineGap(1_200_000, 1_270_000, 21),
            new SubtitleLineGap(2_470_000, 2_692_000, 38),
            new SubtitleLineGap(4_000_000, 4_090_000, 22),
        ]);

        $fact = self::byKind(SubtitleRowFacts::describe(self::facts(1_000, 120 * self::MINUTE), 122 * self::MINUTE, 23.976, comparison: self::counted($one), language: SubtitleTextLanguages::english())->facts())[SubtitleRowFacts::GAP_KIND];
        $many = self::byKind(SubtitleRowFacts::describe(self::facts(1_000, 120 * self::MINUTE), 122 * self::MINUTE, 23.976, comparison: self::counted($three), language: SubtitleTextLanguages::english())->facts())[SubtitleRowFacts::GAP_KIND];

        self::assertSame(['label' => 'Lines missing 4 min', 'sentence' => 'This subtitle has no lines from 41:10 to 44:52, where the English subtitle inside the video has 38 spoken lines, so it may be missing the dialogue of that part.', 'warns' => true], $fact);
        self::assertSame('Lines missing 9 min', $many['label']);
        self::assertSame('This subtitle has no lines from 12:05 to 14:30, from 41:10 to 44:52, and from 1:06:40 to 1:08:10, where the English subtitle inside the video has 25, 38, and 22 spoken lines, so it may be missing the dialogue of those parts. It has 1 more such stretch.', $many['sentence']);
    }

    /** A subtitle that is forced, by its flag or by its few lines, has no lines in most of the video and is never said to lack them. */
    public function testAForcedSubtitleIsNeverSaidToLackLines(): void
    {
        $gaps = [new SubtitleLineGap(2_470_000, 2_692_000, 38)];
        $marked = SubtitleRowFacts::describe(self::facts(1_000, 120 * self::MINUTE), 122 * self::MINUTE, 23.976, false, self::counted(new SubtitleLineCounts(700, 720, $gaps)), language: SubtitleTextLanguages::english())->facts();
        $few = SubtitleRowFacts::describe(self::facts(1_000, 120 * self::MINUTE), 122 * self::MINUTE, 23.976, comparison: self::counted(new SubtitleLineCounts(40, 720, $gaps)), language: SubtitleTextLanguages::english())->facts();

        self::assertArrayNotHasKey(SubtitleRowFacts::GAP_KIND, self::byKind($marked));
        self::assertArrayNotHasKey(SubtitleRowFacts::GAP_KIND, self::byKind($few));
        self::assertArrayHasKey(SubtitleRowFacts::FORCED_KIND, self::byKind($few));
    }
}

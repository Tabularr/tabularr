<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFinding;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\NewSubtitleAlert;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Presenters\NewSubtitleRowText;
use PHPUnit\Framework\TestCase;

/**
 * The Alerts column of a New Subtitles row draws the row facts' own labels and sentences: what
 * asks for a look in the warning color, the cleaner's count in the info color, what Tabularr has
 * not measured yet muted, and a green check with what was measured when nothing asks for a look.
 */
final class NewSubtitleAlertsTest extends TestCase
{
    private const int EPISODE_MS = 2_560_000;

    public function testASubtitleThatEndsWithItsVideoAndNeedsNoCleaningShowsTheCheck(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0));

        self::assertTrue($alerts->isQuiet());
        self::assertTrue($alerts->read);
        self::assertStringContainsString('The cleaner would remove no cues.', $alerts->measured);
    }

    public function testTheCleanersCountIsAnInfoLabelWithItsSentence(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 2));

        self::assertSame([['Ads found', 'The cleaner would remove 2 cues as advertisements. Clean in Edit Subtitles removes them.', BadgeTone::Info, null]], self::shown($alerts));
    }

    public function testAnOverrunIsAWarningWithTheFactsOwnLabel(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(self::EPISODE_MS + 41 * 60_000, 0));

        self::assertSame('Ends 41 min late', self::shown($alerts)[0][0]);
        self::assertSame(BadgeTone::Warning, self::shown($alerts)[0][2]);
    }

    public function testAFrameRateOverrunNamesTheBasicSyncSpeedAsTheApprovedPageWritesIt(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts((int) (self::EPISODE_MS * 25 / 23.976), 0, 25.0));

        self::assertSame('Speed 23.976 to 25', self::shown($alerts)[0][0]);
        self::assertSame(SubtitleSpeed::from('23.976_25'), self::shown($alerts)[0][3]);
    }

    public function testASubtitleNotReadYetSaysSoMuted(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(null, self::EPISODE_MS, 23.976));

        self::assertFalse($alerts->read);
        self::assertSame([['Not read yet', SubtitleRowFacts::NOT_READ_YET, BadgeTone::Muted, null]], self::shown($alerts));
    }

    public function testAVideoThatChangedLeadsTheAlerts(): void
    {
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::VideoChanged, self::facts(2_522_000, 0));

        self::assertSame('Video changed', self::shown($alerts)[0][0]);
        self::assertSame(BadgeTone::Warning, self::shown($alerts)[0][2]);
        self::assertFalse($alerts->isQuiet());
    }

    /**
     * The strip of Edit Subtitles shows what asks for a look as the row labels it, and writes why
     * the row waits again as a sentence, so that alert is not among its labels.
     */
    public function testTheStripShowsWhatAsksForALookWithoutTheReason(): void
    {
        $new = NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 1));
        self::assertSame('', $new->reason);
        self::assertSame(['Ads found'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $new->asking()));

        $again = NewSubtitleAlerts::of(NewSubtitleReason::VideoChanged, self::facts(2_522_000, 1));
        self::assertSame(NewSubtitleRowText::VIDEO_CHANGED, $again->reason);
        self::assertSame(['Video changed', 'Ads found'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $again->alerts));
        self::assertSame(['Ads found'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $again->asking()));

        self::assertSame([], NewSubtitleAlerts::of(NewSubtitleReason::New, self::facts(2_522_000, 0))->asking());
    }

    /** What a further check of the content found is an info label after the cleaner's, with its count and example in the tooltip. */
    public function testAFurtherChecksFindingIsAnInfoLabel(): void
    {
        $content = new SubtitleContentFacts(400, 1_000, 2_522_000, 0, '', '', null, [new SubtitleContentFinding(SubtitleContentCheck::LongLines, 3, 'A line that runs on and on.')]);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe($content, self::EPISODE_MS, 23.976));

        self::assertSame(
            [['Long lines', '3 cues hold a line that is longer than the wrap length as Fix measures it, leaving out brackets, quotation marks, and music notes, such as "A line that runs on and on.". Fix in Edit Subtitles wraps them when Wrap Long Lines is on.', BadgeTone::Info, null]],
            self::shown($alerts),
        );
    }

    /**
     * A row whose subtitle ends late but whose lines match another subtitle of the video says so
     * in the late ending's tooltip, because the green check that holds that sentence otherwise is
     * not drawn beside an alert.
     */
    public function testALinedUpComparisonJoinsTheTooltipOfTheAlertThatShows(): void
    {
        $linedUp = self::comparison(0);
        $facts = SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, self::EPISODE_MS + 18 * 60_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: $linedUp);

        $shown = self::shown(NewSubtitleAlerts::of(NewSubtitleReason::New, $facts));

        self::assertCount(1, $shown);
        self::assertSame('Ends 18 min late', $shown[0][0]);
        self::assertStringEndsWith(' ' . $linedUp->sentence(), $shown[0][1]);
        self::assertStringContainsString('ends 18 minutes after', strtolower($shown[0][1]));
    }

    /** A quiet row keeps the lined-up sentence in the check's tooltip alone, and adds it to no alert. */
    public function testAQuietRowKeepsTheLinedUpSentenceInTheCheck(): void
    {
        $linedUp = self::comparison(0);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, 2_522_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: $linedUp));

        self::assertSame([], $alerts->alerts);
        self::assertStringContainsString($linedUp->sentence(), $alerts->measured);
    }

    /** A comparison that found the timing off is an alert of its own, so nothing is added to another. */
    public function testATimingThatIsOffAddsNothingToAnotherAlert(): void
    {
        $off = self::comparison(4_000);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, self::EPISODE_MS + 18 * 60_000, 0, '', ''), self::EPISODE_MS, 23.976, comparison: $off));

        self::assertCount(2, $alerts->alerts);
        self::assertStringNotContainsString($off->sentence(), $alerts->alerts[0]->sentence);
    }

    private static function comparison(int $offsetMs): SubtitleComparison
    {
        return SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, $offsetMs, SubtitleSpeed::None, 412, 450, 430, 0.85), 'English (track 2)', 'track:text:order:2', 5);
    }

    private static function facts(int $lastEndMs, int $clean, float $fps = 23.976): SubtitleRowFacts
    {
        return SubtitleRowFacts::describe(new SubtitleContentFacts(15, 60_000, $lastEndMs, $clean, '', ''), self::EPISODE_MS, $fps);
    }

    /** @return list<array{0: string, 1: string, 2: BadgeTone, 3: SubtitleSpeed|null}> */
    private static function shown(NewSubtitleAlerts $alerts): array
    {
        return array_map(static fn(NewSubtitleAlert $alert): array => [$alert->label, $alert->sentence, $alert->tone, $alert->speed], $alerts->alerts);
    }
}

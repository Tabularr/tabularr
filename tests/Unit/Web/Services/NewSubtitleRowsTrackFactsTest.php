<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTimingKind;
use App\Web\Presenters\NewSubtitleAlert;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Services\NewSubtitleRows;
use PHPUnit\Framework\TestCase;
use Tests\Support\Speech\SpeechCheckExamples;

/**
 * A subtitle track inside a video is measured from what MediaInfo read for it, its length and
 * its number of cues, as the approved page shows a track's timing beside a file's.
 */
final class NewSubtitleRowsTrackFactsTest extends TestCase
{
    private const int VIDEO_MS = 5_880_000;

    /**
     * A track that ends with its video fits it, and while its text is not read the row says that
     * the checks of its text have not run, in place of the green check, even with the audio in sync.
     */
    public function testATrackThatEndsWithItsVideoFitsItButIsNotAllChecked(): void
    {
        $facts = SubtitleRowFacts::describe(NewSubtitleRows::trackFacts(5_750_000, 812), self::VIDEO_MS, 23.976);

        self::assertSame(SubtitleTimingKind::Fits, $facts->timing?->kind);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, $facts, SpeechCheckExamples::late(40));
        self::assertFalse($alerts->isQuiet(), 'A track whose text is not read shows no green check.');
        self::assertSame(['Not all checked'], array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $alerts->alerts));
        self::assertSame(NewSubtitleRows::TRACK_NOT_CLEANED, $alerts->alerts[0]->sentence);
    }

    /**
     * A track whose read failed says so in its Not all checked tooltip, and when New Subtitles reads
     * it again, rather than that its text waits for the check against the audio, and the count of
     * its lines beside it says that the read failed too, rather than that the lines are not counted yet.
     */
    public function testATrackWhoseReadFailedSaysSoAndWhenItIsReadAgain(): void
    {
        $facts = SubtitleRowFacts::describe(NewSubtitleRows::trackFacts(2_750_000, 812, readFailed: true), self::VIDEO_MS, 23.976, comparison: SubtitleComparison::uncounted(), readFailed: NewSubtitleRows::TRACK_READ_FAILED_AGAIN);

        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, $facts, SpeechCheckExamples::late(40));
        $labels = array_map(static fn(NewSubtitleAlert $alert): string => $alert->label, $alerts->alerts);
        self::assertNotContains(SubtitleRowFacts::NOT_READ_LABEL, $labels);
        self::assertContains(SubtitleRowFacts::READ_FAILED_LABEL, $labels);
        self::assertContains('Not all checked', $labels);
        $sentences = array_map(static fn(NewSubtitleAlert $alert): string => $alert->sentence, $alerts->alerts);
        self::assertContains(NewSubtitleRows::TRACK_READ_FAILED, $sentences);
        self::assertContains(NewSubtitleRows::TRACK_READ_FAILED_AGAIN, $sentences);
        self::assertSame(
            NameMark::fromStars('Tabularr could not read the text of this track from the video, so the cleaner, the checks for long lines and text errors, and the language check have not run on it. *New Subtitles* reads it again once 5 minutes have passed since the read failed.'),
            NewSubtitleRows::TRACK_READ_FAILED,
        );
        self::assertSame(NameMark::fromStars('Tabularr could not read this track from the video. *New Subtitles* reads it again once 5 minutes have passed since the read failed.'), NewSubtitleRows::TRACK_READ_FAILED_AGAIN);
    }

    /** A track whose length MediaInfo does not know says that its read failed and when it is read again, rather than Not read yet. */
    public function testATrackWithNoLengthWhoseReadFailedSaysSo(): void
    {
        $facts = SubtitleRowFacts::describe(NewSubtitleRows::trackFacts(null, null, readFailed: true), self::VIDEO_MS, 23.976, readFailed: NewSubtitleRows::TRACK_READ_FAILED_AGAIN);

        self::assertSame([[SubtitleRowFacts::READ_FAILED_LABEL, NewSubtitleRows::TRACK_READ_FAILED_AGAIN]], array_map(static fn(array $fact): array => [$fact['label'], $fact['sentence']], $facts->facts()));
    }

    public function testATrackThatStopsEarlySaysWhere(): void
    {
        $facts = SubtitleRowFacts::describe(NewSubtitleRows::trackFacts(1_820_000, 240), self::VIDEO_MS, 23.976);

        self::assertSame('Stops at 30%', $facts->timing?->label);
    }

    public function testATrackMediaInfoReadNothingOfIsNotReadYet(): void
    {
        self::assertNull(NewSubtitleRows::trackFacts(null, null));
        self::assertFalse(SubtitleRowFacts::describe(NewSubtitleRows::trackFacts(null, null), self::VIDEO_MS, 23.976)->read);
    }

    /** A track MediaInfo counted no cue in, such as an empty Signs track, holds no cues, and nothing will read it later. */
    public function testATrackWithNoCuesSaysSo(): void
    {
        $facts = SubtitleRowFacts::describe(NewSubtitleRows::trackFacts(null, 0), self::VIDEO_MS, 23.976);

        self::assertTrue($facts->read);
        self::assertSame(SubtitleTimingKind::NoCues, $facts->timing?->kind);
    }

    /** A track with cues whose length MediaInfo did not read is not measured, rather than called empty. */
    public function testATrackWithCuesButNoLengthIsNotReadYet(): void
    {
        self::assertNull(NewSubtitleRows::trackFacts(null, 12));
    }
}

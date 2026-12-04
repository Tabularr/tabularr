<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTimingKind;
use App\Web\Presenters\NewSubtitleAlerts;
use App\Web\Services\NewSubtitleRows;
use PHPUnit\Framework\TestCase;

/**
 * A subtitle track inside a video is measured from what MediaInfo read for it, its length and
 * its number of cues, as the approved page shows a track's timing beside a file's.
 */
final class NewSubtitleRowsTrackFactsTest extends TestCase
{
    private const int VIDEO_MS = 5_880_000;

    public function testATrackThatEndsWithItsVideoShowsTheCheck(): void
    {
        $facts = SubtitleRowFacts::describe(NewSubtitleRows::trackFacts(5_750_000, 812), self::VIDEO_MS, 23.976);

        self::assertSame(SubtitleTimingKind::Fits, $facts->timing?->kind);
        $alerts = NewSubtitleAlerts::of(NewSubtitleReason::New, $facts);
        self::assertTrue($alerts->isQuiet());
        self::assertStringContainsString(NewSubtitleRows::TRACK_NOT_CLEANED, $alerts->measured);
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

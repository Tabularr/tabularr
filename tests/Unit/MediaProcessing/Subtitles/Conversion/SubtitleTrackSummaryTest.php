<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use PHPUnit\Framework\TestCase;

final class SubtitleTrackSummaryTest extends TestCase
{
    public function testItCopiesTheTracksNumberLanguageFormatAndTitle(): void
    {
        $track = new SubtitleTrack();
        $track->setId(3);
        $track->setLanguage('eng');
        $track->setExtension('ass');
        $track->setTitle('Signs');

        self::assertEquals(new SubtitleTrackSummary(3, 'eng', 'ass', 'Signs'), SubtitleTrackSummary::of($track));
    }

    /** An MP4 track's id is its place among the subtitles, so the summary names its stream order. */
    public function testTheStreamOrderNamesTheTrackWhenItIsKnown(): void
    {
        $track = new SubtitleTrack();
        $track->setId(0);
        $track->setStreamOrder(3);

        self::assertSame(3, SubtitleTrackSummary::of($track)->trackId);
    }

    /** The copy keeps the format the track had once the track itself is converted. */
    public function testTheCopyDoesNotFollowALaterChangeToTheTrack(): void
    {
        $track = new SubtitleTrack();
        $track->setExtension('vtt');
        $summary = SubtitleTrackSummary::of($track);

        $track->setExtension('srt');

        self::assertSame('vtt', $summary->format);
    }
}

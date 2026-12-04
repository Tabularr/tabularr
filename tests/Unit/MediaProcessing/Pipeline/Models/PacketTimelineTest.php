<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Models;

use App\MediaProcessing\Pipeline\Models\PacketTimeline;
use PHPUnit\Framework\TestCase;

/** Reads ffprobe packet lines into a duration, the worst timestamp break and the shortest track. */
final class PacketTimelineTest extends TestCase
{
    private const array STREAMS = ["stream,0,video\n", "stream,1,audio\n", "stream,2,subtitle\n", "format,2578.592000\n"];

    /** @param list<string> $packets */
    private static function timeline(array $packets, float $limit = 2.0, float $shortfall = 0.0): PacketTimeline
    {
        return PacketTimeline::fromCsvLines([...$packets, ...self::STREAMS], $limit, $shortfall);
    }

    public function testACleanFileHasItsDurationAndNoBreak(): void
    {
        $timeline = self::timeline([
            "packet,0,0.000000,0.041000\n", "packet,1,0.000000,0.032000\n",
            "packet,0,0.041000,0.041000\n", "packet,1,0.032000,0.032000\n",
        ]);

        self::assertSame(2578.592, $timeline->durationSeconds);
        self::assertNull($timeline->discontinuity);
    }

    public function testReorderedFramesDoNotCountAsBreaks(): void
    {
        $timeline = self::timeline([
            "packet,0,0.000000,0.042000\n", "packet,0,0.375000,0.041000\n", "packet,0,0.209000,0.042000\n",
            "packet,0,0.125000,0.042000\n", "packet,0,0.083000,0.042000\n", "packet,0,0.167000,0.041000\n",
            "packet,0,0.792000,0.041000\n",
        ]);

        self::assertNull($timeline->discontinuity);
    }

    public function testAVideoSkipIsReportedWithItsSizeAndPosition(): void
    {
        $timeline = self::timeline(["packet,0,630.000000,0.041000\n", "packet,0,642.441000,0.041000\n"]);

        self::assertSame('The timestamps of video stream 0 skip 12.4 s at 10:30.', $timeline->discontinuity);
    }

    public function testAnAudioJumpBackIsReported(): void
    {
        $timeline = self::timeline(["packet,1,90.000000,0.032000\n", "packet,1,60.000000,0.032000\n"]);

        self::assertSame('The timestamps of audio stream 1 jump back 30.0 s at 1:30.', $timeline->discontinuity);
    }

    public function testTheLargestBreakAcrossTracksIsTheOneReported(): void
    {
        $timeline = self::timeline([
            "packet,0,0.000000,0.041000\n", "packet,0,5.000000,0.041000\n",
            "packet,1,0.000000,0.032000\n", "packet,1,20.000000,0.032000\n",
        ]);

        self::assertSame('The timestamps of audio stream 1 skip 20.0 s at 0:00.', $timeline->discontinuity);
    }

    public function testABreakAtTheLimitIsAllowed(): void
    {
        self::assertNull(self::timeline(["packet,0,0.000000,0.000000\n", "packet,0,2.000000,0.000000\n"])->discontinuity);
    }

    public function testAHeldFrameIsCoveredByItsOwnDuration(): void
    {
        self::assertNull(self::timeline(["packet,0,0.000000,8.000000\n", "packet,0,8.000000,0.041000\n"])->discontinuity);
    }

    public function testSubtitleGapsAreNormal(): void
    {
        self::assertNull(self::timeline(["packet,2,10.000000,2.000000\n", "packet,2,600.000000,2.000000\n"])->discontinuity);
    }

    public function testPacketsWithoutATimestampAreSkipped(): void
    {
        self::assertNull(self::timeline(["packet,0,0.000000,0.041000\n", "packet,0,N/A,0.041000\n", "packet,0,0.041000,N/A\n"])->discontinuity);
    }

    public function testALimitOfZeroReadsOnlyTheDuration(): void
    {
        $timeline = self::timeline(["packet,0,0.000000,0.041000\n", "packet,0,600.000000,0.041000\n"], 0.0);

        self::assertNull($timeline->discontinuity);
        self::assertSame(2578.592, $timeline->durationSeconds);
    }

    public function testAnAudioTrackThatEndsEarlyIsNamed(): void
    {
        $timeline = self::timeline(["packet,0,2578.500000,0.041000\n", "packet,1,322.500000,0.032000\n"], 2.0, 5.0);

        self::assertSame('Audio stream 1 ends at 5:22 of 42:58.', $timeline->shortTrack);
        self::assertNull($timeline->discontinuity);
    }

    public function testTheTrackThatEndsFirstIsTheOneNamed(): void
    {
        $timeline = self::timeline(["packet,0,1000.000000,0.041000\n", "packet,1,300.000000,0.032000\n"], 2.0, 5.0);

        self::assertSame('Audio stream 1 ends at 5:00 of 42:58.', $timeline->shortTrack);
    }

    public function testATrackEndingWithinTheToleranceIsNotShort(): void
    {
        self::assertNull(self::timeline(["packet,0,2573.600000,0.041000\n", "packet,1,2578.500000,0.032000\n"], 2.0, 5.0)->shortTrack);
    }

    /** A forced subtitle track often ends minutes before the video, so it never counts. */
    public function testASubtitleTrackThatEndsEarlyIsNotShort(): void
    {
        self::assertNull(self::timeline(["packet,0,2578.500000,0.041000\n", "packet,2,322.500000,2.000000\n"], 2.0, 5.0)->shortTrack);
    }

    public function testAToleranceOfZeroSkipsTheShortTrackTest(): void
    {
        self::assertNull(self::timeline(["packet,0,10.000000,0.041000\n"], 2.0)->shortTrack);
    }

    /** Fundamentals of Photography S01E10 carries its cover as a one-frame MJPEG video track. */
    public function testAOneFrameVideoTrackIsAStillImageAndNotShort(): void
    {
        self::assertNull(PacketTimeline::fromCsvLines(["packet,0,2578.500000,0.041000\n", "packet,3,0.023000,N/A\n", "stream,0,video\n", "stream,3,video\n", "format,2578.592000\n"], 2.0, 5.0)->shortTrack);
    }

    public function testATwoFrameVideoTrackCanBeShort(): void
    {
        $lines = ["packet,0,10.000000,0.041000\n", "packet,0,10.041000,0.041000\n", "stream,0,video\n", "format,2578.592000\n"];

        self::assertSame('Video stream 0 ends at 0:10 of 42:58.', PacketTimeline::fromCsvLines($lines, 2.0, 5.0)->shortTrack);
    }

    public function testATrackEndCanBeCheckedWithoutTheGapTest(): void
    {
        $timeline = self::timeline(["packet,1,0.000000,0.032000\n", "packet,1,300.000000,0.032000\n"], 0.0, 5.0);

        self::assertNull($timeline->discontinuity);
        self::assertSame('Audio stream 1 ends at 5:00 of 42:58.', $timeline->shortTrack);
    }

    public function testWithoutADurationNoTrackIsShort(): void
    {
        self::assertNull(PacketTimeline::fromCsvLines(["packet,0,10.000000,0.041000\n", "stream,0,video\n", "format,N/A\n"], 2.0, 5.0)->shortTrack);
    }

    public function testAMissingDurationStaysUnknown(): void
    {
        self::assertNull(PacketTimeline::fromCsvLines(["format,N/A\n", "stream,0,video\n"], 2.0)->durationSeconds);
    }
}

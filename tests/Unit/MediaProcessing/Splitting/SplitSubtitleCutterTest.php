<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\SplitSegment;
use App\MediaProcessing\Splitting\SplitSubtitleCutter;
use App\MediaProcessing\Splitting\SplitSubtitleFile;
use PHPUnit\Framework\TestCase;

final class SplitSubtitleCutterTest extends TestCase
{
    public function testEachPartKeepsTheCuesOfItsStretchFromItsOwnStart(): void
    {
        $text = "1\n00:00:10,000 --> 00:00:12,000\nFirst.\n\n2\n00:00:50,000 --> 00:00:52,000\nLast of one.\n\n"
            . "3\n00:01:10,000 --> 00:01:12,500\nFirst of two.\n";

        $parts = $this->cut($text, 'srt', [0.0, 60.0], 120.0);

        self::assertSame([
            "1\n00:00:10,000 --> 00:00:12,000\nFirst.\n\n2\n00:00:50,000 --> 00:00:52,000\nLast of one.\n\n",
            "1\n00:00:10,000 --> 00:00:12,500\nFirst of two.\n",
        ], $parts);
    }

    public function testACueAcrossACutIsInBothPartsCutAtTheCut(): void
    {
        $text = "1\n00:00:59,000 --> 00:01:01,500\nAcross.\n";

        $parts = $this->cut($text, 'srt', [0.0, 60.0], 120.0);

        self::assertSame([
            "1\n00:00:59,000 --> 00:01:00,000\nAcross.\n",
            "1\n00:00:00,000 --> 00:00:01,500\nAcross.\n",
        ], $parts);
    }

    public function testAPartWithNoCueGetsNoText(): void
    {
        $text = "1\n00:00:10,000 --> 00:00:12,000\nOnly in one.\n";

        self::assertSame(["1\n00:00:10,000 --> 00:00:12,000\nOnly in one.\n", null], $this->cut($text, 'srt', [0.0, 60.0], 120.0));
    }

    public function testThreePartsFollowTheStartsFfmpegWrote(): void
    {
        $text = "WEBVTT\n\n00:20.000 --> 00:21.000\nA\n\n01:01.000 --> 01:02.000\nB\n\n02:05.000 --> 02:06.000\nC\n";

        $parts = $this->cut($text, 'vtt', [0.0, 60.5, 121.0], 180.0);

        self::assertSame([
            "WEBVTT\n\n00:20.000 --> 00:21.000\nA\n\n",
            "WEBVTT\n\n00:00.500 --> 00:01.500\nB\n\n",
            "WEBVTT\n\n00:04.000 --> 00:05.000\nC\n",
        ], $parts);
    }

    public function testAnAssTemplateCommentStaysInEveryPart(): void
    {
        $head = "[Script Info]\nScriptType: v4.00+\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Comment: 0,0:00:00.00,0:00:00.00,Default,,0,0,0,template,{\\k10}\n";
        $text = $head . "Dialogue: 0,0:00:10.00,0:00:12.00,Default,,0,0,0,,One\nDialogue: 0,0:01:10.00,0:01:12.00,Default,,0,0,0,,Two\n";

        $parts = $this->cut($text, 'ass', [0.0, 60.0], 120.0);

        self::assertSame($head . "Dialogue: 0,0:00:10.00,0:00:12.00,Default,,0,0,0,,One\n", $parts[0]);
        self::assertSame($head . "Dialogue: 0,0:00:10.00,0:00:12.00,Default,,0,0,0,,Two\n", $parts[1]);
    }

    public function testAFormatWithoutCueTimesCannotBeCut(): void
    {
        $cut = \Tests\Support\SplitSubtitleCutters::under(sys_get_temp_dir())->cut('{100}{200}Frames only.', 'sub', self::segments([0.0, 60.0], 120.0));

        self::assertTrue($cut->isFailure());
    }

    public function testATextWithNoCueTimesCannotBeCut(): void
    {
        $cut = \Tests\Support\SplitSubtitleCutters::under(sys_get_temp_dir())->cut("Just words.\n", 'srt', self::segments([0.0, 60.0], 120.0));

        self::assertTrue($cut->isFailure());
    }

    public function testTheSubtitlesBesideTheVideoAreFoundWithWhetherEachCanBeCut(): void
    {
        $files = SplitSubtitleCutter::filesBeside('/tv/Show/Show S01E01-E02.mkv', [
            'Show S01E01-E02.mkv',
            'Show S01E01-E02.en.srt',
            'Show S01E01-E02.de.forced.ass',
            'Show S01E01-E02.idx',
            'Show S01E01-E02.sub',
            'Show S01E01-E02.nfo',
            'Show S01E03.en.srt',
        ]);

        self::assertEquals([
            new SplitSubtitleFile('/tv/Show/Show S01E01-E02.en.srt', '.en.srt', true),
            new SplitSubtitleFile('/tv/Show/Show S01E01-E02.de.forced.ass', '.de.forced.ass', true),
            new SplitSubtitleFile('/tv/Show/Show S01E01-E02.idx', '.idx', true, '/tv/Show/Show S01E01-E02.sub'),
            new SplitSubtitleFile('/tv/Show/Show S01E01-E02.sub', '.sub', true, '/tv/Show/Show S01E01-E02.idx'),
        ], $files);
    }

    /**
     * @param list<float> $starts
     * @return list<string|null>
     */
    private function cut(string $text, string $extension, array $starts, float $duration): array
    {
        $cut = \Tests\Support\SplitSubtitleCutters::under(sys_get_temp_dir())->cut($text, $extension, self::segments($starts, $duration));
        self::assertTrue($cut->isSuccess(), $cut->getMessage());

        return $cut->getValue();
    }

    /**
     * @param list<float> $starts
     * @return list<SplitSegment>
     */
    private static function segments(array $starts, float $duration): array
    {
        $segments = [];
        foreach ($starts as $index => $start) {
            $end = $starts[$index + 1] ?? $duration;
            $segments[] = new SplitSegment('/tmp/part' . $index . '.mkv', '/tv/part' . $index . '.mkv', $start, $end - $start);
        }

        return $segments;
    }

    /** The times of a subtitle count from the start of the file, so a video that starts half a second after its sound moves each cut half a second later in it. */
    public function testASubtitleOfAVideoThatStartsAfterItsSoundIsCutHalfASecondLater(): void
    {
        $text = "1\n00:00:59,700 --> 00:01:00,400\nOne\n\n2\n00:01:00,500 --> 00:01:02,000\nTwo\n";
        $segments = [new SplitSegment('/tmp/a.mkv', '/tv/a.mkv', 0.0, 60.5, videoStart: 0.5), new SplitSegment('/tmp/b.mkv', '/tv/b.mkv', 60.0, 59.5, videoStart: 0.5)];
        $cut = \Tests\Support\SplitSubtitleCutters::under(sys_get_temp_dir())->cut($text, 'srt', $segments);

        self::assertTrue($cut->isSuccess(), $cut->getMessage());
        self::assertStringContainsString("00:00:59,700 --> 00:01:00,400\nOne", (string) $cut->getValue()[0]);
        self::assertStringNotContainsString('Two', (string) $cut->getValue()[0]);
        self::assertStringContainsString("00:00:00,000 --> 00:00:01,500\nTwo", (string) $cut->getValue()[1]);
        self::assertStringNotContainsString('One', (string) $cut->getValue()[1]);
    }

    /**
     * A part cut on keyframes starts on a picture a little before the time FFmpeg names, and shows it a little
     * after its own start, so a line of the file beside it stands where the same line inside it does.
     */
    public function testASubtitleBesideAPartCutOnKeyframesStandsOnItsPicture(): void
    {
        $text = "1\n00:00:24,000 --> 00:00:28,000\nAcross\n\n2\n00:00:30,000 --> 00:00:31,000\nTwo\n";
        $segments = [new SplitSegment('/tmp/a.mkv', '/tv/a.mkv', 0.0, 26.059), new SplitSegment('/tmp/b.mkv', '/tv/b.mkv', 26.059, 33.9, keyframeInFile: 26.0, pictureAt: 0.08)];
        $cutter = \Tests\Support\SplitSubtitleCutters::under(sys_get_temp_dir());
        $cut = $cutter->cut($text, 'srt', $segments);

        self::assertTrue($cut->isSuccess(), $cut->getMessage());
        self::assertStringContainsString("00:00:24,000 --> 00:00:26,000\nAcross", (string) $cut->getValue()[0]);
        self::assertStringContainsString("00:00:00,080 --> 00:00:02,080\nAcross", (string) $cut->getValue()[1]);
        self::assertStringContainsString("00:00:04,080 --> 00:00:05,080\nTwo", (string) $cut->getValue()[1]);
    }
}

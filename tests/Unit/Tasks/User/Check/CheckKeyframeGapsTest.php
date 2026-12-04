<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Check;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Streaming\MatroskaKeyframeFrames;
use App\Streaming\MatroskaKeyframeIndex;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Check\CheckKeyframeGaps;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\MatroskaClusterFixture;
use Tests\Support\Streaming\MatroskaFixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * CheckKeyframeGaps reads keyframes from files {@see MatroskaClusterFixture} assembles.
 *
 * The default file holds video keyframes at 0, 6.632 and 17.059 seconds, so its gaps are
 * 6.632 and 10.427 seconds. A limit between them flags one gap, which tells a strict
 * comparison from an inclusive one and a count from a flag.
 */
final class CheckKeyframeGapsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAGapOverTheLimitIsAMatchThatNamesTheLongestGap(): void
    {
        $outcome = $this->outcome($this->runTask(self::file(), ['max_gap_seconds' => 5]));

        self::assertTrue($outcome->matched);
        self::assertSame('Longest keyframe gap 10.4 s, over 5.0 s', $outcome->report?->summary);
        self::assertSame(
            ['Longest gap starts at 0:00:06', 'Keyframes: 3', 'Keyframe gap limit: 5.0 s'],
            $this->texts($outcome->report),
        );
        $tags = $outcome->report->details[3] ?? null;
        self::assertNotNull($tags);
        self::assertSame('Long gaps', $tags->label);
        self::assertSame(FileReportTagTone::Found, $tags->tone);
        self::assertSame([['text' => '2 gaps over 5.0 s', 'title' => '']], $tags->items);
    }

    public function testOnlyTheGapsOverTheLimitAreCounted(): void
    {
        $outcome = $this->outcome($this->runTask(self::file(), ['max_gap_seconds' => 8]));

        self::assertTrue($outcome->matched);
        self::assertSame([['text' => '1 gap over 8.0 s', 'title' => '']], $outcome->report?->details[3]->items);
    }

    public function testAGapEqualToTheLimitIsWithinIt(): void
    {
        $outcome = $this->outcome($this->runTask(self::file([0, 2000, 4000]), ['max_gap_seconds' => 2]));

        self::assertFalse($outcome->matched);
        self::assertSame('No keyframe gap over 2.0 s', $outcome->report?->summary);
    }

    public function testGapsWithinTheLimitAreNotAMatch(): void
    {
        $outcome = $this->outcome($this->runTask(self::file(), ['max_gap_seconds' => 11]));

        self::assertFalse($outcome->matched);
        self::assertFalse($outcome->isSkipped());
        self::assertSame('No keyframe gap over 11.0 s', $outcome->report?->summary);
        self::assertSame(
            ['Longest keyframe gap: 10.4 s', 'Longest gap starts at 0:00:06', 'Keyframes: 3', 'Keyframe gap limit: 11.0 s'],
            $this->texts($outcome->report),
        );
    }

    public function testTheLongestGapIsFoundWhereverItFalls(): void
    {
        $outcome = $this->outcome($this->runTask(
            self::file([0, 2000, 14000, 16000, 23000]),
            ['max_gap_seconds' => 5],
        ));

        self::assertSame('Longest keyframe gap 12.0 s, over 5.0 s', $outcome->report?->summary);
        self::assertSame('Longest gap starts at 0:00:02', $outcome->report->details[0]->text);
        self::assertSame([['text' => '2 gaps over 5.0 s', 'title' => '']], $outcome->report->details[3]->items);
    }

    public function testAPositionPastAnHourReadsAsHoursMinutesAndWholeSeconds(): void
    {
        $ticks = range(0, 3724000, 2000);
        $ticks[] = 3724500;
        $ticks[] = 3736500;
        $outcome = $this->outcome($this->runTask(self::file($ticks), ['max_gap_seconds' => 5]));

        self::assertSame('Longest keyframe gap 12.0 s, over 5.0 s', $outcome->report?->summary);
        self::assertSame('Longest gap starts at 1:02:04', $outcome->report->details[0]->text);
        self::assertSame('Keyframes: 1,865', $outcome->report->details[1]->text);
    }

    public function testTheDefaultLimitIsFifteenSeconds(): void
    {
        $outcome = $this->outcome($this->runTask(self::file([0, 15000, 30500])));

        self::assertSame(15.0, CheckKeyframeGaps::DEFAULT_MAX_GAP_SECONDS);
        self::assertSame('Longest keyframe gap 15.5 s, over 15.0 s', $outcome->report?->summary);
        self::assertSame([['text' => '1 gap over 15.0 s', 'title' => '']], $outcome->report->details[3]->items);
    }

    /** The option says why a long gap matters, so a person knows what the limit protects. */
    public function testTheLimitSaysThatLongGapsDelayPlaybackAndSlowSeeking(): void
    {
        $description = '';
        foreach ((new \ReflectionClass(CheckKeyframeGaps::class))->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance()->optionsSchema as $field) {
            if (is_array($field) && ($field['key'] ?? '') === 'max_gap_seconds') {
                $description = Cast::toString($field['description'] ?? '');
            }
        }

        self::assertStringContainsString('make playback start late', $description);
        self::assertStringContainsString('seeking and scrubbing slow', $description);
    }

    public function testALimitUnderHalfASecondRunsAsHalfASecond(): void
    {
        $outcome = $this->outcome($this->runTask(self::file([0, 400, 900]), ['max_gap_seconds' => 0]));

        self::assertSame('No keyframe gap over 0.5 s', $outcome->report?->summary);
    }

    public function testAMatchIsLoggedAtDebugUnderTheTaskCategory(): void
    {
        $result = $this->runTask(self::file(), ['max_gap_seconds' => 5]);

        self::assertTrue($result->isSuccess());
        self::assertSame('Keyframe gaps over the limit.', $result->getMessage());
        self::assertSame(LogLevel::Debug, $result->getLogLevel());
        self::assertNotNull($result->getCategory());
    }

    /** mkvmerge's `--cues 0:all` cues every frame, which must not turn every gap into one frame. */
    public function testACueOnEveryFrameLeavesTheGapsBetweenKeyframes(): void
    {
        $outcome = $this->outcome($this->runTask(self::file(cueEveryFrame: true), ['max_gap_seconds' => 5]));

        self::assertTrue($outcome->matched);
        self::assertSame('Longest keyframe gap 10.4 s, over 5.0 s', $outcome->report?->summary);
        self::assertSame('Keyframes: 3', $outcome->report->details[1]->text);
    }

    /** A muxer that cues fewer keyframes than it writes must not show a gap that is not there. */
    public function testAKeyframeWithoutACueStillSplitsItsGap(): void
    {
        $clusters = MatroskaClusterFixture::keyframesAt([0, 6632, 17059], uncued: [1]);
        $outcome = $this->outcome($this->runTask(MatroskaClusterFixture::bytes($clusters), ['max_gap_seconds' => 11]));

        self::assertFalse($outcome->matched);
        self::assertSame('No keyframe gap over 11.0 s', $outcome->report?->summary);
    }

    public function testAFileWithoutCuesIsMeasured(): void
    {
        $clusters = MatroskaClusterFixture::keyframesAt([0, 12000], uncued: [0, 1]);

        self::assertSame('Longest keyframe gap 12.0 s, over 5.0 s', $this->outcome($this->runTask(MatroskaClusterFixture::bytes($clusters), ['max_gap_seconds' => 5]))->report?->summary);
    }

    public function testAFileThatIsNotMatroskaIsSkipped(): void
    {
        $result = $this->runTask('RIFF....AVI LIST');
        $outcome = $this->outcome($result);

        self::assertTrue($outcome->isSkipped());
        self::assertFalse($outcome->matched);
        self::assertSame('The file has no Matroska video track', $outcome->report?->summary);
        self::assertSame('Keyframe gap check skipped: no Matroska video track.', $result->getMessage());
        self::assertSame(LogLevel::Verbose, $result->getLogLevel());
    }

    public function testAFileWithoutAVideoTrackIsSkipped(): void
    {
        $outcome = $this->outcome($this->runTask(MatroskaFixture::bytes(withSeekHead: true, withVideoTrack: false)));

        self::assertSame('The file has no Matroska video track', $outcome->report?->summary);
    }

    public function testALacedVideoBlockIsSkipped(): void
    {
        $result = $this->runTask(MatroskaClusterFixture::bytes([['ticks' => 0, 'blocks' => [
            ['track' => MatroskaClusterFixture::VIDEO, 'offset' => 0, 'bytes' => 500, 'key' => true],
            ['track' => MatroskaClusterFixture::VIDEO, 'offset' => 42, 'bytes' => 80, 'laced' => true],
        ]]]));

        self::assertSame('A video frame could not be read', $this->outcome($result)->report?->summary);
        self::assertSame('Keyframe gap check skipped: a video block is laced or a cluster has no size.', $result->getMessage());
    }

    public function testASingleKeyframeIsSkipped(): void
    {
        $result = $this->runTask(self::file([0]));
        $outcome = $this->outcome($result);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The video has fewer than 2 keyframes', $outcome->report?->summary);
        self::assertSame('Keyframe gap check skipped: too few keyframes to measure a gap.', $result->getMessage());
        self::assertSame(LogLevel::Verbose, $result->getLogLevel());
    }

    public function testAFileThatCannotBeOpenedFailsWithTheReason(): void
    {
        $result = $this->runTask(null);

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('Could not read the video', $result->getMessage());
        self::assertStringStartsWith('Could not open the file: ', $result->getCause()?->getMessage() ?? '');
    }

    /** A Segment of unknown size is read to the end of the file, so the cut cluster is found by the walk. */
    public function testAClusterPastTheEndOfTheFileFailsWithTheReason(): void
    {
        $bytes = self::file();
        self::assertSame("\x18\x53\x80\x67\x01", substr($bytes, 16, 5));
        $bytes = substr_replace($bytes, "\xFF\xFF\xFF\xFF\xFF\xFF\xFF", 21, 7);
        $result = $this->runTask(substr($bytes, 0, (int) strrpos($bytes, "\x1F\x43\xB6\x75") + 20));

        self::assertTrue($result->isParsingFailure());
        self::assertSame('Could not read the video', $result->getMessage());
        self::assertMatchesRegularExpression('/^A Cluster at byte [\d,]+ runs past the end of the file$/', $result->getCause()?->getMessage() ?? '');
    }

    public function testTwoKeyframesAreEnoughToMeasure(): void
    {
        $outcome = $this->outcome($this->runTask(self::file([0, 12000]), ['max_gap_seconds' => 5]));

        self::assertTrue($outcome->matched);
        self::assertSame('Longest keyframe gap 12.0 s, over 5.0 s', $outcome->report?->summary);
        self::assertSame('Longest gap starts at 0:00:00', $outcome->report->details[0]->text);
        self::assertSame('Keyframes: 2', $outcome->report->details[1]->text);
    }

    /**
     * Clusters holding one keyframe each, cued as mkvmerge cues them unless asked otherwise.
     *
     * @param list<int> $keyframeTicks
     */
    private static function file(array $keyframeTicks = [0, 6632, 17059], bool $cueEveryFrame = false): string
    {
        return MatroskaClusterFixture::bytes(MatroskaClusterFixture::keyframesAt($keyframeTicks), cueEveryFrame: $cueEveryFrame);
    }

    /**
     * Runs the task on the bytes, or on a missing file for null.
     *
     * @param array<string, mixed> $options
     * @return Result<mixed>
     */
    private function runTask(?string $bytes, array $options = []): Result
    {
        $path = $this->createTemporaryDirectory('keyframe-gaps') . '/file.mkv';
        if ($bytes !== null) {
            file_put_contents($path, $bytes);
        }
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $logger = self::createStub(LoggerInterface::class);
        $task = new CheckKeyframeGaps($config, $logger, new ResultHandler($logger), new MatroskaKeyframeIndex($logger), new MatroskaKeyframeFrames($logger), $taskRunOptions);

        return $task->processItem(new TaskRunFile($path));
    }

    /** @param Result<mixed> $result */
    private function outcome(Result $result): ProcessOutcome
    {
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /** @return list<string> */
    private function texts(?FileReport $report): array
    {
        self::assertNotNull($report);
        $texts = [];
        foreach ($report->details as $detail) {
            if ($detail->kind === FileReportDetail::TEXT) {
                $texts[] = $detail->text;
            }
        }

        return $texts;
    }
}

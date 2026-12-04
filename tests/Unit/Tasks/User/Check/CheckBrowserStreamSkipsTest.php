<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Check;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Streaming\MatroskaKeyframeFrames;
use App\Streaming\MatroskaKeyframeIndex;
use App\Streaming\PlexWebSegmentDrops;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Check\CheckBrowserStreamSkips;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\MatroskaClusterFixture;
use Tests\Support\Streaming\MatroskaFixture;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * CheckBrowserStreamSkips reads files {@see MatroskaClusterFixture} assembles at real frame sizes.
 *
 * The keyframes at 12.179, 22.189 and 32.199 seconds carry the byte counts of an episode
 * whose segment at 21.98 seconds Chrome dropped. The last keyframe ends no segment, so it is
 * never judged.
 */
final class CheckBrowserStreamSkipsTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\RunsTaskSearchQuery;

    private const array EPISODE = [[12179, 269006, 11405], [22189, 246264, 33278], [32199, 229807, 18404]];

    public function testASkipIsAMatchThatNamesItsPositionAndLength(): void
    {
        $result = $this->runTask(self::file(self::EPISODE));
        $outcome = $this->outcome($result);

        self::assertTrue($outcome->matched);
        self::assertSame('1 stream skip found, 10.0 s in all, over the limit of 0', $outcome->report?->summary);
        self::assertSame('First skip at 0:00:21', $outcome->report->details[0]->text);
        self::assertSame('Keyframes: 3', $outcome->report->details[1]->text);
        self::assertSame('Stream skip limit: 0', $outcome->report->details[2]->text);
        $tags = $outcome->report->details[3];
        self::assertSame(FileReportDetail::TAGS, $tags->kind);
        self::assertSame('Skips', $tags->label);
        self::assertSame(FileReportTagTone::Found, $tags->tone);
        self::assertSame([['text' => '0:00:21 for 10.0 s', 'title' => '']], $tags->items);
        self::assertCount(4, $outcome->report->details);
        self::assertSame('Plex Web skips predicted.', $result->getMessage());
        self::assertSame(LogLevel::Debug, $result->getLogLevel());
        self::assertNotNull($result->getCategory());
    }

    public function testAFileWithoutSkipsIsUnchanged(): void
    {
        $episode = self::EPISODE;
        $episode[1][2] = 100;
        $outcome = $this->outcome($this->runTask(self::file($episode)));

        self::assertFalse($outcome->matched);
        self::assertFalse($outcome->isSkipped());
        self::assertSame('No stream skips found across 3 keyframes', $outcome->report?->summary);
    }

    public function testSkipsWithinTheLimitAreListedWithoutAMatch(): void
    {
        $outcome = $this->outcome($this->runTask(self::file(self::EPISODE), ['max_skips' => 1]));

        self::assertFalse($outcome->matched);
        self::assertFalse($outcome->isSkipped());
        self::assertSame('1 stream skip found, 10.0 s in all, within the limit of 1', $outcome->report?->summary);
        self::assertSame('Stream skip limit: 1', $outcome->report->details[2]->text);
        self::assertSame(FileReportTagTone::Fact, $outcome->report->details[3]->tone);
        self::assertSame([['text' => '0:00:21 for 10.0 s', 'title' => '']], $outcome->report->details[3]->items);
    }

    public function testMoreSkipsThanTheLimitAreAMatch(): void
    {
        $episode = self::EPISODE;
        array_splice($episode, 2, 0, [[32199, 246264, 33278]]);
        $episode[3][0] = 42209;
        $outcome = $this->outcome($this->runTask(self::file($episode), ['max_skips' => 1]));

        self::assertTrue($outcome->matched);
        self::assertSame('2 stream skips found, 20.0 s in all, over the limit of 1', $outcome->report?->summary);
    }

    /** The report names the limit it applied, so a negative one shows as 0 rather than as given. */
    public function testANegativeLimitCountsAsNone(): void
    {
        $outcome = $this->outcome($this->runTask(self::file(self::EPISODE), ['max_skips' => -3]));

        self::assertTrue($outcome->matched);
        self::assertSame('Stream skip limit: 0', $outcome->report?->details[2]->text);
    }

    public function testOnlyTheFirstTwentySkipsAreListed(): void
    {
        // The first keyframe opens the first segment, which is never judged.
        $keyframes = [[12179, 1000, 100]];
        for ($i = 0; $i < 23; $i++) {
            $keyframes[] = [22189 + $i * 10010, 246264, 33278];
        }
        $outcome = $this->outcome($this->runTask(self::file($keyframes)));

        self::assertSame('22 stream skips found, 220.2 s in all, over the limit of 0', $outcome->report?->summary);
        self::assertCount(20, $outcome->report->details[3]->items);
        self::assertSame('0:03:32 for 10.0 s', $outcome->report->details[3]->items[19]['text']);
        self::assertSame('2 more skips not listed', $outcome->report->details[4]->text);
    }

    public function testAVideoThatIsNotHevcIsSkipped(): void
    {
        $this->assertSkipped(self::file(self::EPISODE, codecId: 'V_MPEG4/ISO/AVC'), 'The video is not HEVC', 'the video codec is V_MPEG4/ISO/AVC');
    }

    /** mkvmerge's `--cues 0:all` cues every frame, and only the keyframe flags say which start a segment. */
    public function testACueOnEveryFrameLeavesTheSkipsAsTheKeyframesMakeThem(): void
    {
        $outcome = $this->outcome($this->runTask(self::file(self::EPISODE, cueEveryFrame: true)));

        self::assertSame('1 stream skip found, 10.0 s in all, over the limit of 0', $outcome->report?->summary);
        self::assertSame('Keyframes: 3', $outcome->report->details[1]->text);
    }

    /** A muxer that cues fewer keyframes than it writes still has every keyframe start its segment. */
    public function testAKeyframeWithoutACueStillStartsItsSegment(): void
    {
        $outcome = $this->outcome($this->runTask(self::file(self::EPISODE, uncued: [1])));

        self::assertSame('1 stream skip found, 10.0 s in all, over the limit of 0', $outcome->report?->summary);
        self::assertSame('First skip at 0:00:21', $outcome->report->details[0]->text);
    }

    public function testAFileThatIsNotMatroskaIsSkipped(): void
    {
        $this->assertSkipped('RIFF....AVI LIST', 'The file has no Matroska video track', 'no Matroska video track');
    }

    public function testAFileWithoutAVideoTrackIsSkipped(): void
    {
        $this->assertSkipped(MatroskaFixture::bytes(withSeekHead: true, withVideoTrack: false), 'The file has no Matroska video track', 'no Matroska video track');
    }

    public function testAFileThatCannotBeOpenedFailsWithTheReason(): void
    {
        $result = $this->runTask(null);

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('Could not read the video', $result->getMessage());
        self::assertStringStartsWith('Could not open the file: ', $result->getCause()?->getMessage() ?? '');
    }

    public function testAnEncodedVideoTrackIsSkipped(): void
    {
        $this->assertSkipped(self::file(self::EPISODE, contentEncoded: true), 'The video track is compressed inside the file', 'the video track has content encodings');
    }

    public function testAFileWithoutAFrameRateIsSkipped(): void
    {
        $this->assertSkipped(self::file(self::EPISODE, defaultDurationNs: null), 'The file does not state a frame rate', 'the video track has no default duration');
    }

    public function testALacedVideoBlockIsSkipped(): void
    {
        $bytes = MatroskaClusterFixture::bytes([['ticks' => 0, 'blocks' => [
            ['track' => MatroskaClusterFixture::VIDEO, 'offset' => 0, 'bytes' => 500, 'key' => true],
            ['track' => MatroskaClusterFixture::VIDEO, 'offset' => 42, 'bytes' => 80, 'laced' => true],
        ]]]);

        $this->assertSkipped($bytes, 'A video frame could not be read', 'a video block is laced or a cluster has no size');
    }

    /**
     * One cluster per keyframe, each with five leading frames and one frame after it.
     *
     * The keyframes at the $uncued positions get no cue, and $cueEveryFrame cues every frame.
     *
     * @param list<array{int, int, int}> $keyframes tick, keyframe bytes and next frame bytes
     * @param list<int> $uncued
     */
    private static function file(
        array $keyframes,
        string $codecId = 'V_MPEGH/ISO/HEVC',
        ?int $defaultDurationNs = 41708333,
        bool $contentEncoded = false,
        bool $cueEveryFrame = false,
        array $uncued = [],
    ): string {
        $clusters = [];
        foreach ($keyframes as $position => [$ticks, $bytes, $next]) {
            $keyframe = ['track' => MatroskaClusterFixture::VIDEO, 'offset' => 0, 'bytes' => $bytes, 'key' => true];
            if (in_array($position, $uncued, true)) {
                $keyframe['cue'] = false;
            }
            $blocks = [$keyframe];
            foreach ([-209, -167, -125, -83, -42] as $k => $offset) {
                $blocks[] = ['track' => MatroskaClusterFixture::VIDEO, 'offset' => $offset, 'bytes' => $k === 0 ? $next : 500];
            }
            $blocks[] = ['track' => MatroskaClusterFixture::VIDEO, 'offset' => 42, 'bytes' => 500];
            $clusters[] = ['ticks' => $ticks, 'blocks' => $blocks];
        }

        return MatroskaClusterFixture::bytes($clusters, codecId: $codecId, codecPrivateBytes: 2491, defaultDurationNs: $defaultDurationNs, contentEncoded: $contentEncoded, color: [1, 1, 1], cueEveryFrame: $cueEveryFrame);
    }

    private function assertSkipped(string $bytes, string $summary, string $reason): void
    {
        $result = $this->runTask($bytes);
        $outcome = $this->outcome($result);

        self::assertTrue($outcome->isSkipped());
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame('Plex Web skip check skipped: ' . $reason . '.', $result->getMessage());
        self::assertSame(LogLevel::Verbose, $result->getLogLevel());
    }

    /** The run finds its files with the task's own query rather than a disk walk. */
    public function testTheTaskFindsItsFilesWithItsOwnQuery(): void
    {
        self::assertSame(\App\Tasks\Batch\Models\SearchMode::QUERY, $this->task([])->getDefaultSearchMode());
    }

    /**
     * Discovery keeps the live files under the run's folders with an HEVC video track, also
     * behind another video track, and leaves out every other codec.
     */
    public function testTheQueryKeepsLiveHevcFilesUnderTheFolders(): void
    {
        $paths = self::searchQueryPaths($this->task(['directories' => ['/library/Show']])->getSearchQuery(), <<<SQL
            CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT, deleted_at TEXT);
            CREATE INDEX idx_media_files_path_range ON media_files(file_path) WHERE deleted_at IS NULL;
            CREATE TABLE mediainfo_video_tracks (media_file_id INTEGER, codec_id TEXT, format TEXT);
            INSERT INTO media_files VALUES
            (1, '/library/Show/A.mkv', NULL), (2, '/library/Show/B.mkv', NULL), (3, '/library/Show/C.mkv', NULL),
            (4, '/library/Show/D.mkv', 'deleted'), (5, '/library/Other/E.mkv', NULL), (6, '/library/Show/F.mkv', NULL),
            (7, '/library/Show/G.mp4', NULL);
            INSERT INTO mediainfo_video_tracks VALUES
            (1, 'V_MPEGH/ISO/HEVC', 'HEVC'), (2, 'V_MPEG4/ISO/AVC', 'AVC'),
            (3, 'V_MJPEG', 'V_MJPEG'), (3, 'V_MPEGH/ISO/HEVC', 'HEVC'),
            (4, 'V_MPEGH/ISO/HEVC', 'HEVC'), (5, 'V_MPEGH/ISO/HEVC', 'HEVC'), (7, 'hvc1', 'HEVC');
            SQL);

        self::assertSame(['/library/Show/A.mkv', '/library/Show/C.mkv'], $paths);
    }

    /** @param array<string, mixed> $runOptions */
    private function task(array $runOptions): CheckBrowserStreamSkips
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(\Tests\Support\RunOptionsFactory::with($runOptions));
        $logger = self::createStub(LoggerInterface::class);

        return new CheckBrowserStreamSkips(
            $config,
            $logger,
            new ResultHandler($logger),
            new MatroskaKeyframeIndex($logger),
            new MatroskaKeyframeFrames($logger),
            new PlexWebSegmentDrops(),
            new TaskRunOptions(),
            LiveFileQueryFactory::create($runOptions),
        );
    }

    /**
     * Runs the task on the bytes, or on a missing file for null.
     *
     * @param array<string, mixed> $options
     * @return Result<mixed>
     */
    private function runTask(?string $bytes, array $options = []): Result
    {
        $path = $this->createTemporaryDirectory('browser-stream-skips') . '/file.mkv';
        if ($bytes !== null) {
            file_put_contents($path, $bytes);
        }
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $logger = self::createStub(LoggerInterface::class);
        $task = new CheckBrowserStreamSkips(
            $config,
            $logger,
            new ResultHandler($logger),
            new MatroskaKeyframeIndex($logger),
            new MatroskaKeyframeFrames($logger),
            new PlexWebSegmentDrops(),
            $taskRunOptions,
            LiveFileQueryFactory::create(),
        );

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
}

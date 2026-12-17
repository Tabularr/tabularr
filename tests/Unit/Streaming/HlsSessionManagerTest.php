<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Streaming\FfmpegCapabilities;
use App\Streaming\HlsFfmpegCommandBuilder;
use App\Streaming\HlsPlaylistBuilder;
use App\Streaming\HlsProcessSupervisor;
use App\Streaming\HlsSegmentLayout;
use App\Streaming\HlsSessionManager;
use App\Streaming\HlsSubject;
use App\Streaming\HlsVideoMode;
use App\Streaming\MatroskaKeyframeFrames;
use App\Streaming\MatroskaKeyframeIndex;
use App\Streaming\Mp4KeyframeIndex;
use App\Streaming\SourceFacts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\FakeHlsProcessSupervisor;
use Tests\Support\Streaming\MatroskaClusterFixture;
use Tests\Support\Streaming\MatroskaFixture;
use Tests\Support\Streaming\Mp4Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * Session identity and the query-param parsing that feeds it.
 *
 * The playlist text, the ffmpeg command, the detached process and the keyframe
 * probe each have their own test class.
 */
final class HlsSessionManagerTest extends TestCase
{
    use \Tests\Support\Streaming\AnswersSourceProbes;
    use CreatesTemporaryDirectories;

    private HlsSessionManager $manager;

    protected function setUp(): void
    {
        // Real collaborators, not mocks. None of the methods left on the
        // manager calls them, so they are inert here. They are also final,
        // which PHPUnit cannot mock.
        $this->manager = new HlsSessionManager(
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new HlsPlaylistBuilder(),
            new HlsFfmpegCommandBuilder(self::createStub(FfmpegCapabilities::class), ToolPaths::offPath()),
            new HlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class))),
            new MatroskaKeyframeIndex(self::createStub(LoggerInterface::class)),
            new Mp4KeyframeIndex(self::createStub(LoggerInterface::class)),
            self::sourceProbe(),
            new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    public function testPreparationKeepsTheClaimedLockWhileCleaningOldFiles(): void
    {
        $sessionDir = $this->createTemporaryDirectory('hls_prepare_lock');
        $lockPath = $sessionDir . '/.hls.lock';
        file_put_contents($lockPath, 'ts:' . time());
        $inode = fileinode($lockPath);
        file_put_contents($sessionDir . '/old-segment.ts', 'old');
        // The fake records the launch instead of starting ffmpeg. A configured path that does
        // not exist still resolves to the `ffmpeg` on PATH, so the real supervisor would run it.
        $supervisor = new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));
        $manager = new HlsSessionManager(
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new HlsPlaylistBuilder(),
            new HlsFfmpegCommandBuilder(self::createStub(FfmpegCapabilities::class), ToolPaths::offPath()),
            $supervisor,
            new MatroskaKeyframeIndex(self::createStub(LoggerInterface::class)),
            new Mp4KeyframeIndex(self::createStub(LoggerInterface::class)),
            self::sourceProbe(),
            new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );

        $manager->prepareHlsSession(
            HlsSubject::mediaFile(1, $sessionDir . '/source.mkv', static fn(): ?float => null),
            0,
            'sid',
            $sessionDir,
            $sessionDir . '/playlist.m3u8',
            $lockPath,
            null,
            'full',
        );

        self::assertFileDoesNotExist($sessionDir . '/old-segment.ts');
        self::assertFileExists($lockPath);
        self::assertSame($inode, fileinode($lockPath));
        self::assertCount(1, $supervisor->commands);
        self::assertSame(HlsProcessSupervisor::lockText(new ProcessIdentity(42, FakeHlsProcessSupervisor::START_MARK)), file_get_contents($lockPath));
    }

    /**
     * A session asks ffprobe once, keeps what it said for its restarts, and plays a recording
     * whose clock starts far from 0 from 0, and the film's own track past a still picture.
     */
    public function testASessionKeepsItsSourceFactsAndPlaysOnThem(): void
    {
        $sessionDir = $this->createTemporaryDirectory('hls_prepare_source');
        $supervisor = new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));
        $manager = new HlsSessionManager(
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new HlsPlaylistBuilder(),
            new HlsFfmpegCommandBuilder(self::createStub(FfmpegCapabilities::class), ToolPaths::offPath()),
            $supervisor,
            new MatroskaKeyframeIndex(self::createStub(LoggerInterface::class)),
            new Mp4KeyframeIndex(self::createStub(LoggerInterface::class)),
            self::sourceProbe('{"streams":[{"codec_type":"video","codec_name":"mjpeg","nb_frames":"1"},{"codec_type":"video","codec_name":"h264"}],"format":{"start_time":"40001.400000"}}'),
            new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );

        $manager->prepareHlsSession(HlsSubject::mediaFile(1, $sessionDir . '/rec.ts', static fn(): float => 1200.0), 0, 'sid', $sessionDir, $sessionDir . '/playlist.m3u8', $sessionDir . '/.hls.lock', null, 'full');

        self::assertSame('start:40001.400000 video:1', file_get_contents($sessionDir . '/' . HlsSessionManager::SOURCE_FILE));
        self::assertEquals(new SourceFacts(40001.4, 1), $manager->loadSourceFacts($sessionDir));
        $argv = $supervisor->commands[0]->argv();
        self::assertContains('-start_at_zero', $argv);
        self::assertSame('0:v:1?', $argv[array_search('-map', $argv, true) + 1]);
        self::assertEquals(SourceFacts::unknown(), $manager->loadSourceFacts($sessionDir . '/none'));
    }

    /**
     * A Matroska file cut from a longer recording has cues on its own clock, which lose the shift.
     * An MP4's list follows its edit list, so a shifted MP4 has none, and neither has a file that
     * plays another video track than the one the lists are of.
     */
    public function testTheLayoutFollowsTheClockAndTheTrackThatPlay(): void
    {
        $folder = $this->createTemporaryDirectory('hls_layout_shift');
        file_put_contents($folder . '/cut.mkv', MatroskaFixture::bytes(withSeekHead: true));
        file_put_contents($folder . '/late.mp4', Mp4Fixture::bytes([1, 49, 241], samples: 480, lengths: [[480, 1001]]));

        self::assertEqualsWithDelta([0.0, 5.632, 16.059], $this->manager->planSegmentLayout($folder . '/cut.mkv', 30.0, null, HlsVideoMode::Copy, new SourceFacts(1.0))?->starts, 1e-9);
        self::assertSame([0.0, 6.632, 17.059], $this->manager->planSegmentLayout($folder . '/cut.mkv', 30.0, null, HlsVideoMode::Copy, new SourceFacts(0.3))?->starts);
        self::assertNull($this->manager->planSegmentLayout($folder . '/cut.mkv', 30.0, null, HlsVideoMode::Copy, new SourceFacts(0.0, 1)));
        self::assertNull($this->manager->planSegmentLayout($folder . '/late.mp4', 30.0, null, HlsVideoMode::Copy, new SourceFacts(10.0)));
        self::assertNull($this->manager->planSegmentLayout($folder . '/late.mp4', 30.0, null, HlsVideoMode::Copy, new SourceFacts(0.0, null)));
        self::assertEqualsWithDelta([0.0, 2.002, 10.01], $this->manager->planSegmentLayout($folder . '/late.mp4', 30.0, null, HlsVideoMode::Copy, new SourceFacts(0.083))?->starts, 1e-9);
        self::assertSame(8, $this->manager->planSegmentLayout($folder . '/late.mp4', 30.0, null, HlsVideoMode::H264, new SourceFacts(10.0, 1))?->count());

        // The film past a still picture has its own layout, and the picture alone has none.
        file_put_contents($folder . '/picture.mp4', Mp4Fixture::bytes([1, 49, 241], samples: 480, lengths: [[480, 1001]], pictureFirst: true));
        self::assertEqualsWithDelta([0.0, 2.002, 10.01], $this->manager->planSegmentLayout($folder . '/picture.mp4', 30.0, null, HlsVideoMode::Copy, new SourceFacts(0.0, 1))?->starts, 1e-9);
        self::assertNull($this->manager->planSegmentLayout($folder . '/picture.mp4', 30.0, null, HlsVideoMode::Copy, new SourceFacts(0.0, 2)));
        // 694: ffmpeg counts a cover in the tags before the film's track, and the MP4 lists the film first.
        self::assertEqualsWithDelta([0.0, 2.002, 10.01], $this->manager->planSegmentLayout($folder . '/late.mp4', 30.0, null, HlsVideoMode::Copy, new SourceFacts(0.0, 1, 1))?->starts, 1e-9);
        self::assertEqualsWithDelta(-1.0, $this->manager->inputFor($folder . '/cut.mkv', new SourceFacts(1.0))->firstKeyframe, 1e-9);
        self::assertSame(1.0, $this->manager->inputFor($folder . '/cut.mkv', new SourceFacts(1.0))->shift);
    }

    /**
     * The Duration of an MKV counts from 0 of its clock, so an MKV whose clock starts at 10 seconds
     * plays for its Duration less 10 seconds. One whose last cue lies past its Duration was given
     * its length, which stays. MediaInfo counts the Duration of an MP4 whose edit list starts late
     * from 0 too, 610.146 s for 600.125 of film after an empty edit of 10 s on the lab, and gives its
     * start only as its tracks' source delays, which a MediaInfo read takes to take the start off the
     * Duration, so it plays for ffprobe's length of it, never for more than its Duration, and for its
     * Duration where ffprobe gives none. A transport stream's length runs from its first time, which stays.
     */
    public function testAShiftedMatroskaFilePlaysForItsDurationLessItsStart(): void
    {
        $folder = $this->createTemporaryDirectory('hls_length_shift');
        file_put_contents($folder . '/cut.mkv', MatroskaFixture::bytes(withSeekHead: true));
        file_put_contents($folder . '/rec.ts', 'not matroska');
        file_put_contents($folder . '/late.mp4', Mp4Fixture::bytes([1, 49, 241], samples: 480));
        $lengthFor = function (string $file, float $start, float $duration, ?float $probed = null) use ($folder): ?float {
            $supervisor = new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));
            $session = $folder . '/s' . md5($file . $start . $duration . '|' . $probed);
            mkdir($session);
            $manager = new HlsSessionManager(
                self::createStub(LoggerInterface::class),
                self::createStub(ResultHandler::class),
                new HlsPlaylistBuilder(),
                new HlsFfmpegCommandBuilder(self::createStub(FfmpegCapabilities::class), ToolPaths::offPath()),
                $supervisor,
                new MatroskaKeyframeIndex(self::createStub(LoggerInterface::class)),
                new Mp4KeyframeIndex(self::createStub(LoggerInterface::class)),
                self::sourceProbe('{"streams":[{"codec_type":"video","codec_name":"h264"}],"format":{"start_time":"' . $start . '"' . ($probed === null ? '' : ',"duration":"' . $probed . '"') . '}}'),
                new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)),
                \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            );
            $manager->prepareHlsSession(HlsSubject::mediaFile(1, $folder . '/' . $file, static fn(): float => $duration), 0, 'sid', $session, $session . '/playlist.m3u8', $session . '/.hls.lock', 2, 'full');

            return $manager->savedDuration($session);
        };

        self::assertSame(20.0, $lengthFor('cut.mkv', 10.0, 30.0));
        self::assertSame(15.0, $lengthFor('cut.mkv', 10.0, 15.0), 'its last cue, at 17 seconds, lies past its Duration');
        self::assertSame(30.0, $lengthFor('cut.mkv', 0.2, 30.0));
        self::assertSame(30.0, $lengthFor('rec.ts', 10.0, 30.0));
        self::assertSame(30.0, $lengthFor('late.mp4', 10.0, 30.0), 'a MediaInfo read takes the start off an MP4\'s Duration itself');
        self::assertSame(19.5, $lengthFor('late.mp4', 10.0, 30.0, 19.5), 'ffprobe gives the length from the first picture or sound');
        self::assertSame(20.0, $lengthFor('late.mp4', 10.0, 20.0, 20.1), 'a Duration that has lost its start already stays');
        self::assertSame(30.0, $lengthFor('late.mp4', 0.083, 30.0));
    }

    // planSegmentLayout() and loadSegmentLayout()

    /** A stream copy cuts at the source's keyframes, which the Matroska index lists. */
    public function testACopySessionOfAMatroskaFileFollowsItsKeyframes(): void
    {
        $source = $this->createTemporaryDirectory('hls_layout_copy') . '/source.mkv';
        file_put_contents($source, MatroskaFixture::bytes(withSeekHead: true));

        $layout = $this->manager->planSegmentLayout($source, 30.0, null, HlsVideoMode::Copy);

        self::assertNotNull($layout);
        self::assertSame([0.0, 6.632, 17.059], $layout->starts);
    }

    public function testACopySessionOfAnMp4FollowsItsKeyframes(): void
    {
        $source = $this->createTemporaryDirectory('hls_layout_mp4') . '/source.mp4';
        file_put_contents($source, Mp4Fixture::bytes([1, 49, 241], samples: 480, lengths: [[480, 1001]]));

        self::assertEqualsWithDelta([0.0, 2.002, 10.01], $this->manager->planSegmentLayout($source, 30.0, null, HlsVideoMode::Copy)?->starts, 1e-9);
        self::assertSame([0.0, 4.0, 8.0, 12.0, 16.0, 20.0, 24.0, 28.0], $this->manager->planSegmentLayout($source, 30.0, null, HlsVideoMode::H264)?->starts);
        self::assertSame(8, $this->manager->planSegmentLayout($source, 30.0, 2, HlsVideoMode::Copy)?->count());
    }

    public function testACopySessionWithoutAnIndexKeepsTheGuessedSkeleton(): void
    {
        $source = $this->createTemporaryDirectory('hls_layout_none') . '/source.mp4';
        file_put_contents($source, 'not matroska');

        self::assertNull($this->manager->planSegmentLayout($source, 30.0, null, HlsVideoMode::Copy));
    }

    /**
     * A SeekHead position within one offset of 2^63 overflowed to a float and threw. It now
     * fails the index read, which is logged, and the session keeps the guessed skeleton.
     */
    public function testAnIndexPositionPastTheEndIsLoggedAndKeepsTheGuessedSkeleton(): void
    {
        $source = $this->createTemporaryDirectory('hls_layout_past_end') . '/source.mkv';
        file_put_contents($source, MatroskaFixture::bytes(withSeekHead: true, seekPositionBytes: "\x7F\xFF\xFF\xFF\xFF\xFF\xFF\xF0"));
        $handler = $this->createMock(ResultHandler::class);
        $handler->expects(self::once())->method('log')->with(self::callback(
            static fn(Result $result): bool => $result->isParsingFailure() && str_contains($result->getMessage(), 'past the end of the file'),
        ));
        $manager = new HlsSessionManager(
            self::createStub(LoggerInterface::class),
            $handler,
            new HlsPlaylistBuilder(),
            new HlsFfmpegCommandBuilder(self::createStub(FfmpegCapabilities::class), ToolPaths::offPath()),
            new HlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class))),
            new MatroskaKeyframeIndex(self::createStub(LoggerInterface::class)),
            new Mp4KeyframeIndex(self::createStub(LoggerInterface::class)),
            self::sourceProbe(),
            new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );

        self::assertNull($manager->planSegmentLayout($source, 30.0, null, HlsVideoMode::Copy));
    }

    /**
     * ffmpeg writes one segment per real keyframe, so a layout of one segment per frame
     * numbers segments that never appear. A lab seek on such a file never played again.
     *
     * @param list<int> $cueTicks
     */
    #[DataProvider('denseCues')]
    public function testAnIndexOfCuesUnderASecondApartKeepsTheGuessedSkeleton(array $cueTicks): void
    {
        $source = $this->createTemporaryDirectory('hls_layout_dense') . '/source.mkv';
        file_put_contents($source, MatroskaFixture::bytes(withSeekHead: true, videoCueTicks: $cueTicks));

        self::assertNull($this->manager->planSegmentLayout($source, 30.0, null, HlsVideoMode::Copy));
    }

    /** @return array<string, array{list<int>}> */
    public static function denseCues(): array
    {
        return [
            'every frame of the file' => [range(0, 29_970, 33)],
            'just under a second' => [[0, 999, 1998]],
            'dense only at the start of a long file' => [[0, 40, 80]],
            'dense and not from zero' => [[20_000, 20_500, 21_000]],
        ];
    }

    /**
     * @param list<int> $cueTicks
     * @param list<float> $starts
     */
    #[DataProvider('sparseCues')]
    public function testAnIndexOfCuesASecondOrMoreApartFollowsThem(array $cueTicks, array $starts): void
    {
        $source = $this->createTemporaryDirectory('hls_layout_sparse') . '/source.mkv';
        file_put_contents($source, MatroskaFixture::bytes(withSeekHead: true, videoCueTicks: $cueTicks));

        self::assertSame($starts, $this->manager->planSegmentLayout($source, 30.0, null, HlsVideoMode::Copy)?->starts);
    }

    /** @return array<string, array{list<int>, list<float>}> */
    public static function sparseCues(): array
    {
        return [
            'exactly a second' => [[0, 1000, 2000], [0.0, 1.0, 2.0]],
            'two close keyframes among far ones' => [[0, 100, 5100], [0.0, 0.1, 5.1]],
            'a single cue' => [[0], [0.0]],
        ];
    }

    /** A re-encode places its own keyframes, so the source's index does not matter. */
    public function testAReencodingSessionFollowsTheGrid(): void
    {
        $source = $this->createTemporaryDirectory('hls_layout_grid') . '/source.mkv';
        file_put_contents($source, MatroskaFixture::bytes(withSeekHead: true));

        foreach ([[null, HlsVideoMode::H264At720], [2, HlsVideoMode::Copy]] as [$subtitle, $mode]) {
            $layout = $this->manager->planSegmentLayout($source, 10.0, $subtitle, $mode);
            self::assertNotNull($layout);
            self::assertSame([0.0, 4.0, 8.0], $layout->starts);
        }
    }

    public function testLoadSegmentLayoutReadsTheSessionsFile(): void
    {
        self::assertNull($this->manager->loadSegmentLayout($this->createTemporaryDirectory('hls_layout_absent')));

        $sessionDir = $this->createTemporaryDirectory('hls_layout_load');

        file_put_contents($sessionDir . '/' . HlsSessionManager::LAYOUT_FILE, "30.000000\n0.000000\n6.632000\n");
        self::assertSame([0.0, 6.632], $this->manager->loadSegmentLayout($sessionDir)?->starts);

        file_put_contents($sessionDir . '/' . HlsSessionManager::LAYOUT_FILE, 'garbage');
        self::assertNull($this->manager->loadSegmentLayout($sessionDir));
    }

    // prepareHlsSession() with a layout

    public function testACopySessionServesItsLayoutAndCutsAtEveryKeyframe(): void
    {
        $sessionDir = $this->createTemporaryDirectory('hls_prepare_layout');
        $source = $this->createTemporaryDirectory('hls_prepare_layout_source') . '/source.mkv';
        file_put_contents($source, MatroskaFixture::bytes(withSeekHead: true));
        $supervisor = new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));

        $written = $this->managerFor($supervisor)->prepareHlsSession(
            HlsSubject::mediaFile(1, $source, static fn(): float => 30.0),
            0,
            'sid',
            $sessionDir,
            $sessionDir . '/playlist.m3u8',
            $sessionDir . '/.hls.lock',
            null,
            'full',
        );

        $layout = HlsSegmentLayout::fromKeyframes([0.0, 6.632, 17.059], 30.0);
        self::assertNotNull($layout);
        self::assertTrue($written);
        self::assertSame((new HlsPlaylistBuilder())->buildLayoutPlaylist($layout, '?sid=sid'), file_get_contents($sessionDir . '/playlist.m3u8'));
        self::assertSame($layout->serialize(), file_get_contents($sessionDir . '/' . HlsSessionManager::LAYOUT_FILE));
        self::assertCount(1, $supervisor->commands);
        $argv = $supervisor->commands[0]->argv();
        self::assertSame('0.01', $argv[array_search('-hls_time', $argv, true) + 1]);
    }

    public function testACopySessionOfAnMp4KeepsTheTimesItsPlaylistNames(): void
    {
        $sessionDir = $this->createTemporaryDirectory('hls_prepare_mp4');
        $source = $this->createTemporaryDirectory('hls_prepare_mp4_source') . '/source.mp4';
        file_put_contents($source, Mp4Fixture::bytes([1, 49, 241], samples: 480, lengths: [[480, 1001]]));
        $supervisor = new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertTrue($this->managerFor($supervisor)->prepareHlsSession(
            HlsSubject::mediaFile(1, $source, static fn(): float => 20.02),
            0,
            'sid',
            $sessionDir,
            $sessionDir . '/playlist.m3u8',
            $sessionDir . '/.hls.lock',
            null,
            'full',
        ));

        self::assertStringContainsString("#EXTINF:2.002000,\nseg_00000.ts?sid=sid\n#EXTINF:8.008000,\n", (string) file_get_contents($sessionDir . '/playlist.m3u8'));
        self::assertCount(1, $supervisor->commands);
        self::assertContains('-bsf:v', $supervisor->commands[0]->argv());
        self::assertNotContains('-ss', $supervisor->commands[0]->argv());
    }

    /**
     * A layout left by an earlier session in the same directory would steer this session's
     * restarts by keyframes it does not cut at. The cleanup glob skips dot files.
     */
    public function testASessionWithoutALayoutRemovesAnEarlierOne(): void
    {
        $sessionDir = $this->createTemporaryDirectory('hls_prepare_stale_layout');
        $source = $this->createTemporaryDirectory('hls_prepare_stale_layout_source') . '/source.mp4';
        file_put_contents($source, 'not matroska');
        file_put_contents($sessionDir . '/' . HlsSessionManager::LAYOUT_FILE, "30.000000\n0.000000\n6.632000\n");
        $supervisor = new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));

        $this->managerFor($supervisor)->prepareHlsSession(
            HlsSubject::mediaFile(1, $source, static fn(): float => 10.0),
            0,
            'sid',
            $sessionDir,
            $sessionDir . '/playlist.m3u8',
            $sessionDir . '/.hls.lock',
            null,
            'full',
        );

        self::assertFileDoesNotExist($sessionDir . '/' . HlsSessionManager::LAYOUT_FILE);
        self::assertSame((new HlsPlaylistBuilder())->buildSkeletonPlaylist(10.0, '?sid=sid'), file_get_contents($sessionDir . '/playlist.m3u8'));
        $argv = $supervisor->commands[0]->argv();
        self::assertSame('4', $argv[array_search('-hls_time', $argv, true) + 1]);
    }

    /** An MKV without Cues has no layout, and its first run keeps the times in the file all the same. */
    public function testACopySessionOfAMatroskaFileWithoutCuesKeepsItsTimes(): void
    {
        $sessionDir = $this->createTemporaryDirectory('hls_prepare_nocues');
        $source = $this->createTemporaryDirectory('hls_prepare_nocues_source') . '/source.mkv';
        file_put_contents($source, substr(MatroskaFixture::bytes(withSeekHead: true), 0, 60));
        $supervisor = new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));
        foreach ([HlsSessionManager::RUN_LIST_FILE, HlsSessionManager::RESTART_FILE, HlsSessionManager::SERVED_PLAYLIST_FILE] as $name) {
            file_put_contents($sessionDir . '/' . $name, 'of an earlier session');
        }

        $this->managerFor($supervisor)->prepareHlsSession(
            HlsSubject::mediaFile(1, $source, static fn(): float => 30.0),
            0,
            'sid',
            $sessionDir,
            $sessionDir . '/playlist.m3u8',
            $sessionDir . '/.hls.lock',
            null,
            'full',
        );

        self::assertFileDoesNotExist($sessionDir . '/' . HlsSessionManager::LAYOUT_FILE);
        self::assertContains('-bsf:v', $supervisor->commands[0]->argv());
        self::assertFileDoesNotExist($sessionDir . '/' . HlsSessionManager::RUN_LIST_FILE);
        self::assertFileDoesNotExist($sessionDir . '/' . HlsSessionManager::RESTART_FILE);
        self::assertFileDoesNotExist($sessionDir . '/' . HlsSessionManager::SERVED_PLAYLIST_FILE);
    }

    /**
     * An MKV without Cues whose video starts after 0.25 s gets no `setts` filter on its first run,
     * because ffmpeg 5.1 then gives its first picture a wrong time, and one whose video starts at 0
     * keeps the filter.
     *
     * @return iterable<string, array{int, bool}>
     */
    public static function firstBlocks(): iterable
    {
        yield 'a video that starts late' => [1000, false];
        yield 'a video that starts at once' => [0, true];
    }

    #[DataProvider('firstBlocks')]
    public function testAMatroskaFileWithoutCuesStartsWhereItsFirstVideoBlockIs(int $clusterTicks, bool $filtered): void
    {
        $sessionDir = $this->createTemporaryDirectory('hls_prepare_first_block');
        $source = $this->createTemporaryDirectory('hls_prepare_first_block_source') . '/source.mkv';
        file_put_contents($source, MatroskaClusterFixture::bytes([['ticks' => $clusterTicks, 'blocks' => [
            ['track' => MatroskaClusterFixture::AUDIO, 'offset' => 0, 'bytes' => 30],
            ['track' => MatroskaClusterFixture::VIDEO, 'offset' => 5, 'bytes' => 500, 'key' => true, 'cue' => false],
        ]]]));
        $supervisor = new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));

        $this->managerFor($supervisor)->prepareHlsSession(HlsSubject::mediaFile(1, $source, static fn(): float => 30.0), 0, 'sid', $sessionDir, $sessionDir . '/playlist.m3u8', $sessionDir . '/.hls.lock', null, 'full');

        self::assertSame($filtered, in_array('-bsf:v', $supervisor->commands[0]->argv(), true));
    }

    public function testAFileIsMatroskaByItsFirstBytesAndNotByItsName(): void
    {
        $folder = $this->createTemporaryDirectory('hls_matroska');
        file_put_contents($folder . '/film.avi', MatroskaFixture::bytes(withSeekHead: true));
        file_put_contents($folder . '/film.mkv', 'RIFF....AVI ');
        file_put_contents($folder . '/short.mkv', "\x1A\x45");

        self::assertTrue($this->manager->inputFor($folder . '/film.avi', SourceFacts::unknown())->isMatroska);
        self::assertFalse($this->manager->inputFor($folder . '/film.mkv', SourceFacts::unknown())->isMatroska);
        self::assertFalse($this->manager->inputFor($folder . '/short.mkv', SourceFacts::unknown())->isMatroska);
        self::assertFalse($this->manager->inputFor($folder . '/gone.mkv', SourceFacts::unknown())->isMatroska);
    }

    // lastRun()

    /** @return iterable<string, array{string, ?string, string, array{int, int, float, float, bool}}> */
    public static function runs(): iterable
    {
        $gone = "pid:42\nstart:gone";
        yield 'the first run, read to the end' => [$gone, null, self::runList(0, [58.5, 41.5, 1096.5, 3.5], true), [0, 3, 1196.5, 1200.0, true]];
        yield 'a restart, read to the end' => [$gone, 'idx:290 seek:1150.300', self::runList(290, [31.0, 18.7], true), [290, 291, 1181.3, 1200.0, true]];
        yield 'one that still writes' => ['pid:42' . "\nstart:" . FakeHlsProcessSupervisor::START_MARK, 'idx:290 seek:1150.300', self::runList(290, [31.0], false), [290, 290, 1150.3, 1181.3, false]];
        yield 'one that has written nothing yet' => ['ts:1790000000', 'idx:290 seek:1150.300', '', [290, 289, 1150.3, 1150.3, false]];
        yield 'one that was stopped, whose list ffmpeg closed' => ['stopped:1790000000', null, self::runList(0, [58.5, 1141.0], true), [0, 1, 58.5, 1199.5, false]];
        yield 'one that failed before it closed the list' => [$gone, null, self::runList(0, [58.5, 1141.0], false), [0, 1, 58.5, 1199.5, false]];
        yield 'one that something else ended in the middle of the film' => [$gone, null, self::runList(0, [58.5, 400.0], true), [0, 1, 58.5, 458.5, false]];
        yield 'a restart that something else ended after it wrote a lot' => [$gone, 'idx:50 seek:200.000', self::runList(50, [350.0], true), [50, 50, 200.0, 550.0, false]];
        yield 'a restart that looked for more in a film cut short' => [$gone, 'idx:50 seek:440.000', self::runList(50, [18.5], true), [50, 50, 440.0, 458.5, true]];
    }

    /**
     * The list of segments ffmpeg keeps, which it closes when it ends.
     *
     * @param list<float> $lengths
     */
    private static function runList(int $first, array $lengths, bool $isClosed): string
    {
        $text = "#EXTM3U\n";
        foreach ($lengths as $at => $length) {
            $text .= sprintf("#EXTINF:%.6f,\nseg_%05d.ts\n", $length, $first + $at);
        }

        return $text . ($isClosed ? "#EXT-X-ENDLIST\n" : '');
    }

    /** @param array{int, int, float, float, bool} $expected */
    #[DataProvider('runs')]
    public function testTheLastRunSaysWhatItWroteAndWhetherItReachedTheEnd(string $lock, ?string $restart, string $list, array $expected): void
    {
        $folder = $this->createTemporaryDirectory('hls_last_run');
        file_put_contents($folder . '/.hls.lock', $lock);
        file_put_contents($folder . '/' . HlsSessionManager::DURATION_FILE, '1200.0');
        file_put_contents($folder . '/' . HlsSessionManager::RUN_LIST_FILE, $list);
        if ($restart !== null) {
            file_put_contents($folder . '/' . HlsSessionManager::RESTART_FILE, $restart);
        }

        $run = $this->managerFor(new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class))))->lastRun($folder);

        self::assertSame([$expected[0], $expected[1], $expected[4]], [$run->firstIndex, $run->lastIndex, $run->reachedTheEnd]);
        self::assertEqualsWithDelta($expected[2], $run->lastStart, 0.0001);
        self::assertEqualsWithDelta($expected[3], $run->end, 0.0001);
        self::assertSame($expected[1] >= $expected[0], $run->hasSegments());
        // ffmpeg has gone and its list is closed, so a restart has to say whether more follows.
        self::assertSame(str_contains((string) $this->dataName(), 'something else ended'), $run->endedEarly);
        self::assertSame($run->reachedTheEnd || $run->endedEarly, $run->isOver());
    }

    /**
     * 685 1: a run that read a file still being copied ended where the copy had got to. While the
     * file grows that end is not the file's, so the run has not reached the end and a request past
     * it starts another run. The run that starts after the file stopped growing ends as any other.
     */
    public function testTheEndOfARunIsNotFinalWhileItsFileGrows(): void
    {
        $folder = $this->createTemporaryDirectory('hls_growing');
        $source = $this->createTemporaryDirectory('hls_growing_source') . '/recording.ts';
        file_put_contents($source, str_repeat("\x47", 188 * 100));
        file_put_contents($folder . '/.hls.lock', "pid:42\nstart:gone");
        file_put_contents($folder . '/' . HlsSessionManager::DURATION_FILE, '1200.0');
        // A click at 10:00 found the last keyframe of what was copied at 2:40 and read to 2:50.
        file_put_contents($folder . '/' . HlsSessionManager::RESTART_FILE, 'idx:150 seek:160.000');
        file_put_contents($folder . '/' . HlsSessionManager::RUN_LIST_FILE, self::runList(150, [10.0], true));
        $manager = $this->managerFor(new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class))));
        $manager->stampSource($folder, $source);

        self::assertTrue($manager->lastRun($folder)->reachedTheEnd, 'A file that has not changed ends where its run ended.');

        file_put_contents($source, str_repeat("\x47", 188 * 50), FILE_APPEND);
        $growing = $manager->lastRun($folder);

        self::assertFalse($growing->reachedTheEnd, 'The end of a file still being copied was taken for its end.');
        self::assertTrue($growing->endedEarly, 'A request past the run would not start another.');

        $manager->stampSource($folder, $source);

        self::assertTrue($manager->lastRun($folder)->reachedTheEnd, 'A run of the file as it is now does not end where it ended.');
    }

    /**
     * A session keeps the length it started with, because a trash copy's length comes from
     * running MediaInfo, which a playlist merge on every segment request would repeat.
     */
    public function testASessionKeepsTheLengthItStartedWith(): void
    {
        $sessionDir = $this->createTemporaryDirectory('hls_prepare_length');
        $source = $this->createTemporaryDirectory('hls_prepare_length_source') . '/source.dts';
        file_put_contents($source, 'not matroska');
        $supervisor = new FakeHlsProcessSupervisor(new ResultHandler(self::createStub(LoggerInterface::class)));
        $manager = $this->managerFor($supervisor);

        self::assertNull($manager->savedDuration($sessionDir));
        $manager->prepareHlsSession(
            HlsSubject::trashCopy(3, $source, static fn(): float => 184.25),
            0,
            'sid',
            $sessionDir,
            $sessionDir . '/playlist.m3u8',
            $sessionDir . '/.hls.lock',
            null,
            'full',
        );

        self::assertSame(184.25, $manager->savedDuration($sessionDir));
    }

    private function managerFor(HlsProcessSupervisor $supervisor): HlsSessionManager
    {
        return new HlsSessionManager(
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            new HlsPlaylistBuilder(),
            new HlsFfmpegCommandBuilder(self::createStub(FfmpegCapabilities::class), ToolPaths::offPath()),
            $supervisor,
            new MatroskaKeyframeIndex(self::createStub(LoggerInterface::class)),
            new Mp4KeyframeIndex(self::createStub(LoggerInterface::class)),
            self::sourceProbe(),
            new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    // buildHlsSessionKey()

    public function testBuildHlsSessionKeyWithoutSubtitle(): void
    {
        $key = $this->manager->buildHlsSessionKey('42', 0, 'abc123', null, 'full');

        self::assertSame('42_0_abc123_snone_bfull', $key);
    }

    public function testBuildHlsSessionKeyWithSubtitleTrack(): void
    {
        $key = $this->manager->buildHlsSessionKey('42', 0, 'abc123', 2, 'preview');

        self::assertSame('42_0_abc123_s2_bpreview', $key);
    }

    public function testBuildHlsSessionKeySeparatesSessionsThatMustNotShareADirectory(): void
    {
        // The key scopes the whole session directory. Two requests differing
        // only in burn profile produce different segment bytes, so collapsing
        // them onto one key would serve one session's segments to the other's
        // playlist.
        $keys = [
            $this->manager->buildHlsSessionKey('42', 0, 'sid', null, 'full'),
            $this->manager->buildHlsSessionKey('42', 0, 'sid', 2, 'full'),
            $this->manager->buildHlsSessionKey('42', 0, 'sid', 2, 'preview'),
            $this->manager->buildHlsSessionKey('42', 1, 'sid', null, 'full'),
            $this->manager->buildHlsSessionKey('43', 0, 'sid', null, 'full'),
            $this->manager->buildHlsSessionKey('42', 0, 'other', null, 'full'),
        ];

        self::assertSame($keys, array_unique($keys));
    }

    // parseSubtitleTrackParam()

    public function testParseSubtitleTrackParamReturnsIntForNumeric(): void
    {
        self::assertSame(3, $this->manager->parseSubtitleTrackParam('3'));
        self::assertSame(0, $this->manager->parseSubtitleTrackParam('0'));
        self::assertSame(5, $this->manager->parseSubtitleTrackParam(5));
    }

    public function testParseSubtitleTrackParamReturnsNullForNonNumeric(): void
    {
        self::assertNull($this->manager->parseSubtitleTrackParam('abc'));
        self::assertNull($this->manager->parseSubtitleTrackParam(''));
        self::assertNull($this->manager->parseSubtitleTrackParam(null));
    }

    public function testParseSubtitleTrackParamReturnsNullForNegative(): void
    {
        self::assertNull($this->manager->parseSubtitleTrackParam('-1'));
    }

    // parseSubtitleBurnProfile()

    public function testParseSubtitleBurnProfileReturnsFullByDefault(): void
    {
        self::assertSame('full', $this->manager->parseSubtitleBurnProfile(null));
        self::assertSame('full', $this->manager->parseSubtitleBurnProfile(''));
        self::assertSame('full', $this->manager->parseSubtitleBurnProfile('unknown'));
    }

    public function testParseSubtitleBurnProfileReturnsPreview(): void
    {
        self::assertSame('preview', $this->manager->parseSubtitleBurnProfile('preview'));
        self::assertSame('preview', $this->manager->parseSubtitleBurnProfile('PREVIEW'));
    }

    public function testParseSubtitleBurnProfileOnlyEverYieldsAKnownProfile(): void
    {
        // The result lands in a directory key and in a ffmpeg branch, so an
        // unrecognized value must collapse to 'full' rather than travel.
        foreach (['nonsense', '../escape', '0', 'FULL', ' preview '] as $raw) {
            self::assertContains(
                $this->manager->parseSubtitleBurnProfile($raw),
                [HlsFfmpegCommandBuilder::BITMAP_BURN_FULL, HlsFfmpegCommandBuilder::BITMAP_BURN_PREVIEW],
            );
        }
    }

    // buildHlsQuerySuffix()

    public function testBuildHlsQuerySuffixWithoutSubtitle(): void
    {
        $qs = $this->manager->buildHlsQuerySuffix('sess-id', null, 'full');

        self::assertSame('?sid=sess-id', $qs);
    }

    public function testBuildHlsQuerySuffixWithSubtitle(): void
    {
        $qs = $this->manager->buildHlsQuerySuffix('sess-id', 1, 'full');

        self::assertStringContainsString('sid=sess-id', $qs);
        self::assertStringContainsString('sub=1', $qs);
        self::assertStringContainsString('burn=full', $qs);
    }

    public function testBuildHlsQuerySuffixEncodesValuesIntoTheSegmentUri(): void
    {
        // This suffix is appended to every segment URI in the playlist, so an
        // unencoded value would break the manifest rather than just the link.
        $qs = $this->manager->buildHlsQuerySuffix('a b&c=d', null, 'full');

        self::assertSame('?sid=a%20b%26c%3Dd', $qs);
    }

    // HlsVideoMode

    /**
     * A re-encoding session must not share a directory with a stream-copying one.
     *
     * They hold different bytes for the same segment names, so a collision would serve
     * one browser the other's video. The two browsers disagree about what they can
     * decode.
     */
    public function testAReencodingSessionGetsItsOwnDirectory(): void
    {
        self::assertNotSame(
            $this->manager->buildHlsSessionKey('42', 0, 'sid', null, 'full', HlsVideoMode::Copy),
            $this->manager->buildHlsSessionKey('42', 0, 'sid', null, 'full', HlsVideoMode::H264),
        );
    }

    /**
     * The default Copy key is unchanged, byte for byte.
     *
     * An unchanged Copy key means no existing session path, playlist or segment URI
     * moves because this option exists.
     */
    public function testTheCopyModeLeavesTheKeyUnchanged(): void
    {
        self::assertSame(
            '42_0_abc123_snone_bfull',
            $this->manager->buildHlsSessionKey('42', 0, 'abc123', null, 'full', HlsVideoMode::Copy),
        );
        self::assertSame(
            '42_0_abc123_snone_bfull_vh264',
            $this->manager->buildHlsSessionKey('42', 0, 'abc123', null, 'full', HlsVideoMode::H264),
        );
    }

    /**
     * Every parameter that scopes the directory has to reach the segment URIs too.
     *
     * The playlist is served from one session directory and its segment URIs are what
     * the player requests next; drop the parameter here and those requests resolve into
     * a different directory than the manifest came from.
     */
    public function testTheSegmentUriCarriesTheVideoModeWhenItIsNotTheDefault(): void
    {
        self::assertSame('?sid=sess-id', $this->manager->buildHlsQuerySuffix('sess-id', null, 'full', HlsVideoMode::Copy));
        self::assertSame('?sid=sess-id&vcodec=h264', $this->manager->buildHlsQuerySuffix('sess-id', null, 'full', HlsVideoMode::H264));
    }

    /** An unrecognized value must not commit the server to an expensive encode. */
    public function testOnlyAKnownModeIsAccepted(): void
    {
        self::assertSame(HlsVideoMode::H264, $this->manager->parseVideoModeParam('h264'));
        self::assertSame(HlsVideoMode::H264, $this->manager->parseVideoModeParam(' H264 '));
        self::assertSame(HlsVideoMode::Copy, $this->manager->parseVideoModeParam('copy'));
        self::assertSame(HlsVideoMode::Copy, $this->manager->parseVideoModeParam('av1'));
        self::assertSame(HlsVideoMode::Copy, $this->manager->parseVideoModeParam(''));
        self::assertSame(HlsVideoMode::Copy, $this->manager->parseVideoModeParam(null));
    }

    /** The player sends the human preference. The mapping to a mode lives here. */
    public function testTheResolutionParameterSizesTheReencode(): void
    {
        self::assertSame(HlsVideoMode::H264At720, $this->manager->parseVideoModeParam('h264', '720p'));
        self::assertSame(HlsVideoMode::H264At480, $this->manager->parseVideoModeParam('h264', '480p'));
        self::assertSame(HlsVideoMode::H264, $this->manager->parseVideoModeParam('h264', 'source'));
        self::assertSame(HlsVideoMode::H264, $this->manager->parseVideoModeParam('h264', null));
    }

    /**
     * A `vcodec` that already names a size wins, and `vres` is ignored.
     *
     * The two parameters come from two different senders. The player sends
     * `vcodec=h264&vres=720p`. This app's own playlists carry the resolved
     * `vcodec=h264_720` and no `vres` at all, because buildHlsQuerySuffix() writes the
     * mode as one value. Without this precedence, every segment URI in a downscaled
     * playlist would parse back as full-size, resolving to a different session
     * directory than the manifest that generated it. That is a 404 per segment, which
     * looks like a broken stream and nothing like a resolution setting.
     */
    public function testAnAlreadySizedVcodecIgnoresTheResolutionParameter(): void
    {
        self::assertSame(HlsVideoMode::H264At480, $this->manager->parseVideoModeParam('h264_480', null));
        self::assertSame(HlsVideoMode::H264At480, $this->manager->parseVideoModeParam('h264_480', '1080p'));
        self::assertSame(HlsVideoMode::Copy, $this->manager->parseVideoModeParam('copy', '480p'));
    }

    /** What the parser emits round-trips through the URI the playlist hands back. */
    public function testTheSizedModeRoundTripsThroughItsOwnSegmentUri(): void
    {
        $mode = $this->manager->parseVideoModeParam('h264', '720p');
        $suffix = $this->manager->buildHlsQuerySuffix('sess-id', null, 'full', $mode);

        self::assertSame('?sid=sess-id&vcodec=h264_720', $suffix);
        self::assertSame($mode, $this->manager->parseVideoModeParam('h264_720'));
    }

    /** Three sizes of the same conversion hold different bytes, so three directories. */
    public function testEachConvertedSizeGetsItsOwnDirectory(): void
    {
        $keys = [
            $this->manager->buildHlsSessionKey('42', 0, 'sid', null, 'full', HlsVideoMode::H264),
            $this->manager->buildHlsSessionKey('42', 0, 'sid', null, 'full', HlsVideoMode::H264At1080),
            $this->manager->buildHlsSessionKey('42', 0, 'sid', null, 'full', HlsVideoMode::H264At720),
            $this->manager->buildHlsSessionKey('42', 0, 'sid', null, 'full', HlsVideoMode::H264At480),
        ];

        self::assertSame($keys, array_unique($keys));
    }

    public function testBurnProfileTrimsWhitespace(): void
    {
        self::assertSame('preview', $this->manager->parseSubtitleBurnProfile(" \tPREVIEW\n"));
    }
}

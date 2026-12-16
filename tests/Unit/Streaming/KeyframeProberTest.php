<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\WindowsLongPath;
use App\Streaming\KeyframeProber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

final class KeyframeProberTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private KeyframeProber $prober;

    protected function setUp(): void
    {
        $this->prober = new KeyframeProber(
            self::createStub(LoggerInterface::class),
            ToolPaths::offPath(),
            self::createStub(CommandRunner::class),
        );
    }

    /**
     * Real ffprobe output, captured from ffmpeg 4.1.4, the pre-5.0 field name.
     *
     * The prober asks for `frame=pts_time,pkt_pts_time,key_frame` and ffprobe
     * drops the entry it does not know, so one of these two shapes comes back
     * depending on the installed version. The shape is a property of the box,
     * not of the input. A test that runs real ffprobe can only exercise whichever
     * half this machine produces, so both are pinned here from strings instead.
     */
    private const string OUTPUT_PRE_FFMPEG_5 = <<<'JSON'
        {
            "frames": [
                { "key_frame": 1, "pkt_pts_time": "0.000000" },
                { "key_frame": 1, "pkt_pts_time": "2.000000" },
                { "key_frame": 1, "pkt_pts_time": "4.000000" }
            ]
        }
        JSON;

    /**
     * The same reply as ffmpeg >= 5.0 renders it: pkt_pts_time became pts_time.
     *
     * Constructed from that rename rather than captured, since the development host
     * runs 4.1.4. It is the shape production actually returns, and the reason the
     * prober requests both names at once. With only the old name requested, modern
     * ffprobe returned frames carrying no timestamp field at all and every lookup
     * came back not_found, degrading every seek to the naive grid.
     */
    private const string OUTPUT_FFMPEG_5_PLUS = <<<'JSON'
        {
            "frames": [
                { "key_frame": 1, "pts_time": "0.000000" },
                { "key_frame": 1, "pts_time": "2.000000" },
                { "key_frame": 1, "pts_time": "4.000000" }
            ]
        }
        JSON;

    // parseKeyframeTimes()

    public function testParseKeyframeTimesReadsThePreFfmpeg5FieldName(): void
    {
        self::assertSame([0.0, 2.0, 4.0], $this->prober->parseKeyframeTimes(self::OUTPUT_PRE_FFMPEG_5));
    }

    public function testParseKeyframeTimesReadsTheFfmpeg5FieldName(): void
    {
        self::assertSame([0.0, 2.0, 4.0], $this->prober->parseKeyframeTimes(self::OUTPUT_FFMPEG_5_PLUS));
    }

    public function testParseKeyframeTimesSkipsNonKeyframes(): void
    {
        $json = '{"frames":[{"key_frame":0,"pts_time":"1.000000"},{"key_frame":1,"pts_time":"2.000000"}]}';

        self::assertSame([2.0], $this->prober->parseKeyframeTimes($json));
    }

    public function testParseKeyframeTimesSkipsFramesWithoutAUsableTimestamp(): void
    {
        // A frame carrying no timestamp field is what a version mismatch
        // produces. Drop it rather than coercing null to 0.0, which would
        // claim a keyframe at the start of the file.
        $json = '{"frames":[{"key_frame":1},{"key_frame":1,"pts_time":"N/A"},{"key_frame":1,"pts_time":"3.500000"}]}';

        self::assertSame([3.5], $this->prober->parseKeyframeTimes($json));
    }

    #[DataProvider('unusableOutputs')]
    public function testParseKeyframeTimesReturnsEmptyForUnusableOutput(?string $output): void
    {
        self::assertSame([], $this->prober->parseKeyframeTimes($output));
    }

    /** @return iterable<string, array{?string}> */
    public static function unusableOutputs(): iterable
    {
        yield 'null (shell_exec failed)' => [null];
        yield 'empty string' => [''];
        yield 'not json — ffprobe error text on stderr, which the cmd merges in' => ['ffprobe: No such file or directory'];
        yield 'json without a frames key' => ['{"streams":[]}'];
        yield 'frames is not a list' => ['{"frames":"nope"}'];
    }

    // parseLastKeyframeAtOrBefore()

    public function testParseLastKeyframeAtOrBeforePicksTheLatestNotTheNearest(): void
    {
        // -c:v copy cannot trim mid-GOP: it must start at a keyframe at or
        // before the target, never the closer one after it.
        self::assertSame(4.0, $this->prober->parseLastKeyframeAtOrBefore(self::OUTPUT_FFMPEG_5_PLUS, 5.0));
        self::assertSame(4.0, $this->prober->parseLastKeyframeAtOrBefore(self::OUTPUT_FFMPEG_5_PLUS, 4.0));
        self::assertSame(2.0, $this->prober->parseLastKeyframeAtOrBefore(self::OUTPUT_FFMPEG_5_PLUS, 3.9));
    }

    public function testParseLastKeyframeAtOrBeforeReturnsNullWhenEveryKeyframeIsLater(): void
    {
        // Caller must fall back to the naive grid estimate rather than fail
        // the seek outright. Null is that signal, distinct from 0.0.
        self::assertNull($this->prober->parseLastKeyframeAtOrBefore(
            '{"frames":[{"key_frame":1,"pts_time":"9.000000"}]}',
            5.0,
        ));
    }

    public function testParseLastKeyframeAtOrBeforeReturnsNullForUnusableOutput(): void
    {
        self::assertNull($this->prober->parseLastKeyframeAtOrBefore(null, 5.0));
    }

    // findPrecedingKeyframeTime()

    public function testFindPrecedingKeyframeTimeReturnsZeroForNonPositiveTarget(): void
    {
        // Short-circuits before shelling out at all.
        self::assertSame(0.0, $this->prober->findPrecedingKeyframeTime('/any/path.mkv', 0.0));
        self::assertSame(0.0, $this->prober->findPrecedingKeyframeTime('/any/path.mkv', -5.0));
    }

    public function testFindPrecedingKeyframeTimeFindsThePrecedingFixtureKeyframe(): void
    {
        $commands = self::createStub(CommandRunner::class);
        $commands->method('run')->willReturn(Result::success());
        $commands->method('output')->willReturn(self::OUTPUT_FFMPEG_5_PLUS);
        $prober = new KeyframeProber(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $commands);

        // Keyframes are forced every 2s (0, 2, 4, 6, ...). The keyframe
        // preceding 5s should land on the one at 4s, not jump to 6s.
        $result = $prober->findPrecedingKeyframeTime($this->createTemporaryDirectory('keyframe') . '/source.mkv', 5.0);

        self::assertNotNull($result);
        self::assertLessThanOrEqual(5.0, $result);
        self::assertGreaterThanOrEqual(3.5, $result);
    }

    /** A source past MAX_PATH reaches ffprobe in the extended form a tool opens on Windows. */
    public function testALongSourcePathReachesFfprobeInTheToolSpelling(): void
    {
        $source = '\\\\nas\\media\\' . str_repeat('a', 130) . '\\' . str_repeat('b', 130) . '\\Movie.mkv';
        $argv = [];
        $commands = self::createStub(CommandRunner::class);
        $commands->method('run')->willReturnCallback(static function (CommandLine $command) use (&$argv): Result {
            $argv = $command->argv();

            return Result::success();
        });
        $commands->method('output')->willReturn(self::OUTPUT_FFMPEG_5_PLUS);

        (new KeyframeProber(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $commands))->findPrecedingKeyframeTime($source, 5.0);

        self::assertSame(WindowsLongPath::forToolArgument($source), end($argv));
    }

    /** The real ffprobe still emits the frame fields the parser reads. */
    public function testFindPrecedingKeyframeTimeFindsRealKeyframeOnGeneratedFixture(): void
    {
        $this->skipIfFfmpegUnavailable();
        $fixturePath = $this->generateKeyframeTestFixture();
        $prober = new KeyframeProber(
            self::createStub(LoggerInterface::class),
            ToolPaths::offPath(),
            new CommandRunner(
                new \App\Core\Utils\SystemMonotonicClock(),
                self::createStub(LoggerInterface::class),
                ToolAvailabilityFactory::configured(),
                TempPathProviderFactory::under($this->createTemporaryDirectory('keyframe-prober')),
                new \Tests\Support\Process\NoCommandDeadline(),
            ),
        );

        try {
            // Keyframes are forced every 2s (0, 2, 4, 6, ...). The keyframe
            // preceding 5s should land on the one at 4s, not jump to 6s.
            $result = $prober->findPrecedingKeyframeTime($fixturePath, 5.0);

            self::assertNotNull($result);
            self::assertLessThanOrEqual(5.0, $result);
            self::assertGreaterThanOrEqual(3.5, $result);
        } finally {
            @unlink($fixturePath);
        }
    }

    /** @return iterable<string, array{float, string}> */
    public static function probeWindows(): iterable
    {
        yield 'start clamped to zero' => [5.125, '0.000%5.125'];
        yield 'fifteen second window' => [20.125, '5.125%20.125'];
    }

    #[DataProvider('probeWindows')]
    public function testProbePreservesTheWindowAndClearsOutput(float $target, string $interval): void
    {
        $path = $this->createTemporaryDirectory('keyframe-argv') . '/100% movie!.mkv';
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::once())->method('run')
            ->with(self::callback(static fn(CommandLine $command): bool => $command->argv() === [
                'ffprobe', '-v', 'quiet', '-select_streams', 'v:0', '-skip_frame', 'nokey',
                '-show_entries', 'frame=pts_time,pkt_pts_time,key_frame', '-read_intervals', $interval,
                '-print_format', 'json', $path,
            ]), null, false)->willReturn(Result::success());
        $commands->expects(self::once())->method('output')->willReturn(self::OUTPUT_FFMPEG_5_PLUS);
        $commands->expects(self::once())->method('clearOutput');
        $prober = new KeyframeProber(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $commands);
        self::assertSame(4.0, $prober->findPrecedingKeyframeTime($path, $target));
    }

    /**
     * A late click can ask for a time minutes after the last keyframe, or past the end of the
     * video, where the first look finds none. Each longer one reads only what is new to it.
     */
    public function testALongerLookFollowsAWindowWithoutAKeyframe(): void
    {
        $intervals = [];
        $commands = self::createStub(CommandRunner::class);
        $commands->method('run')->willReturnCallback(static function (CommandLine $command) use (&$intervals): Result {
            $argv = $command->argv();
            $intervals[] = $argv[array_search('-read_intervals', $argv, true) + 1];

            return Result::success();
        });
        $commands->method('output')->willReturnCallback(static function () use (&$intervals): string {
            return count($intervals) < 3 ? '{"frames":[]}' : '{"frames":[{"key_frame":1,"pts_time":"1001.5"}]}';
        });
        $prober = new KeyframeProber(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $commands);

        self::assertSame(1001.5, $prober->findPrecedingKeyframeTime('/media/film.ts', 1216.0));
        self::assertSame(['1201.000%1216.000', '1156.000%1201.000', '976.000%1156.000'], $intervals);
    }

    /**
     * A recording whose clock starts at 40,000 seconds is looked at by its own times, from the
     * start of its clock rather than from 0, in the video track that plays, and answered on the
     * clock the session plays.
     */
    public function testAShiftedFileIsSearchedByItsOwnTimesInThePlayedTrack(): void
    {
        $calls = [];
        $commands = self::createStub(CommandRunner::class);
        $commands->method('run')->willReturnCallback(static function (CommandLine $command) use (&$calls): Result {
            $argv = $command->argv();
            $calls[] = $argv[array_search('-select_streams', $argv, true) + 1] . ' ' . $argv[array_search('-read_intervals', $argv, true) + 1];

            return Result::success();
        });
        $commands->method('output')->willReturnCallback(static function () use (&$calls): string {
            return count($calls) < 2 ? '{"frames":[]}' : '{"frames":[{"key_frame":1,"pts_time":"40000.48"},{"key_frame":1,"pts_time":"40001.5"}]}';
        });
        $prober = new KeyframeProber(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $commands);

        self::assertEqualsWithDelta(1.5, $prober->findPrecedingKeyframeTime('/media/rec.ts', 20.0, 40000.0, 1), 1e-9);
        self::assertSame(['v:1 40005.000%40020.000', 'v:1 40000.000%40005.000'], $calls);
    }

    /** A probe that failed or took too long would do so again, and the click waits meanwhile. */
    public function testAFailedProbeIsNotFollowedByALongerOne(): void
    {
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::once())->method('run')->willReturn(Result::commandFailure('Timed out'));
        $commands->method('output')->willReturn('');
        $prober = new KeyframeProber(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $commands);

        self::assertNull($prober->findPrecedingKeyframeTime('/media/film.ts', 1216.0));
    }

    /** The next segment goes on after the last picture or sound of this one, whichever is later. */
    public function testTheLastPacketOfASegmentIsTheLatestOne(): void
    {
        $answers = ['{"packets":[{"pts_time":"10.5"},{"pts_time":"12.25"},{"pts_time":"N/A"},{"pts_time":"11.0"},{}]}', '{"packets":[]}', 'not json'];
        $commands = self::createStub(CommandRunner::class);
        $commands->method('run')->willReturn(Result::success());
        $commands->method('output')->willReturnOnConsecutiveCalls(...$answers);
        $prober = new KeyframeProber(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $commands);

        self::assertSame(12.25, $prober->lastPacketTime('/hls/seg_00004.ts'));
        self::assertNull($prober->lastPacketTime('/hls/seg_00004.ts'));
        self::assertNull($prober->lastPacketTime('/hls/seg_00004.ts'));
    }

    public function testUnorderedKeyframesAndModernTimestampPrecedence(): void
    {
        $json = '{"frames":[{"key_frame":1,"pts_time":"4","pkt_pts_time":"9"},{"key_frame":1,"pts_time":"2"},{"key_frame":1,"pts_time":"0"}]}';
        self::assertSame([4.0, 2.0, 0.0], $this->prober->parseKeyframeTimes($json));
        self::assertSame(4.0, $this->prober->parseLastKeyframeAtOrBefore($json, 5.0));
        self::assertSame(0.0, $this->prober->parseLastKeyframeAtOrBefore($json, 0.0));
    }

    public function testFailedProbeReturnsNoKeyframeAndClearsItsOutput(): void
    {
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::once())->method('run')->willReturn(Result::commandFailure('Unreadable source'));
        $commands->expects(self::once())->method('output')->willReturn('unusable');
        $commands->expects(self::once())->method('clearOutput');
        $prober = new KeyframeProber(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $commands);
        self::assertNull($prober->findPrecedingKeyframeTime($this->createTemporaryDirectory('keyframe-failure') . '/source.mkv', 3.0));
    }

    private function skipIfFfmpegUnavailable(): void
    {
        @exec('ffmpeg -version 2>&1', $out, $code);
        if ($code !== 0) {
            self::markTestSkipped('ffmpeg is not available in this environment.');
        }
        @exec('ffprobe -version 2>&1', $out, $code);
        if ($code !== 0) {
            self::markTestSkipped('ffprobe is not available in this environment.');
        }
    }

    private function generateKeyframeTestFixture(): string
    {
        $path = $this->createTemporaryDirectory('hls_keyframe_fixture') . '/hls_keyframe_fixture.mp4';
        $cmd = 'ffmpeg -y -f lavfi -i color=c=black:s=64x64:d=8:r=10 '
            . '-force_key_frames "expr:gte(t,n_forced*2)" -c:v libx264 -g 240 -pix_fmt yuv420p '
            . escapeshellarg($path) . ' 2>&1';
        @exec($cmd, $out, $code);
        if ($code !== 0 || !is_file($path)) {
            self::fail('Failed to generate ffmpeg test fixture: ' . implode("\n", $out));
        }
        return $path;
    }
}

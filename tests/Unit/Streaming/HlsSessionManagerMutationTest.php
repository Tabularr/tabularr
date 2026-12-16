<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandLine;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/** Holds preparation guards, skeleton writes, and lock release through a fake supervisor. */
final class HlsSessionManagerMutationTest extends TestCase
{
    use \Tests\Support\Streaming\AnswersSourceProbes;
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, ?float, bool}> */
    public static function preparations(): iterable
    {
        yield 'canceled' => ['canceled', 10.0, false];
        yield 'existing playlist' => ['existing', 10.0, false];
        yield 'live process' => ['live', 10.0, false];
        yield 'positive duration' => ['ready', 10.0, true];
        yield 'zero duration' => ['ready', 0.0, false];
        yield 'negative duration' => ['ready', -1.0, false];
        yield 'unknown length' => ['ready', null, false];
    }

    #[DataProvider('preparations')]
    public function testPreparationRetainsExistingSessionsAndLaunchesOnlyUnclaimedOnes(string $state, ?float $duration, bool $expected): void
    {
        $root = $this->createTemporaryDirectory('hls-preparation');
        $playlist = $root . '/playlist.m3u8';
        $lockPath = $root . '/.hls.lock';
        file_put_contents($lockPath, 'pid:42');
        file_put_contents($root . '/stale.ts', 'old');
        mkdir($root . '/keep');
        if ($state === 'existing') {
            file_put_contents($playlist, 'existing playlist');
        }
        $lock = fopen($lockPath, 'c+');
        self::assertIsResource($lock);
        $guarded = in_array($state, ['canceled', 'existing', 'live'], true);
        $supervisor = $this->createMock(HlsProcessSupervisor::class);
        $supervisor->expects(self::once())->method('acquireSessionLock')->with($lockPath)->willReturn($lock);
        $supervisor->method('isSessionCanceled')->willReturn($state === 'canceled');
        $supervisor->method('readPidFromLock')->willReturn(42);
        $supervisor->method('isPidRunning')->willReturn($state === 'live');
        $supervisor->expects(self::once())->method('releaseSessionLock')->with($lock)
            ->willReturnCallback(static function (mixed $handle): void {
                self::assertIsResource($handle);
                fclose($handle);
            });
        $supervisor->expects($guarded ? self::never() : self::once())->method('launchDetached')
            ->with(self::callback(static function (CommandLine $command) use ($root, $playlist, $expected): bool {
                $argv = $command->argv();
                self::assertSame($root . DIRECTORY_SEPARATOR . '.ffmpeg_out.m3u8', $argv[array_key_last($argv)]);
                self::assertNotContains('-start_number', $argv);
                self::assertContains('[0:v:0][0:s:2]overlay,scale=-2:min(ih\,480)[vsub]', $argv);
                self::assertSame($expected, is_file($playlist));
                self::assertMatchesRegularExpression('/^ts:\d+$/', (string) file_get_contents($root . '/.hls.lock'));
                return true;
            }), $lockPath, $lock);
        // The length is asked only once the guards let the session start.
        $asked = 0;
        $subject = HlsSubject::mediaFile(7, $root . '/source.mkv', static function () use (&$asked, $duration): ?float {
            $asked++;

            return $duration;
        });
        $manager = new HlsSessionManager(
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

        self::assertSame($expected, $manager->prepareHlsSession($subject, 1, 'session', $root, $playlist, $lockPath, 2, 'preview', HlsVideoMode::H264At720));
        self::assertDirectoryExists($root . '/keep');
        self::assertSame($guarded, is_file($root . '/stale.ts'));
        self::assertFalse(is_resource($lock));
        self::assertSame($guarded ? 0 : 1, $asked);
        self::assertSame($expected, is_file($root . '/' . HlsSessionManager::DURATION_FILE));
        if ($expected) {
            $layout = HlsSegmentLayout::grid(10.0);
            self::assertNotNull($layout);
            self::assertSame((new HlsPlaylistBuilder())->buildLayoutPlaylist($layout, '?sid=session&sub=2&burn=preview&vcodec=h264_720'), file_get_contents($playlist));
            self::assertSame($layout->serialize(), file_get_contents($root . '/' . HlsSessionManager::LAYOUT_FILE));
        }
    }

    public function testUnacquirableLockStopsPreparation(): void
    {
        $root = $this->createTemporaryDirectory('hls-no-lock');
        $supervisor = $this->createMock(HlsProcessSupervisor::class);
        $supervisor->expects(self::once())->method('acquireSessionLock')->willReturn(false);
        $supervisor->expects(self::never())->method('launchDetached');
        $supervisor->expects(self::never())->method('releaseSessionLock');
        $manager = new HlsSessionManager(self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), new HlsPlaylistBuilder(), new HlsFfmpegCommandBuilder(self::createStub(FfmpegCapabilities::class), ToolPaths::offPath()), $supervisor, new MatroskaKeyframeIndex(self::createStub(LoggerInterface::class)), new Mp4KeyframeIndex(self::createStub(LoggerInterface::class)), self::sourceProbe(), new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)), \Tests\Support\Files\ProbeGuardFactory::probesEverything());
        self::assertFalse($manager->prepareHlsSession(HlsSubject::mediaFile(7, $root . '/source', static fn(): float => 10.0), 0, 'session', $root, $root . '/playlist', $root . '/lock', null, 'full'));
    }
}

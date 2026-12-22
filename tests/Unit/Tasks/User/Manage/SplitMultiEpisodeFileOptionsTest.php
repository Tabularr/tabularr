<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Splitting\BlackScreenDetector;
use App\MediaProcessing\Splitting\MediaSplitter;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsASplitEpisodeResolver;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * Three literals decided where this task cuts a double-episode file, and one of them was
 * commented "Tweak or set to null to disable downscaling". An instruction to edit the
 * source, which is the habit this whole exercise exists to end.
 *
 * BlackScreenDetector and SplitSegmentNamer are both final, so both are real here.
 * That turns out to be the better test anyway: the only thing stubbed is the process
 * call, so what is asserted is the actual ffmpeg command the options produce. `-ss` and
 * `-t` for the window, `scale=iw/N` for the downscale. Every run is a dry run and no
 * ffmpeg executes.
 */
final class SplitMultiEpisodeFileOptionsTest extends TestCase
{
    use BuildsASplitEpisodeResolver;
    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    private string $tempDir;
    private string $source;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('split-options');
        // BlackScreenDetector refuses a path that does not exist, so this is a real file.
        $this->source = $this->tempDir . '/Show - S01E01-E02 - Title.mkv';
        file_put_contents($this->source, 'not really a video');
    }

    /**
 * Runs the task and returns the ffmpeg command(s) it asked to run.
 *
 * @param array<string, mixed> $options
 * @return list<string>
 */
    private function ffmpegCommands(array $options, float $durationSeconds = 3600.0): array
    {
        $commands = [];

        $execCommand = self::createStub(CommandRunner::class);
        $execCommand->method('run')->willReturnCallback(
            static function (CommandLine $command) use (&$commands): Result {
                $commands[] = $command->render();
                return Result::success();
            },
        );
        // A black screen 1s into whatever window was asked for, so a candidate is always
        // found and the task proceeds to its dry-run gate instead of aborting.
        $execCommand->method('output')->willReturn('black_start:1.0 black_end:2.0 black_duration:1.0');
        $execCommand->method('returnCode')->willReturn(0);

        $record = new MediaInfoRecord(general: new MediaInfoGeneral(duration: $durationSeconds));
        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($record, 'ok'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(true);
        $masterOptions->method('isDebug')->willReturn(false);
        $config->method('getTrashDir')->willReturn('');

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new SplitMultiEpisodeFile(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediainfoService,
            // Final, and never reached: the dry-run gate returns before the split.
            new MediaSplitter(
                new SplitSegmentNamer(),
                $execCommand,
                self::createStub(ResultHandler::class),
                self::createStub(LoggerInterface::class),
                ToolPaths::offPath(),
                $this->guardedTransfer($this->tempDir, FileTransferFactory::sameDevice()),
                OutputTempPaths::alwaysReturning('/unused/.tmp/source.mkv'),
                namePolicy: \Tests\Support\Config\FixedLongNameConfig::policy(),
                partWriter: \Tests\Support\SplitPartWriterFactory::plain(),
                exactCutter: \Tests\Support\ExactCutterFactory::unread(),
                trackProperties: \Tests\Support\TrackPropertiesFactory::none(),
            ),
            \Tests\Support\SplitCutFinderFactory::with(new BlackScreenDetector(
                $execCommand,
                self::createStub(ResultHandler::class),
                self::createStub(LoggerInterface::class),
                ToolPaths::offPath(),
            )),
            $this->resolverParsingFromTheFilename(),
            new SplitSegmentNamer(),
            $this->trashPaths(),
            $runOptions,
            self::createStub(StagedOutputInstaller::class),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
            \Tests\Support\SplitSubtitleCutters::under(sys_get_temp_dir()),
            self::createStub(\App\MediaProcessing\Splitting\SplitSidecarRows::class),
            self::createStub(\App\Tasks\Staging\StagedOutputHolder::class),
            \Tests\Support\SidecarFilesFactory::findingNothing(),
            new \App\Tasks\Plans\TaskPlanRegistry(),
            \Tests\Support\SeriesEpisodeLengths::unknown(),
            \Tests\Support\ExactCutterFactory::unread(),
        );

        $result = $task->processItem(new TaskRunFile($this->source));

        // Guard the precondition. If the filename stopped parsing as multi-episode the
        // task would return before scanning anything, and every assertion below would be
        // vacuously true against an empty list.
        self::assertTrue($result->isSuccess(), 'expected the run to reach the dry-run gate');
        self::assertNotSame([], $commands, 'the task must have asked ffmpeg for something');

        return $commands;
    }

    /**
 * The window the task asked ffmpeg to scan, recovered from the real command:
 * `-ss <start>` and `-t <duration>`.
 *
 * The quote character is whatever escapeshellarg() emits, which is a double quote on
 * Windows and a single quote everywhere else. This test is written on the former and
 * runs on the latter, so it must not care.
 *
 * @return array{start: float, end: float}
 */
    private function windowOf(string $command): array
    {
        // `fail()` rather than an assert*: it returns never, so both the test and the
        // analyzer learn that the capture groups exist below.
        // Quotes optional: a bare number needs none, and CommandLine only quotes what
        // would otherwise be split. The value is what this reads, not its packaging.
        if (preg_match('/-ss ["\']?([0-9.]+)["\']?/', $command, $ss) !== 1) {
            self::fail("no -ss in: $command");
        }
        if (preg_match('/-t ["\']?([0-9.]+)["\']?/', $command, $t) !== 1) {
            self::fail("no -t in: $command");
        }

        $start = (float) $ss[1];

        return ['start' => $start, 'end' => $start + (float) $t[1]];
    }

    // intro_padding_seconds

    /**
 * A 2-episode 3600s file has one expected cut at 1800s, pushed 30s later by the
 * shipped padding, with a ±360s (10%) window around it.
 */
    public function testTheDefaultPadsTheExpectedCutByThirtySeconds(): void
    {
        $commands = $this->ffmpegCommands([]);

        self::assertCount(1, $commands, 'two episodes means exactly one cut to find');
        $window = $this->windowOf($commands[0]);
        self::assertEqualsWithDelta(1470.0, $window['start'], 0.001, '1830 - 360');
        self::assertEqualsWithDelta(2190.0, $window['end'], 0.001, '1830 + 360');
    }

    public function testRaisingTheIntroPaddingMovesTheWindowLater(): void
    {
        // Expected cut 1800 + 90 = 1890, window still ±360.
        $window = $this->windowOf($this->ffmpegCommands(['intro_padding_seconds' => 90])[0]);

        self::assertEqualsWithDelta(1530.0, $window['start'], 0.001);
        self::assertEqualsWithDelta(2250.0, $window['end'], 0.001);
    }

    public function testZeroIntroPaddingSearchesAroundTheExactFraction(): void
    {
        $window = $this->windowOf($this->ffmpegCommands(['intro_padding_seconds' => 0])[0]);

        self::assertEqualsWithDelta(1440.0, $window['start'], 0.001, '1800 - 360');
        self::assertEqualsWithDelta(2160.0, $window['end'], 0.001, '1800 + 360');
    }

    // cut_search_window_ratio

    public function testNarrowingTheSearchWindowShrinksTheScannedRange(): void
    {
        // ±36s around the target, which the intro moves 18s rather than 30s, because it moves
        // the target at most half the window.
        $window = $this->windowOf($this->ffmpegCommands(['cut_search_window_ratio' => 0.01])[0]);

        self::assertEqualsWithDelta(1782.0, $window['start'], 0.001);
        self::assertEqualsWithDelta(1854.0, $window['end'], 0.001);
    }

    public function testWideningTheSearchWindowGrowsTheScannedRange(): void
    {
        // ±900s around 1830.
        $window = $this->windowOf($this->ffmpegCommands(['cut_search_window_ratio' => 0.25])[0]);

        self::assertEqualsWithDelta(930.0, $window['start'], 0.001);
        self::assertEqualsWithDelta(2730.0, $window['end'], 0.001);
    }

    /**
 * A fractional ratio has to survive as a fraction. This is the exact shape that gets
 * silently int-cast to 0 when a number field forgets its fractional `step`. Which
 * here would collapse the window onto a single instant and find nothing.
 */
    public function testTheSearchWindowRatioSurvivesAsAFraction(): void
    {
        $window = $this->windowOf($this->ffmpegCommands(['cut_search_window_ratio' => 0.05])[0]);

        self::assertEqualsWithDelta(1650.0, $window['start'], 0.001, '1830 - 180');
        self::assertEqualsWithDelta(2010.0, $window['end'], 0.001, '1830 + 180');
    }

    // blackdetect_downscale_factor

    public function testTheDefaultDownscalesByTwo(): void
    {
        self::assertStringContainsString('scale=iw/2:-1', $this->ffmpegCommands([])[0]);
    }

    public function testRaisingTheDownscaleFactorReachesTheFiltergraph(): void
    {
        self::assertStringContainsString(
            'scale=iw/4:-1',
            $this->ffmpegCommands(['blackdetect_downscale_factor' => 4])[0],
        );
    }

    /** 1 means "do not downscale", which the detector says by omitting the filter. */
    public function testADownscaleFactorOfOneDropsTheScaleFilterEntirely(): void
    {
        $command = $this->ffmpegCommands(['blackdetect_downscale_factor' => 1])[0];

        self::assertStringNotContainsString('scale=iw', $command);
        self::assertStringContainsString('blackdetect=', $command, 'the detection itself must still happen');
    }

    // black detection thresholds

    public function testTheDefaultBlackThresholdsReachTheFilter(): void
    {
        self::assertStringContainsString('blackdetect=d=0.08:pic_th=0.98:pix_th=0.12', $this->ffmpegCommands([])[0]);
    }

    public function testTheBlackThresholdOptionsReachTheFilter(): void
    {
        $command = $this->ffmpegCommands([
            'black_min_seconds'    => 0.5,
            'black_picture_ratio'   => 0.9,
            'black_pixel_luminance' => 0.2,
        ])[0];

        self::assertStringContainsString('blackdetect=d=0.5:pic_th=0.9:pix_th=0.2', $command);
    }

    private function trashPaths(): TrashPathProvider
    {
        $provider = self::createStub(TrashPathProvider::class);
        $provider->method('getTrashFile')->willReturn(Result::successWithString('/archive/source.mkv.trashed'));
        return $provider;
    }
    /** Three episodes search both expected cuts and retain a window beginning at zero. */
    public function testThreeEpisodesSearchBothCutsInOrder(): void
    {
        $this->source = $this->tempDir . '/Show S01E01-E03.mkv';
        file_put_contents($this->source, 'video');

        $commands = $this->ffmpegCommands(['intro_padding_seconds' => 0, 'cut_search_window_ratio' => 0.5], 3000.0);

        self::assertCount(2, $commands);
        self::assertStringNotContainsString('-ss ', $commands[0]);
        self::assertStringContainsString('-t 2500 ', $commands[0]);
        self::assertSame(['start' => 500.0, 'end' => 3000.0], $this->windowOf($commands[1]));
    }

}

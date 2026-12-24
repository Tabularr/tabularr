<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\DurationToleranceValidator;
use App\MediaProcessing\Conversion\DvdSubtitleInputs;
use App\MediaProcessing\Conversion\MkvConversion;
use App\MediaProcessing\Conversion\MkvConversionFailure;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Convert\ConvertToMkv;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Mp4VideoEndFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\UnreadSourceFactory;

/**
 * Direct unit tests for ConvertToMkv::processItem().
 *
 * Mirrors ConvertToMp4Test but through the mkvmerge remux path. The load-bearing case
 * tests the WIRING to the live DurationToleranceValidator: an out-of-tolerance remux is
 * surfaced as a failure and never reaches finalize(). No filesystem access.
 */
#[AllowMockObjectsWithoutExpectations]
final class ConvertToMkvTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use \Tests\Support\Temp\CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\ProvidesDeniedMutationClaim;
    use \Tests\Support\Tasks\ProvidesTaskFileInstaller;

    /** @var RunOptions&Stub */
    private RunOptions $runOptions;

    private Config&Stub $config;
    private MkvMergeProcessor&MockObject $mkvMerge;
    private MediaInfoService&MockObject $mediainfo;
    private TaskRunOptions $taskRunOptions;

    private DvdSubtitleInputs&\PHPUnit\Framework\MockObject\Stub $dvdSubtitles;

    /** @var array{files: list<string>|null, gap: string} what the DVD beside the source gives */
    private array $dvd = ['files' => null, 'gap' => ''];

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->runOptions->method('isIgnoreErrors')->willReturn(false);
        $this->runOptions->method('getDelaySeconds')->willReturn(0);

        $this->mkvMerge = $this->createMock(MkvMergeProcessor::class);
        $this->mkvMerge->method('getTempFile')->willReturn('/tmp/out.mkv');
        $this->mediainfo = $this->createMock(MediaInfoService::class);
        $this->taskRunOptions = new TaskRunOptions();
        $this->dvdSubtitles = self::createStub(DvdSubtitleInputs::class);
        $this->dvdSubtitles->method('of')->willReturnCallback(fn(): Result => Result::successWithArray($this->dvd));
    }

    private function task(): ConvertToMkv
    {
        return new ConvertToMkv(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new MkvConversion($this->mkvMerge, $this->mediainfo, new DurationToleranceValidator(), self::createStub(ResultHandler::class), \Tests\Support\Mp4VideoEndFactory::reading()),
            LiveFileQueryFactory::create(),
            $this->taskRunOptions,
            $this->dvdSubtitles,
        );
    }

    private function primeDurations(?float $original, ?float $output): void
    {
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: $original)), 'orig'),
        );
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: $output)), 'out'),
        );
    }

    /** The task installs only verified output and retains originals on collisions and transfer failures. */
    #[\PHPUnit\Framework\Attributes\DataProvider('conversionTransfers')]
    public function testConversionUsesTheRealInstaller(string $mode): void
    {
        $dir = $this->createTemporaryDirectory('convert-mkv-transfer');
        $source = $dir . '/Movie.avi';
        $output = $dir . '/output.mkv';
        $destination = $dir . '/Movie.mkv';
        $trash = $dir . '/trash/Movie.avi';
        mkdir(dirname($trash));
        $bytes = "\x1A\x45\xDF\xA3muxed";
        file_put_contents($source, 'original');
        if ($mode === 'collision') {
            file_put_contents($destination, 'other');
        }
        $options = \Tests\Support\RunOptionsFactory::with(['dry_run' => $mode === 'dry', 'ignore_errors' => true]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($options);
        $temps = new \Tests\Support\LedgeredOutputTempPaths($output);
        $transfer = match ($mode) {
            'cross-device' => \Tests\Support\FileTransferFactory::crossDevice(),
            'stream-failure' => \Tests\Support\FileTransferFactory::crossDevice(true),
            'read-only' => \Tests\Support\FileTransferFactory::readOnlyUnder($dir),
            default => \Tests\Support\FileTransferFactory::sameDevice(),
        };
        $installer = $this->temporaryInstaller($this->taskFileInstaller($destination, $trash, $options, $transfer, $temps), $destination, $trash);
        $runner = self::createStub(\App\Core\Process\CommandRunner::class);
        $runner->method('timedOut')->willReturn($mode === 'timeout');
        $commands = [];
        $runner->method('run')->willReturnCallback(static function (\App\Core\Process\CommandLine $command) use (&$commands, $output, $bytes, $mode): Result {
            $commands[] = $command->argv();
            file_put_contents($output, $bytes);
            return match ($mode) {
                'stopped' => Result::noOp('command stopped'),
                'timeout' => Result::commandFailure('command timed out'),
                default => Result::successWithInt(0),
            };
        });
        $paths = \Tests\Support\ToolPaths::offPath();
        $logger = self::createStub(LoggerInterface::class);
        $sourceTracks = self::createStub(\App\MediaProcessing\Pipeline\Services\MkvSourceTracks::class);
        $sourceTracks->method('options')->willReturn(Result::successWithArray([]));
        $processor = new MkvMergeProcessor($logger, new ResultHandler($logger), $installer, $temps, $runner, $paths, $sourceTracks, UnreadSourceFactory::reading(), Mp4VideoEndFactory::reading());
        $this->primeDurations(3600.0, 3600.0);
        $task = new ConvertToMkv($config, $logger, new ResultHandler($logger), new MkvConversion($processor, $this->mediainfo, new DurationToleranceValidator(), new ResultHandler($logger), \Tests\Support\Mp4VideoEndFactory::reading()), LiveFileQueryFactory::create(), $this->taskRunOptions, $this->dvdSubtitles);
        $file = new TaskRunFile($source);
        if ($mode === 'locked') {
            $this->denyMutation($task, $file);
        }
        $result = $task->processItem($file);
        $success = in_array($mode, ['same-device', 'cross-device'], true);
        $untouched = in_array($mode, ['dry', 'locked'], true);
        $interrupted = in_array($mode, ['stopped', 'timeout'], true);

        self::assertSame([
            $success || $mode === 'dry', $mode === 'dry', $mode === 'locked', !$success && !$untouched && !$interrupted,
            $success ? null : 'original', $success ? $bytes : ($mode === 'collision' ? 'other' : null),
            $success ? 'original' : null, $success ? $destination : null,
            $untouched ? [] : [['mkvmerge', '-o', $output, $source]],
        ], [
            $result->isSuccess(), ($result->isSuccess() && $result->getValue() instanceof ProcessOutcome && $result->getValue()->wouldChange), $result->isRuntimeFailure(), $result->isFileSystemFailure(),
            is_file($source) ? file_get_contents($source) : null, is_file($destination) ? file_get_contents($destination) : null,
            is_file($trash) ? file_get_contents($trash) : null, $file->getReplacement()?->installedPath, $commands,
        ]);
        self::assertSame($interrupted, ($result->isCommandFailure()));
    }

    /** @return array<string, array{string}> */
    public static function conversionTransfers(): array
    {
        return array_combine(
            ['same-device', 'cross-device', 'stream-failure', 'read-only', 'collision', 'dry', 'locked', 'stopped', 'timeout'],
            array_map(static fn(string $mode): array => [$mode], ['same-device', 'cross-device', 'stream-failure', 'read-only', 'collision', 'dry', 'locked', 'stopped', 'timeout']),
        );
    }

    /**
 * A source that is ALREADY an MKV is skipped without any conversion. The
 * `!= 'mkv'` guard only fires in QUERY search mode; the FileSearch/FileFilter
 * discovery path relies solely on include_extensions, and an empty include_extensions lets
 * MKVs through. processItem() is the choke point that must enforce it. So an
 * already-MKV item never reaches remux/finalize and reports Skipped, not a change.
 */
    public function testAlreadyMkvIsSkippedWithoutConversion(): void
    {
        $this->mediainfo->expects($this->never())->method('getMediaInfoWithInMemoryFallback');
        $this->mkvMerge->expects($this->never())->method('remux');
        $this->mkvMerge->expects($this->never())->method('finalize');

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertFalse($outcome->changed);
    }

    public function testAlreadyMkvIsSkippedCaseInsensitively(): void
    {
        $this->mkvMerge->expects($this->never())->method('remux');

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.MKV'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
    }

    /**
 * The skip is not unconditional. Include_exts is the escape hatch. When the
 * user explicitly lists 'mkv', remuxing an existing MKV is a deliberate request
 * (rebuild container / strip tags), so it runs through to a real conversion.
 */
    public function testExplicitMkvInIncludeExtensionsConvertsExistingMkv(): void
    {
        $this->runOptions->method('getIncludeExtensions')->willReturn(['mkv']);
        $this->primeDurations(3600.0, 3600.2);
        $this->mkvMerge->method('remux')->willReturn(Result::success());
        $this->mkvMerge->method('finalize')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertFalse($outcome->isSkipped());
    }

    /**
 * The run's flags must reach the processor. These processors are container
 * singletons that one worker reuses for every job it drains, so a missing
 * setIsDryRun() does not default to "off". It keeps whatever the PREVIOUS job
 * left there, which for a file-rewriting task is a real-file accident. Every one
 * of these lines could be deleted with the whole suite green until this existed.
 *
 * setFinalize(false) is the task's own decision rather than a run option: the
 * rebuilt file is staged and only installed once the duration check has passed.
 */
    public function testTheRunFlagsAndTheStagingDecisionReachTheProcessor(): void
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(false);
        $masterOptions->method('isIgnoreErrors')->willReturn(true);
        $masterOptions->method('getDelaySeconds')->willReturn(7);

        $this->primeDurations(3600.0, 3600.2);
        $this->mkvMerge->method('remux')->willReturn(Result::success());
        $this->mkvMerge->method('finalize')->willReturn(Result::success());

        $this->mkvMerge->expects($this->once())->method('setIsDryRun')->with(false);
        $this->mkvMerge->expects($this->once())->method('setIsIgnoreErrors')->with(true);
        $this->mkvMerge->expects($this->once())->method('setFinalize')->with(false);

        $task = new ConvertToMkv(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new MkvConversion($this->mkvMerge, $this->mediainfo, new DurationToleranceValidator(), self::createStub(ResultHandler::class), \Tests\Support\Mp4VideoEndFactory::reading()),
            LiveFileQueryFactory::create(),
            $this->taskRunOptions,
            $this->dvdSubtitles,
        );

        self::assertTrue($task->processItem(new TaskRunFile('/library/Movie.avi'))->isSuccess());
    }

    public function testGetSearchQueryExcludesMkvWhenNotExplicitlyIncluded(): void
    {
        $query = $this->task()->getSearchQuery();

        self::assertNotNull($query);
        // The exclusion rides as a bound placeholder; assert both the operator and the value.
        self::assertStringContainsString('LOWER(mf.file_extension) != ', $query->sql);
        self::assertContains(['mkv', SQLITE3_TEXT], array_values($query->bindings));
    }

    public function testGetSearchQueryKeepsMkvWhenExplicitlyIncluded(): void
    {
        $this->runOptions->method('getIncludeExtensions')->willReturn(['mkv', 'avi']);

        $query = $this->task()->getSearchQuery();

        self::assertNotNull($query);
        // No target-extension exclusion, so the user's opt-in survives into discovery.
        self::assertStringNotContainsString('LOWER(mf.file_extension) != ', $query->sql);
    }

    public function testOriginalDurationLookupFailureIsForwarded(): void
    {
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::commandFailure('mediainfo down'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the original duration', $result->getMessage());
        self::assertSame('mediainfo down', $result->getCause()?->getMessage());
    }

    public function testMissingOriginalDurationIsInvalidMetadata(): void
    {
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 0.0)), 'orig'),
        );

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not read the original duration', $result->getMessage());
    }

    public function testDryRunIsADryRunNoOp(): void
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(true);
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3600.0)), 'orig'),
        );
        $this->mkvMerge->expects($this->never())->method('remux');

        $task = new ConvertToMkv(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new MkvConversion($this->mkvMerge, $this->mediainfo, new DurationToleranceValidator(), self::createStub(ResultHandler::class), \Tests\Support\Mp4VideoEndFactory::reading()),
            LiveFileQueryFactory::create(),
            $this->taskRunOptions,
            $this->dvdSubtitles,
        );

        $result = $task->processItem(new TaskRunFile('/library/Movie.avi'));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
    }

    /** A DVD's subtitles go into the mkvmerge run, and are taken off the processor after it, which converts file after file. */
    public function testTheSubtitlesOfADvdAreAdded(): void
    {
        $this->primeDurations(3600.0, 3600.0);
        $this->dvd = ['files' => ['/tmp/en.idx'], 'gap' => ''];
        $this->mkvMerge->method('remux')->willReturn(Result::successWithString(''));
        $this->mkvMerge->method('finalize')->willReturn(Result::successWithString('/library/VTS_01_1.mkv'));
        $set = [];
        $this->mkvMerge->method('setSubtitleFiles')->willReturnCallback(static function (?array $files) use (&$set): void {
            $set[] = $files;
        });

        self::assertTrue($this->task()->processItem(new TaskRunFile('/library/VTS_01_1.VOB'))->isSuccess());
        self::assertSame([['/tmp/en.idx'], null], $set);
    }

    /** A subtitle mkvmerge left out of a VOB file is reported with the IFO file that is missing. */
    public function testALeftOutSubtitleOfAVobNamesTheMissingIfoFile(): void
    {
        $this->dvd = ['files' => null, 'gap' => 'VTS_01_0.IFO is not beside the VOB file.'];
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 60.0), textTracks: [new \App\MediaInfo\Models\MediaInfoText(format: 'RLE')])),
        );
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 60.0))));
        $this->mkvMerge->method('remux')->willReturn(Result::successWithString(''));
        $this->mkvMerge->method('finalize')->willReturn(Result::successWithString('/library/VTS_01_1.mkv'));

        $outcome = $this->task()->processItem(new TaskRunFile('/library/VTS_01_1.VOB'))->getValue();

        self::assertSame('mkvmerge left out 1 subtitle track. VTS_01_0.IFO is not beside the VOB file.', $outcome->reviewReason);
    }

    public function testRemuxFailureIsForwarded(): void
    {
        $this->primeDurations(3600.0, 3600.0);
        $this->mkvMerge->method('remux')->willReturn(Result::commandFailure('mkvmerge exited 2'));
        $this->mkvMerge->expects($this->never())->method('finalize');

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not remux the file', $result->getMessage());
        self::assertSame('mkvmerge exited 2', $result->getCause()?->getMessage());
    }

    /**
     * An MP4 whose edit list hides its first 7 seconds becomes an MKV that shows them, so the row names them as the
     * cause. A length that they do not explain is still named by itself.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('outputsOfAFileThatHidesItsStart')]
    public function testSecondsTheOriginalHidesAreNamedAsTheCause(float $output, string $message): void
    {
        $path = $this->createTemporaryDirectory('hidden-start') . '/Movie.mp4';
        file_put_contents($path, \Tests\Support\Streaming\Mp4Fixture::videos([['frames' => 1440, 'edits' => [170002], 'offset' => 2002]]));
        $this->primeDurations(53.51, $output);
        $this->mkvMerge->method('remux')->willReturn(Result::success());
        $this->mkvMerge->expects($this->never())->method('finalize');

        $result = $this->task()->processItem(new TaskRunFile($path));

        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getMessage());
        self::assertFileExists($path);
    }

    /** mkvmerge leaves out what no player shows, and the MKV takes the original's place, so the row says what is not in it. */
    public function testFramesBeforeTheFirstKeyframeAreNamedOnTheRow(): void
    {
        $path = $this->createTemporaryDirectory('no-keyframe') . '/Movie.mp4';
        file_put_contents($path, \Tests\Support\Streaming\Mp4Fixture::videos([['frames' => 2400, 'codec' => 'hvc1', 'sync' => [207, 457]]]));
        $this->primeDurations(100.0, 100.0);
        $this->mkvMerge->method('remux')->willReturn(Result::success());
        $this->mkvMerge->method('finalize')->willReturn(Result::success());

        $outcome = $this->task()->processItem(new TaskRunFile($path))->getValue();

        self::assertInstanceOf(\App\Tasks\Batch\Results\ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertNull($outcome->reviewReason);
        self::assertContains('The original does not start on a keyframe, so the MKV leaves out its first 206 frames, which no player can show.', array_column($outcome->report->details ?? [], 'text'));
    }

    /** @return array<string, array{float, string}> */
    public static function outputsOfAFileThatHidesItsStart(): array
    {
        return [
            'longer by the hidden seconds' => [60.531, "The file hides its start, which an MKV would show\nThe original holds 7 seconds at its start that a player leaves out, and the MKV would show them. The original stays where it was."],
            'longer by more than that' => [90.0, "The converted file's duration differs from the original\nOriginal: 53.510 s, output: 90.000 s"],
            'shorter' => [46.5, "The converted file's duration differs from the original\nOriginal: 53.510 s, output: 46.500 s"],
        ];
    }

    /**
 * THE WIRING TEST. A 3600s original coming back 3000s is 600s of drift, past the
 * default allowance of max(1, 3600*0.01)=36s. The live validator rejects it, the task
 * surfaces that failure, and finalize() is never reached.
 */
    public function testDurationMismatchAfterRemuxIsSurfacedAsFailure(): void
    {
        $this->primeDurations(3600.0, 3000.0);
        $this->mkvMerge->method('remux')->willReturn(Result::success());
        $this->mkvMerge->expects($this->never())->method('finalize');

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString("The converted file's duration differs from the original", $result->getMessage());
    }

    public function testRaisedToleranceRatioLetsTheDriftThrough(): void
    {
        $this->taskRunOptions->initialize(['duration_tolerance_ratio' => 0.5]);
        $this->primeDurations(3600.0, 3000.0);
        $this->mkvMerge->method('remux')->willReturn(Result::success());
        $this->mkvMerge->method('finalize')->willReturn(Result::success());

        self::assertTrue($this->task()->processItem(new TaskRunFile('/library/Movie.avi'))->isSuccess());
    }

    public function testTempOutputDurationMissingIsInvalidMetadata(): void
    {
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3600.0)), 'orig'),
        );
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: null)), 'out'),
        );
        $this->mkvMerge->method('remux')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not read the output duration', $result->getMessage());
    }

    public function testFinalizeFailureIsForwarded(): void
    {
        $this->primeDurations(3600.0, 3600.2);
        $this->mkvMerge->method('remux')->willReturn(Result::success());
        $this->mkvMerge->method('finalize')->willReturn(Result::commandFailure('install failed'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not install the converted file', $result->getMessage());
        self::assertSame('install failed', $result->getCause()?->getMessage());
    }

    public function testSuccessfulConversionMarksChangedAndNeedsUpdate(): void
    {
        $this->primeDurations(3600.0, 3600.2);
        $this->mkvMerge->method('remux')->willReturn(Result::success());
        $this->mkvMerge->method('finalize')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
    }

    /** The row says how many frames are missing, and the original is not replaced. */
    public function testAnOutputThatLacksFramesIsNotInstalledAndTheRowSaysSo(): void
    {
        $this->primeDurations(3600.0, 3600.0);
        $said = "The new MKV does not hold the whole video\n51 frames are missing. The original has 2,400 frames, and the new MKV has 2,349. The original stays where it was.";
        $this->mkvMerge->expects(self::once())->method('remux')->willReturn(Result::commandFailure($said)->withFailureReason(MkvConversionFailure::FramesMissing));
        $this->mkvMerge->expects(self::never())->method('finalize');

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertTrue($result->isFailure());
        self::assertSame($said, $result->getMessage());
    }

    /**
     * mkvmerge leaves out a track it cannot read and says nothing, as it does with QuickTime text.
     * Such an output waits in Staged Files with Finished Output set to Install, because the source would go to
     * the trash with the track.
     *
     * @param list<int> $before Audio and subtitle tracks of the source.
     * @param list<int> $after The same of the output.
     */
    #[TestWith([[1, 1], [1, 1], ''])]
    #[TestWith([[1, 2], [1, 1], 'mkvmerge left out 1 subtitle track.'])]
    #[TestWith([[2, 3], [1, 1], 'mkvmerge left out 1 audio track and 2 subtitle tracks.'])]
    #[TestWith([[1, 1], [2, 2], ''])]
    public function testAnOutputMissingATrackWaitsForALook(array $before, array $after, string $reason): void
    {
        $this->primeTracks($before, $after);
        $item = new TaskRunFile('/library/Movie.mov');

        $outcome = $this->task()->processItem($item)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame($reason === '' ? null : $reason, $outcome->reviewReason);
        self::assertSame($reason !== '', $item->holdsOutput());
        self::assertSame($reason === '' ? [] : [$reason], array_values(array_filter(
            array_column($outcome->report->details ?? [], 'text'),
            static fn(string $text): bool => str_contains($text, 'left out'),
        )));
    }

    /** Captions inside the video are copied with it, so MediaInfo listing them is no track lost. */
    public function testCaptionsInsideTheVideoAreNotATrackLeftOut(): void
    {
        $this->primeTracks([1, 0], [1, 0], [new MediaInfoText(format: 'EIA-608')]);
        $item = new TaskRunFile('/library/Movie.ts');

        $outcome = $this->task()->processItem($item)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNull($outcome->reviewReason);
        self::assertFalse($item->holdsOutput());
    }

    /** A QuickTime caption track is a stream of its own, and mkvmerge leaves it out. */
    public function testACaptionTrackOfItsOwnIsATrackLeftOut(): void
    {
        $this->primeTracks([1, 0], [1, 0], [new MediaInfoText(streamOrder: 2, format: 'EIA-608')]);
        $item = new TaskRunFile('/library/Movie.mov');

        $outcome = $this->task()->processItem($item)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('mkvmerge left out 1 subtitle track.', $outcome->reviewReason);
    }

    /** The notice says what a conversion does with subtitles, as the lab run of 2026-11-24 found. */
    public function testTheNoticeSaysWhatHappensToSubtitles(): void
    {
        $task = (new \ReflectionClass(ConvertToMkv::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertStringContainsString('MP4 text subtitles become SRT', $task->notice['message'] ?? '');
        self::assertStringNotContainsString('preserved', $task->notice['message'] ?? '');
    }

    /**
     * @param list<int> $before
     * @param list<int> $after
     * @param list<MediaInfoText> $captions
     */
    private function primeTracks(array $before, array $after, array $captions = []): void
    {
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(self::record($before, $captions)));
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject(self::record($after)));
        $this->mkvMerge->method('remux')->willReturn(Result::success());
        $this->mkvMerge->method('finalize')->willReturn(Result::success());
    }

    /**
     * @param list<int> $counts
     * @param list<MediaInfoText> $captions
     */
    private static function record(array $counts, array $captions = []): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3600.0),
            audioTracks: array_fill(0, $counts[0] ?? 0, new MediaInfoAudio()),
            textTracks: [...array_fill(0, $counts[1] ?? 0, new MediaInfoText(format: 'Timed Text')), ...$captions],
        );
    }

    /** Invalid durations from either probe stop before installation. */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidDurations')]
    public function testInvalidDurationNeverInstallsOutput(bool $original, MediaInfoRecord $invalid): void
    {
        $valid = new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3600.0));
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($original ? $invalid : $valid));
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($original ? $valid : $invalid));
        $this->mkvMerge->expects($original ? self::never() : self::once())->method('remux')->willReturn(Result::success());
        $this->mkvMerge->expects(self::never())->method('finalize');
        self::assertTrue($this->task()->processItem(new TaskRunFile('/library/Movie.avi'))->isInvalidMetadataFailure());
    }

    /** @return iterable<string, array{bool, MediaInfoRecord}> */
    public static function invalidDurations(): iterable
    {
        foreach ([true, false] as $original) {
            foreach (['absent general' => new MediaInfoRecord(), 'zero' => new MediaInfoRecord(general: new MediaInfoGeneral(duration: 0.0)), 'negative' => new MediaInfoRecord(general: new MediaInfoGeneral(duration: -1.0))] as $key => $record) {
                yield ($original ? 'original ' : 'output ') . $key => [$original, $record];
            }
        }
    }

    public function testAnExplicitTargetExtensionAcceptsCaseAndWhitespace(): void
    {
        $this->runOptions->method('getIncludeExtensions')->willReturn([' MKV ']);
        $this->primeDurations(3600.0, 3600.0);
        $this->mkvMerge->expects(self::once())->method('remux')->willReturn(Result::success());
        $this->mkvMerge->expects(self::once())->method('finalize')->willReturn(Result::success());
        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, false], [$outcome->changed, $outcome->isSkipped()]);
    }

    public function testDiscoveryQuerySelectsOnlyLiveRequestedContainers(): void
    {
        $this->runOptions->method('getIncludeExtensions')->willReturn([' AVI ', 'avi', '', ' MOV ']);
        $query = $this->task()->getSearchQuery();
        self::assertNotNull($query);
        $database = new \SQLite3(':memory:');
        $database->exec('CREATE TABLE media_files (file_path TEXT, file_extension TEXT, deleted_at TEXT)');
        $database->exec("INSERT INTO media_files VALUES ('avi', 'avi', NULL), ('mov', 'MOV', NULL), ('deleted', 'avi', '2026-01-01'), ('target', 'mkv', NULL), ('unknown', 'webm', NULL)");
        $statement = $database->prepare($query->sql);
        self::assertInstanceOf(\SQLite3Stmt::class, $statement);
        foreach ($query->bindings as $key => [$value, $type]) {
            $statement->bindValue($key, $value, $type);
        }
        $rows = $statement->execute();
        self::assertInstanceOf(\SQLite3Result::class, $rows);
        $paths = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[] = $row['file_path'];
        }
        self::assertSame(['avi', 'mov'], $paths);
        $database->close();
    }


    /** Every conversion path carries a cause or a report with its resolution and effects. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $mode, string $summary): void
    {
        $this->runOptions = self::createStub(RunOptions::class);
        $this->runOptions->method('isDryRun')->willReturn($mode === 'dry');
        $this->config = self::createStub(Config::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(
            $mode === 'source-probe' ? Result::commandFailure('/probe/source failure')
                : Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: $mode === 'source-duration' ? null : 3600))),
        );
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn(
            $mode === 'output-probe' ? Result::commandFailure('/probe/output failure')
                : Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: match ($mode) {
                    'output-duration' => null, 'mismatch' => 3000, default => 3600,
                }))),
        );
        $this->mkvMerge->method('remux')->willReturn($mode === 'remux' ? Result::commandFailure('/tool/remux failure') : Result::success());
        $this->mkvMerge->method('finalize')->willReturn($mode === 'install' ? Result::fileSystemFailure('/tool/install failure') : Result::success());
        $result = $this->task()->processItem(new TaskRunFile($mode === 'skip' ? '/library/Movie.mkv' : '/library/Movie.avi'));
        if (!in_array($mode, ['changed', 'dry', 'skip'], true)) {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/', $report->summary);
            if (in_array($mode, ['source-probe', 'output-probe', 'remux', 'install', 'mismatch'], true)) {
                self::assertNotEmpty($report->details);
            }
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(
            [$mode === 'skip', $mode !== 'skip', $mode === 'changed', $mode === 'dry', false],
            [$outcome->isSkipped(), $outcome->isEvaluated(), $outcome->changed, $outcome->wouldChange, $outcome->matched],
        );
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame([], $outcome->report->details);
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportCases(): iterable
    {
        foreach ([
            'changed' => 'Converted AVI to MKV', 'dry' => 'Would convert AVI to MKV',
            'skip' => NameMark::fromStars('Already an MKV, and *Required Extensions* does not list mkv'),
            'source-probe' => 'Could not read the original duration', 'source-duration' => 'Could not read the original duration',
            'output-probe' => 'Could not read the output duration', 'output-duration' => 'Could not read the output duration',
            'remux' => 'Could not remux the file', 'install' => 'Could not install the converted file',
            'mismatch' => "The converted file's duration differs from the original",
        ] as $mode => $summary) {
            yield $mode => [$mode, $summary];
        }
    }

}

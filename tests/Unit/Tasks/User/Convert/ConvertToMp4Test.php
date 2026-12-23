<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\DurationToleranceValidator;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Convert\ConvertToMp4;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\LiveFileQueryFactory;

/**
 * Direct unit tests for ConvertToMp4::processItem().
 *
 * The load-bearing case tests the WIRING to the live DurationToleranceValidator (a real
 * instance, not a mock): a remux whose output duration drifts past tolerance must be
 * surfaced as a failure AND must never reach finalize(). Every branch of the pipeline is
 * covered; nothing touches the filesystem.
 */
#[AllowMockObjectsWithoutExpectations]
final class ConvertToMp4Test extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;
    /** @var RunOptions&MockObject */
    private RunOptions $runOptions;

    private Config&Stub $config;
    private FfmpegProcessor&MockObject $ffmpeg;
    private MediaInfoService&MockObject $mediainfo;
    private TaskRunOptions $taskRunOptions;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->runOptions = $this->createMock(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->runOptions->method('isIgnoreErrors')->willReturn(false);
        $this->runOptions->method('getDelaySeconds')->willReturn(0);

        $this->ffmpeg = $this->createMock(FfmpegProcessor::class);
        $this->ffmpeg->method('getTempFile')->willReturn('/tmp/out.mp4');
        $this->mediainfo = $this->createMock(MediaInfoService::class);
        $this->taskRunOptions = new TaskRunOptions();
    }

    private function task(): ConvertToMp4
    {
        return new ConvertToMp4(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->ffmpeg,
            $this->mediainfo,
            LiveFileQueryFactory::create(),
            new DurationToleranceValidator(), // live, on purpose
            $this->taskRunOptions,
        );
    }

    /** Wire the library duration (original) and the temp-file duration (remux output). */
    private function primeDurations(?float $original, ?float $output): void
    {
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: $original)), 'orig'),
        );
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: $output)), 'out'),
        );
    }

    /**
 * A source that is ALREADY an MP4 is skipped without any conversion. The
 * `!= 'mp4'` guard only fires in QUERY search mode; the FileSearch/FileFilter
 * discovery path relies solely on include_extensions, and an empty include_extensions lets
 * MP4s through. processItem() is the choke point that must enforce it. So an
 * already-MP4 item never reaches remux/finalize and reports Skipped, not a change.
 */
    public function testAlreadyMp4IsSkippedWithoutConversion(): void
    {
        $this->mediainfo->expects($this->never())->method('getMediaInfoWithInMemoryFallback');
        $this->ffmpeg->expects($this->never())->method('remux');
        $this->ffmpeg->expects($this->never())->method('finalize');

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertFalse($outcome->changed);
    }

    public function testAlreadyMp4IsSkippedCaseInsensitively(): void
    {
        $this->ffmpeg->expects($this->never())->method('remux');

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.MP4'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
    }

    /**
 * The skip is not unconditional. Include_exts is the escape hatch. When the
 * user explicitly lists 'mp4', remuxing an existing MP4 is a deliberate request
 * (rebuild container), so it runs through to a real conversion.
 */
    public function testExplicitMp4InIncludeExtensionsConvertsExistingMp4(): void
    {
        $this->runOptions->method('getIncludeExtensions')->willReturn(['mp4']);
        $this->primeDurations(3600.0, 3600.2);
        $this->ffmpeg->method('remux')->willReturn(Result::success());
        $this->ffmpeg->method('finalize')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mp4'));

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
 * setPreserveContainer(true) + setForcedOutputContainer(mp4) are what make the
 * output an MP4 rather than the processor's Matroska fallback; setFinalize(false) is the task's own decision rather than a run option: the
 * rebuilt file is staged and only installed once the duration check has passed.
 */
    public function testTheRunFlagsAndTheContainerDecisionsReachTheProcessor(): void
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(false);
        $masterOptions->method('isIgnoreErrors')->willReturn(true);
        $masterOptions->method('getDelaySeconds')->willReturn(7);

        $this->primeDurations(3600.0, 3600.2);
        $this->ffmpeg->method('remux')->willReturn(Result::success());
        $this->ffmpeg->method('finalize')->willReturn(Result::success());

        $this->ffmpeg->expects($this->once())->method('setIsDryRun')->with(false);
        $this->ffmpeg->expects($this->once())->method('setIsIgnoreErrors')->with(true);
        $this->ffmpeg->expects($this->once())->method('setPreserveContainer')->with(true);
        $this->ffmpeg->expects($this->once())->method('setForcedOutputContainer')->with('mp4');
        $this->ffmpeg->expects($this->once())->method('setDropIncompatibleSubtitles')->with(false);
        $this->ffmpeg->expects($this->once())->method('setFinalize')->with(false);

        $task = new ConvertToMp4(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->ffmpeg,
            $this->mediainfo,
            LiveFileQueryFactory::create(),
            new DurationToleranceValidator(),
            $this->taskRunOptions,
        );

        self::assertTrue($task->processItem(new TaskRunFile('/library/Movie.avi'))->isSuccess());
    }

    /**
 * And the per-item cleanup hands the shared processor back the way it found it.
 * The forced container cleared, `preserveContainer` back at FfmpegProcessor's own
 * default. Whatever is left here is what the next task on this worker inherits.
 */
    public function testCleanupRestoresTheProcessorsContainerDefaultsForTheNextTask(): void
    {
        $this->ffmpeg->expects($this->once())->method('setForcedOutputContainer')->with(null);
        $this->ffmpeg->expects($this->once())->method('setPreserveContainer')->with(true);
        $this->ffmpeg->expects($this->once())->method('setDropIncompatibleSubtitles')->with(false);
        $this->ffmpeg->expects($this->once())->method('cleanup');

        $this->task()->processItemCleanup(new TaskRunFile('/library/Movie.avi'));
    }

    public function testGetSearchQueryExcludesMp4WhenNotExplicitlyIncluded(): void
    {
        $query = $this->task()->getSearchQuery();

        self::assertNotNull($query);
        // The exclusion rides as a bound placeholder; assert both the operator and the value.
        self::assertStringContainsString('LOWER(mf.file_extension) != ', $query->sql);
        self::assertContains(['mp4', SQLITE3_TEXT], array_values($query->bindings));
    }

    public function testGetSearchQueryKeepsMp4WhenExplicitlyIncluded(): void
    {
        $this->runOptions->method('getIncludeExtensions')->willReturn(['mp4', 'avi']);

        $query = $this->task()->getSearchQuery();

        self::assertNotNull($query);
        // No target-extension exclusion, so the user's opt-in survives into discovery.
        self::assertStringNotContainsString('LOWER(mf.file_extension) != ', $query->sql);
    }

    public function testPrepareDiscoveryStripsTargetUnlessListedAsALiteral(): void
    {
        $this->runOptions->method('getIncludeExtensions')->willReturn(['mkv', 'mp4', 'avi']);
        $this->runOptions->expects($this->once())->method('replaceIncludeExtensions')->with(['mkv', 'avi']);
        $this->taskRunOptions->initialize(['include_extensions' => ['@video']]);

        $result = $this->task()->prepareDiscovery();

        self::assertTrue($result->isSuccess());
    }

    public function testPrepareDiscoveryKeepsTargetWhenTheRawListNamesIt(): void
    {
        $this->runOptions->method('getIncludeExtensions')->willReturn(['mkv', 'mp4', 'avi']);
        $this->runOptions->expects($this->never())->method('replaceIncludeExtensions');
        $this->taskRunOptions->initialize(['include_extensions' => ['@video', 'mp4']]);

        $result = $this->task()->prepareDiscovery();

        self::assertTrue($result->isSuccess());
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
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: null)), 'orig'),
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
        // A dry run must not remux.
        $this->ffmpeg->expects($this->never())->method('remux');

        $task = new ConvertToMp4(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->ffmpeg,
            $this->mediainfo,
            LiveFileQueryFactory::create(),
            new DurationToleranceValidator(),
            $this->taskRunOptions,
        );

        $result = $task->processItem(new TaskRunFile('/library/Movie.avi'));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
    }

    public function testRemuxFailureIsForwarded(): void
    {
        $this->primeDurations(3600.0, 3600.0);
        $this->ffmpeg->method('remux')->willReturn(Result::commandFailure('ffmpeg exited 1'));
        $this->ffmpeg->expects($this->never())->method('finalize');

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not remux the file', $result->getMessage());
        self::assertSame('ffmpeg exited 1', $result->getCause()?->getMessage());
    }

    /**
 * THE WIRING TEST. A 3600s original that comes back 3000s is 600s of drift, far past
 * the default allowance of max(1, 3600*0.01)=36s. The live validator rejects it, the
 * task surfaces that failure, and finalize() is never reached.
 */
    public function testDurationMismatchAfterRemuxIsSurfacedAsFailure(): void
    {
        $this->primeDurations(3600.0, 3000.0);
        $this->ffmpeg->method('remux')->willReturn(Result::success());
        $this->ffmpeg->expects($this->never())->method('finalize');

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString("The converted file's duration differs from the original", $result->getMessage());
    }

    /** A raised tolerance ratio (a run option) lets the same drift through the validator. */
    public function testRaisedToleranceRatioLetsTheDriftThrough(): void
    {
        $this->taskRunOptions->initialize(['duration_tolerance_ratio' => 0.5]);
        $this->primeDurations(3600.0, 3000.0); // 600s drift, now within 50%
        $this->ffmpeg->method('remux')->willReturn(Result::success());
        $this->ffmpeg->method('finalize')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isSuccess());
    }

    public function testTempOutputDurationMissingIsInvalidMetadata(): void
    {
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3600.0)), 'orig'),
        );
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: null)), 'out'),
        );
        $this->ffmpeg->method('remux')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Could not read the output duration', $result->getMessage());
    }

    public function testFinalizeFailureIsForwarded(): void
    {
        $this->primeDurations(3600.0, 3600.2);
        $this->ffmpeg->method('remux')->willReturn(Result::success());
        $this->ffmpeg->method('finalize')->willReturn(Result::commandFailure('install failed'));

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not install the converted file', $result->getMessage());
        self::assertSame('install failed', $result->getCause()?->getMessage());
    }

    /** Happy path: within tolerance, finalized, changed + needs-update outcome. */
    public function testSuccessfulConversionMarksChangedAndNeedsUpdate(): void
    {
        $this->primeDurations(3600.0, 3600.2); // 0.2s drift, within 36s
        $this->ffmpeg->method('remux')->willReturn(Result::success());
        $this->ffmpeg->method('finalize')->willReturn(Result::success());

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
    }

    /**
     * What the MP4 loses of the file's subtitles decides whether the new file waits for a look. A time
     * limit that ended that read leaves nobody knowing, so the file is not installed as one that lost nothing.
     */
    public function testATimeLimitThatEndedTheReadOfTheSubtitlesInstallsNothing(): void
    {
        $read = Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3600.0)));
        $reads = 0;
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(static function () use ($read, &$reads): Result {
            return ++$reads === 1 ? $read : Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit);
        });
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn($read);
        $this->ffmpeg->method('remux')->willReturn(Result::success());
        $this->ffmpeg->expects($this->never())->method('finalize');

        self::assertSame(RunStop::TimeLimit, WorkStops::in($this->task()->processItem(new TaskRunFile('/library/Movie.avi'))));
    }

    public function testDroppingIncompatibleSubtitlesReachesTheProcessor(): void
    {
        $this->taskRunOptions->initialize(['incompatible_subtitles' => ConvertToMp4::SUBTITLES_DROP]);
        $this->primeDurations(3600.0, 3600.2);
        $this->ffmpeg->method('remux')->willReturn(Result::success());
        $this->ffmpeg->method('finalize')->willReturn(Result::success());
        $this->ffmpeg->expects($this->once())->method('setDropIncompatibleSubtitles')->with(true);

        self::assertTrue($this->task()->processItem(new TaskRunFile('/library/Movie.avi'))->isSuccess());
    }

    /**
     * Skip File skips a file with a subtitle MP4 cannot hold before the remux runs. The
     * remux plan used to refuse such a file, so it failed with "Could not remux the file".
     */
    public function testSkipFileSkipsAFileWithAnImageSubtitleBeforeTheRemux(): void
    {
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3600.0),
            textTracks: [new MediaInfoText(format: 'UTF-8', codecId: 'S_TEXT/UTF8'), new MediaInfoText(format: 'PGS', codecId: 'S_HDMV/PGS')],
        )));
        $this->ffmpeg->expects($this->never())->method('remux');

        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame(NameMark::fromStars('MP4 cannot hold subtitle 2 (PGS). Set *Incompatible Subtitle Handling* to *Drop Tracks* to convert it without them'), $outcome->report?->summary);
    }

    /** Drop Tracks converts the same file without the image subtitle. */
    public function testDropTracksConvertsAFileWithAnImageSubtitle(): void
    {
        $this->taskRunOptions->initialize(['incompatible_subtitles' => ConvertToMp4::SUBTITLES_DROP]);
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(new MediaInfoRecord(
            general: new MediaInfoGeneral(duration: 3600.0),
            textTracks: [new MediaInfoText(format: 'PGS', codecId: 'S_HDMV/PGS')],
        )));
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3600.0))),
        );
        $this->ffmpeg->expects($this->once())->method('remux')->willReturn(Result::success());
        $this->ffmpeg->method('finalize')->willReturn(Result::success());

        self::assertTrue($this->task()->processItem(new TaskRunFile('/library/Movie.mkv'))->isSuccess());
    }

    /** A stopped encoder cannot install its partial output even when ordinary errors are ignored. */
    #[\PHPUnit\Framework\Attributes\DataProvider('interruptedConversions')]
    public function testInterruptedCommandsAndDryRunsLeaveTheSourceUntouched(string $mode): void
    {
        $source = $this->createTemporaryFile('mp4-interrupted', 'Movie.mkv');
        file_put_contents($source, 'original');
        $output = dirname($source) . '/output.mp4';
        $options = \Tests\Support\RunOptionsFactory::with(['dry_run' => $mode === 'dry', 'ignore_errors' => true]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($options);
        $runner = $this->createMock(\App\Core\Process\CommandRunner::class);
        $runner->method('output')->willReturn('{"media":{"track":[]}}');
        $runner->method('timedOut')->willReturn($mode === 'timeout');
        $runner->expects($mode === 'dry' ? self::never() : self::exactly(2))->method('run')
            ->willReturnCallback(static function (\App\Core\Process\CommandLine $command) use ($output, $mode): Result {
                if ($command->argv()[0] === 'mediainfo') {
                    return Result::successWithInt(0);
                }
                self::assertSame('ffmpeg', $command->argv()[0]);
                file_put_contents($output, 'partial');
                return $mode === 'stopped' ? Result::noOp('command stopped') : Result::commandFailure('command timed out');
            });
        $installer = $this->createMock(\App\MediaProcessing\Pipeline\Services\FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        $installer->expects(self::never())->method('installNewVersion');
        $logger = self::createStub(LoggerInterface::class);
        $processor = new FfmpegProcessor(
            $logger,
            new ResultHandler($logger),
            $installer,
            new \Tests\Support\LedgeredOutputTempPaths($output),
            self::createStub(\App\Core\Utils\TempPathProvider::class),
            $runner,
            new \App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer(),
            \Tests\Support\ToolPaths::offPath(),
            self::createStub(\App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier::class),
            streamCopy: \Tests\Support\Mp4StreamCopyFactory::unchanged(),
        );
        $this->primeDurations(3600.0, 3600.0);
        $task = new ConvertToMp4($config, $logger, new ResultHandler($logger), $processor, $this->mediainfo, LiveFileQueryFactory::create(), new DurationToleranceValidator(), $this->taskRunOptions);
        $file = new TaskRunFile($source);
        $result = $task->processItem($file);
        self::assertSame($mode === 'dry', ($result->isSuccess() && $result->getValue() instanceof ProcessOutcome && $result->getValue()->wouldChange));
        self::assertSame($mode !== 'dry', $result->isCommandFailure());
        self::assertSame('original', file_get_contents($source));
        self::assertNull($file->getReplacement());
        self::assertFileDoesNotExist($output);
    }

    /** @return iterable<string, array{string}> */
    public static function interruptedConversions(): iterable
    {
        foreach (['stopped', 'timeout', 'dry'] as $mode) {
            yield $mode => [$mode];
        }
    }


    /** Invalid durations from either probe stop before installation. */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidDurations')]
    public function testInvalidDurationNeverInstallsOutput(bool $original, MediaInfoRecord $invalid): void
    {
        $valid = new MediaInfoRecord(general: new MediaInfoGeneral(duration: 3600.0));
        $this->mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($original ? $invalid : $valid));
        $this->mediainfo->method('getMediaInfoForPathInMemory')->willReturn(Result::successWithObject($original ? $valid : $invalid));
        $this->ffmpeg->expects($original ? self::never() : self::once())->method('remux')->willReturn(Result::success());
        $this->ffmpeg->expects(self::never())->method('finalize');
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
        $this->runOptions->method('getIncludeExtensions')->willReturn([' MP4 ']);
        $this->primeDurations(3600.0, 3600.0);
        $this->ffmpeg->expects(self::once())->method('remux')->willReturn(Result::success());
        $this->ffmpeg->expects(self::once())->method('finalize')->willReturn(Result::success());
        $result = $this->task()->processItem(new TaskRunFile('/library/Movie.mp4'));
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
        $database->exec("INSERT INTO media_files VALUES ('avi', 'avi', NULL), ('mov', 'MOV', NULL), ('deleted', 'avi', '2026-01-01'), ('target', 'mp4', NULL), ('unknown', 'webm', NULL)");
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
        $this->runOptions = $this->createMock(RunOptions::class);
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
        $this->ffmpeg->method('remux')->willReturn($mode === 'remux' ? Result::commandFailure('/tool/remux failure') : Result::success());
        $this->ffmpeg->method('finalize')->willReturn($mode === 'install' ? Result::fileSystemFailure('/tool/install failure') : Result::success());
        $result = $this->task()->processItem(new TaskRunFile($mode === 'skip' ? '/library/Movie.mp4' : '/library/Movie.avi'));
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
            'changed' => 'Converted AVI to MP4', 'dry' => 'Would convert AVI to MP4',
            'skip' => NameMark::fromStars('Already an MP4, and *Required Extensions* does not list mp4'),
            'source-probe' => 'Could not read the original duration', 'source-duration' => 'Could not read the original duration',
            'output-probe' => 'Could not read the output duration', 'output-duration' => 'Could not read the output duration',
            'remux' => 'Could not remux the file', 'install' => 'Could not install the converted file',
            'mismatch' => "The converted file's duration differs from the original",
        ] as $mode => $summary) {
            yield $mode => [$mode, $summary];
        }
    }

}

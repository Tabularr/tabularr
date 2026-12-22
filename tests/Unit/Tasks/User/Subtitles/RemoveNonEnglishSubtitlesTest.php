<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/**
 * Direct unit tests for RemoveNonEnglishSubtitles::processItem() on the REAL-run path.
 *
 * The sibling RemoveNonEnglishSubtitlesOptionsTest pins the dry-run decision logic
 * (which files get remuxed). This file exercises what a real run actually does: the
 * exact mkvmerge command produced, the failure branches around a missing/empty temp
 * file, and the changed + needsUpdate outcome once the remux is installed.
 */
final class RemoveNonEnglishSubtitlesTest extends TestCase
{
    use CreatesTemporaryDirectories;
    /** @var Result<never>|null */
    private ?Result $namePlanRefusal = null;

    /** @var RunOptions&Stub */
    private RunOptions $runOptions;

    private string $tmp;
    private Config&Stub $config;
    private CommandRunner&Stub $execCommand;
    private OutputTempPathProvider&Stub $tempPathProvider;
    private FileInstaller&Stub $fileInstaller;
    private FfmpegProcessor&Stub $ffmpegProcessor;
    private TaskRunOptions $taskRunOptions;

    protected function setUp(): void
    {
        $this->tmp = $this->createTemporaryDirectory('rmnoneng');

        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->runOptions->method('isIgnoreErrors')->willReturn(false);
        $this->runOptions->method('getDelaySeconds')->willReturn(0);

        $this->execCommand = self::createStub(CommandRunner::class);
        $this->tempPathProvider = self::createStub(OutputTempPathProvider::class);
        $this->fileInstaller = self::createStub(FileInstaller::class);
        $this->fileInstaller->method('planNewVersionPath')->willReturnCallback(fn(): Result => $this->namePlanRefusal ?? Result::success());
        $this->ffmpegProcessor = self::createStub(FfmpegProcessor::class);
        $this->taskRunOptions = new TaskRunOptions();
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->tmp) ?: [] as $e) {
            if ($e !== '.' && $e !== '..') {
                @unlink($this->tmp . DIRECTORY_SEPARATOR . $e);
            }
        }
    }

    /** @param Result<MediaInfoRecord>|null $mediaResult */
    private function task(MediaInfoRecord $record, ?Result $mediaResult = null): RemoveNonEnglishSubtitles
    {
        $mediainfo = self::createStub(\App\MediaInfo\Services\MediaInfoService::class);
        $mediainfo->method('getMediaInfoWithInMemoryFallback')
            ->willReturn($mediaResult ?? Result::successWithObject($record, 'ok'));

        return new RemoveNonEnglishSubtitles(
            $this->config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediainfo,
            $this->fileInstaller,
            $this->taskRunOptions,
            new LanguageUtils(),
            new TrackRemovalWriter(self::createStub(ResultHandler::class), $this->fileInstaller, $this->tempPathProvider, $this->execCommand, ToolPaths::offPath(), $this->ffmpegProcessor, $this->runOptions, UnreadSourceFactory::reading()),
            new LanguageMatcher(new LanguageUtils()),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
            new \App\Tasks\Plans\TaskPlanRegistry(),
        );
    }

    public function testNameRefusalSkipsBeforeRunningEitherRemuxer(): void
    {
        $message = 'The new version cannot be installed';
        $this->namePlanRefusal = Result::fileSystemFailure($message);
        $this->execCommand->method('run')->willReturnCallback(static function (): never {
            self::fail('A refused name must stop before mkvmerge');
        });
        $this->ffmpegProcessor->method('applyTrackEdits')->willReturnCallback(static function (): never {
            self::fail('A refused name must stop before ffmpeg');
        });
        $result = $this->task($this->record(['fra']))->processItem(new TaskRunFile('/media/episode.mkv'));

        // The batch processor skips a file whose failure holds a refused name in its cause.
        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getCause()?->getMessage());
    }

    public function testAFileWithNothingToRemoveIsUnchangedEvenWhenItsNameWouldBeRefused(): void
    {
        $this->namePlanRefusal = Result::fileSystemFailure('The new version cannot be installed');
        $result = $this->task($this->record(['eng']))->processItem(new TaskRunFile('/media/episode.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()->isSkipped());
        self::assertFalse($result->getValue()->changed);
    }

    /**
     * Subtitle tracks after a video and an audio track, so the first sits at stream order 2,
     * which is also its mkvmerge track ID.
     *
     * @param list<string> $languages
     */
    private function record(array $languages): MediaInfoRecord
    {
        $tracks = [];
        foreach ($languages as $index => $language) {
            $tracks[] = new MediaInfoText(streamOrder: 2 + $index, language: $language);
        }
        return new MediaInfoRecord(textTracks: $tracks);
    }

    /** Run a real MKV removal and return the mkvmerge command it built. */
    private function capturedMkvMergeCommand(MediaInfoRecord $record): ?string
    {
        $this->seedTempFile();
        $captured = null;
        $this->execCommand->method('run')->willReturnCallback(function (CommandLine $cmd) use (&$captured): Result {
            $captured = $cmd->render();
            return Result::success();
        });
        $this->fileInstaller->method('installNewVersion')->willReturn(Result::success());
        $result = $this->task($record)->processItem(new TaskRunFile('/library/Movie.mkv'));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        return $captured;
    }

    /** Seed a real, non-empty temp file that the task will treat as the remux output. */
    private function seedTempFile(): string
    {
        $tempFile = $this->tmp . DIRECTORY_SEPARATOR . 'remuxed.mkv';
        file_put_contents($tempFile, 'muxed-bytes');
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($tempFile));
        return $tempFile;
    }

    /** A file with only English/kept tracks is a real no-op. Nothing is remuxed. */
    /** A file with no subtitles says so, rather than that every track of it is in a kept language. */
    public function testAFileWithNoSubtitlesSaysItHasNone(): void
    {
        $result = $this->task(new MediaInfoRecord())->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertSame('The file has no subtitle tracks', $result->getValue()->report?->summary);
    }

    public function testAllKeptTracksIsARealNoOp(): void
    {
        $result = $this->task($this->record(['eng', 'und', 'mul']))
            ->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertFalse($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertFalse($result->isDryRunNoOp());
    }

    /**
     * A real run reports what it removed: one tag per removed track, named by its language
     * with the track, format and title on hover. The tracks it kept are not listed.
     */
    public function testARealRunReportsTheTracksItRemoved(): void
    {
        $this->seedTempFile();
        $this->execCommand->method('run')->willReturn(Result::success());
        $this->fileInstaller->method('installNewVersion')->willReturn(Result::success());
        $record = new MediaInfoRecord(textTracks: [
            new MediaInfoText(streamOrder: 1, trackId: 2, format: 'ASS', title: 'Full Subtitles', language: 'en'),
            new MediaInfoText(streamOrder: 3, trackId: 4, format: 'ASS', title: 'Português (Brasil)', language: 'pt-BR'),
            new MediaInfoText(streamOrder: 5, trackId: 6, format: 'ASS', language: 'ar'),
        ]);

        $result = $this->task($record)->processItem(new TaskRunFile('/library/Show.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNotNull($outcome->report);
        self::assertSame('Removed 2 subtitle tracks', $outcome->report->summary);
        self::assertCount(1, $outcome->report->details);
        self::assertSame('Removed', $outcome->report->details[0]->label);
        self::assertSame([
            ['text' => 'Portuguese (Brazil)', 'title' => 'Track 4, ASS, Português (Brasil)'],
            ['text' => 'Arabic', 'title' => 'Track 6, ASS'],
        ], $outcome->report->details[0]->items);
    }

    /** The exact mkvmerge command: -o <temp> --subtitle-tracks !<removed IDs> <source>. */
    public function testBuildsTheExpectedMkvMergeCommand(): void
    {
        $tempFile = $this->seedTempFile();
        $source = '/library/Movie.mkv';

        $captured = null;
        $this->execCommand->method('run')->willReturnCallback(function (CommandLine $cmd) use (&$captured): Result {
            $captured = $cmd->render();
            return Result::success();
        });
        $this->fileInstaller->method('installNewVersion')->willReturn(Result::success());

        $result = $this->task($this->record(['eng', 'fre']))->processItem(new TaskRunFile($source));
        self::assertTrue($result->isSuccess());

        $expected = 'mkvmerge -o ' . CommandLine::quote($tempFile)
            . ' --subtitle-tracks ' . CommandLine::quote('!3')
            . ' ' . CommandLine::quote($source);
        self::assertSame($expected, $captured);
    }

    /** The keep-list option decides which track IDs the command removes. */
    public function testKeepListOptionDrivesTheSubtitleTracksArgument(): void
    {
        $this->taskRunOptions->initialize(['languages_to_keep' => ['en', 'fre']]);

        $captured = $this->capturedMkvMergeCommand($this->record(['eng', 'fre', 'jpn']));

        self::assertStringContainsString('--subtitle-tracks ' . CommandLine::quote('!4'), (string) $captured);
    }

    /**
     * The keep list matches by language rather than by prefix. `de` keeps `ger`, which no
     * prefix of it reaches, and `en-US` keeps neither `en-GB` nor Middle English `enm`.
     */
    public function testTheKeepListMatchesByLanguageRatherThanByPrefix(): void
    {
        $this->taskRunOptions->initialize(['languages_to_keep' => ['en-US', 'de']]);

        $captured = $this->capturedMkvMergeCommand($this->record(['en-US', 'en-GB', 'ger', 'de-AT', 'enm']));

        self::assertStringContainsString('--subtitle-tracks ' . CommandLine::quote('!3,6'), (string) $captured);
    }

    /**
     * The default keeps every English tag, and Middle English `enm`, which `en` does not cover but
     * the default lists on its own, and removes French.
     */
    public function testTheDefaultKeepsEveryEnglishTag(): void
    {
        $captured = $this->capturedMkvMergeCommand($this->record(['en-GB', 'enm', 'eng', 'en-US', 'fre']));

        self::assertStringContainsString('--subtitle-tracks ' . CommandLine::quote('!6'), (string) $captured);
    }

    public function testAnUntaggedTrackIsKeptByDefaultAndRemovedWhenAsked(): void
    {
        $record = new MediaInfoRecord(textTracks: [
            new MediaInfoText(streamOrder: 2, language: 'eng'),
            new MediaInfoText(streamOrder: 3, language: null),
            new MediaInfoText(streamOrder: 4, language: 'fre'),
        ]);
        self::assertStringContainsString(CommandLine::quote('!4'), (string) $this->capturedMkvMergeCommand($record));

        $this->setUp();
        $this->taskRunOptions->initialize(['remove_untagged' => true]);
        self::assertStringContainsString(CommandLine::quote('!3,4'), (string) $this->capturedMkvMergeCommand($record));
    }

    public function testAForcedForeignTrackIsRemovedByDefaultAndKeptWhenAsked(): void
    {
        $record = new MediaInfoRecord(textTracks: [
            new MediaInfoText(streamOrder: 2, language: 'eng'),
            new MediaInfoText(streamOrder: 3, language: 'fre', forced: true),
            new MediaInfoText(streamOrder: 4, language: 'jpn'),
        ]);
        self::assertStringContainsString(CommandLine::quote('!3,4'), (string) $this->capturedMkvMergeCommand($record));

        $this->setUp();
        $this->taskRunOptions->initialize(['keep_forced' => true]);
        self::assertStringContainsString(CommandLine::quote('!4'), (string) $this->capturedMkvMergeCommand($record));
    }

    /** A removed track with no stream order cannot be named to mkvmerge, so nothing runs. */
    public function testAMissingStreamOrderLeavesTheFileUnchanged(): void
    {
        $this->seedTempFile();
        $record = new MediaInfoRecord(textTracks: [new MediaInfoText(language: 'fre')]);

        $result = $this->task($record)->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no stream order', \App\Tasks\Batch\Results\FileReport::failure($result)->details[0]->text);
    }

    /** A non-zero mkvmerge exit becomes a commandFailure (errors not ignored). */
    public function testRemuxFailureIsACommandFailure(): void
    {
        $this->seedTempFile();
        $this->execCommand->method('run')->willReturn(Result::commandFailure('mkvmerge exited 2'));
        $this->execCommand->method('returnCode')->willReturn(2);

        $result = $this->task($this->record(['eng', 'fre']))->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('mkvmerge exited 2', \App\Tasks\Batch\Results\FileReport::failure($result)->details[0]->text);
    }

    /** If the remux produced no temp file, the task reports a filesystem failure. */
    public function testMissingTempFileIsAFileSystemFailure(): void
    {
        // getTempFile points at a path that is never created.
        $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($this->tmp . DIRECTORY_SEPARATOR . 'never-written.mkv'));
        $this->execCommand->method('run')->willReturn(Result::success());

        $result = $this->task($this->record(['eng', 'fre']))->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Temporary file was not created or is empty.', \App\Tasks\Batch\Results\FileReport::failure($result)->details[0]->text);
    }

    /** A successful install yields a changed + needs-update outcome. */
    public function testSuccessfulRemuxMarksChangedAndNeedsUpdate(): void
    {
        $this->seedTempFile();
        $this->execCommand->method('run')->willReturn(Result::success());
        $this->fileInstaller->method('installNewVersion')->willReturn(Result::success());

        $result = $this->task($this->record(['eng', 'fre']))->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
    }

    /** An install failure is forwarded, not swallowed. */
    public function testInstallFailureIsForwarded(): void
    {
        $this->seedTempFile();
        $this->execCommand->method('run')->willReturn(Result::success());
        $this->fileInstaller->method('installNewVersion')->willReturn(Result::fileSystemFailure('install blew up'));

        $result = $this->task($this->record(['eng', 'fre']))->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not remove the subtitle tracks', $result->getMessage());
        self::assertSame('Could not install the edited file', $result->getCause()?->getMessage());
    }

    // the container: an MP4 stays an MP4

    /**
     * An MP4 is rewritten by FFmpeg in its own container. Every stream is kept except the
     * removed subtitle tracks, which are unmapped by their stream order. mkvmerge never
     * runs, because it would turn the MP4 into an MKV.
     */
    public function testAnMp4IsRewrittenByFfmpegWithoutTheRemovedTracks(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects($this->once())->method('setPreserveContainer')->with(true);
        $ffmpeg->expects($this->once())->method('setForcedOutputContainer')->with(null);
        $ffmpeg->expects($this->once())->method('setFinalize')->with(true);
        $ffmpeg->expects($this->once())->method('applyTrackEdits')
            ->with(self::isInstanceOf(TaskRunFile::class), ['-map', '0', '-map', '-0:3', '-map', '-0:4'])
            ->willReturn(Result::success());
        $this->ffmpegProcessor = $ffmpeg;
        $this->execCommand->method('run')->willThrowException(new \LogicException('mkvmerge must not run for an MP4'));
        $record = new MediaInfoRecord(textTracks: [
            new MediaInfoText(streamOrder: 2, language: 'en'),
            new MediaInfoText(streamOrder: 3, language: 'fr'),
            new MediaInfoText(streamOrder: 4, language: 'de'),
        ]);

        $result = $this->task($record)->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
    }

    /** A track with no stream order cannot be unmapped, so the file is left alone. */
    public function testAnMp4TrackWithoutAStreamOrderFailsBeforeFfmpegRuns(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects($this->never())->method('applyTrackEdits');
        $this->ffmpegProcessor = $ffmpeg;

        $record = new MediaInfoRecord(textTracks: [new MediaInfoText(language: 'eng'), new MediaInfoText(language: 'fre')]);
        $result = $this->task($record)->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no stream order', \App\Tasks\Batch\Results\FileReport::failure($result)->details[0]->text);
    }

    public function testAnFfmpegFailureOnAnMp4IsACommandFailure(): void
    {
        $this->ffmpegProcessor->method('applyTrackEdits')->willReturn(Result::commandFailure('muxer refused'));
        $record = new MediaInfoRecord(textTracks: [new MediaInfoText(streamOrder: 2, language: 'fr')]);

        $result = $this->task($record)->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('muxer refused', \App\Tasks\Batch\Results\FileReport::failure($result)->details[0]->text);
    }

    /** Only mkvmerge can rewrite an AVI here, and it would convert it, so the file is skipped. */
    public function testAnAviIsSkippedAndNeverRemuxed(): void
    {
        $this->execCommand->method('run')->willThrowException(new \LogicException('mkvmerge must not run for an AVI'));
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects($this->never())->method('applyTrackEdits');
        $this->ffmpegProcessor = $ffmpeg;

        $result = $this->task($this->record(['eng', 'fre']))->processItem(new TaskRunFile('/library/Movie.avi'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertStringContainsString('Convert this video to MKV first', $result->getMessage());
    }
    /** A failed remux removes its scratch output without installing it. */
    public function testRemuxFailureDeletesTheUninstalledScratchOutput(): void
    {
        $temp = $this->seedTempFile();
        $this->execCommand->method('run')->willReturn(Result::commandFailure('Remux refused.'));
        $this->execCommand->method('returnCode')->willReturn(2);
        $result = $this->task($this->record(['eng', 'fre']))->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isCommandFailure());
        self::assertFileDoesNotExist($temp);
    }

    /** FFmpeg receives a live-run flag and the run's error policy when removing tracks. */
    public function testMp4RemovalSetsTheRunFlagsBeforeEditing(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::once())->method('setIsDryRun')->with(false);
        $ffmpeg->expects(self::once())->method('setIsIgnoreErrors')->with(false);
        $ffmpeg->expects(self::once())->method('applyTrackEdits')->willReturn(Result::success());
        $this->ffmpegProcessor = $ffmpeg;
        $result = $this->task(new MediaInfoRecord(textTracks: [new MediaInfoText(streamOrder: 4, language: 'fr')]))->processItem(new TaskRunFile('/library/Movie.mp4'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
        self::assertTrue($result->getValue()->needsUpdate);
        self::assertSame([], $result->getValue()->outputs);
    }


    /** @return iterable<string, array{string, string, bool, bool, bool, bool, list<array{string, FileReportTagTone}>}> */
    public static function reportPaths(): iterable
    {
        yield 'kept' => ['kept', 'Every subtitle track is in English', false, false, false, false, []];
        yield 'forced kept' => ['forced', 'Every subtitle track is in English or is kept for the reason listed below', false, false, false, false, [['Forced; Keep Forced Subtitles is on', FileReportTagTone::Kept]]];
        yield 'untagged kept' => ['untagged', 'Every subtitle track is in English or is kept for the reason listed below', false, false, false, false, [['Untagged; Remove Undetermined Subtitles is off', FileReportTagTone::Kept]]];
        yield 'mkv' => ['mkv', 'Removed 1 subtitle track', true, false, false, false, [['Removed', FileReportTagTone::Removed]]];
        yield 'mp4' => ['mp4', 'Removed 1 subtitle track', true, false, false, false, [['Removed', FileReportTagTone::Removed]]];
        yield 'dry' => ['dry', 'Would remove 1 subtitle track', false, true, false, false, [['Would remove', FileReportTagTone::Removed]]];
        yield 'skip' => ['skip', 'Subtitle tracks are removed from MKV, MP4, M4V, and MOV files only. Convert this video to MKV first', false, false, false, true, []];
        yield 'media failure' => ['media-fail', 'Could not read the MediaInfo', false, false, true, false, []];
        yield 'no output' => ['no-output', 'Could not remove the subtitle tracks', false, false, true, false, []];
        yield 'temp' => ['temp', 'Could not remove the subtitle tracks', false, false, true, false, []];
        yield 'mkv failure' => ['mkv-fail', 'Could not remove the subtitle tracks', false, false, true, false, []];
        yield 'mp4 failure' => ['mp4-fail', 'Could not remove the subtitle tracks', false, false, true, false, []];
        yield 'install' => ['install', 'Could not remove the subtitle tracks', false, false, true, false, []];
    }

    /** @param list<array{string, FileReportTagTone}> $tags */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure, bool $skipped, array $tags): void
    {
        $this->taskRunOptions->initialize(['languages_to_keep' => ['en'], 'keep_forced' => $path === 'forced']);
        if ($dry) {
            $this->runOptions = self::createStub(RunOptions::class);
            $this->runOptions->method('isDryRun')->willReturn(true);
            $this->config = self::createStub(Config::class);
            $this->config->method('runOptions')->willReturn($this->runOptions);
        }
        $record = new MediaInfoRecord(textTracks: [new MediaInfoText(streamOrder: 2, language: match ($path) {
            'kept' => 'eng', 'untagged' => 'und', default => 'fra',
        }, forced: $path === 'forced')]);
        if ($path === 'temp') {
            $this->tempPathProvider->method('forSource')->willReturn(Result::fileSystemFailure('/private/input tool detail'));
        } elseif ($path === 'no-output') {
            $this->tempPathProvider->method('forSource')->willReturn(Result::successWithString($this->tmp . '/missing.mkv'));
        } else {
            $this->seedTempFile();
        }
        $this->execCommand->method('run')->willReturn($path === 'mkv-fail' ? Result::commandFailure('/private/input tool detail') : Result::success());
        $this->ffmpegProcessor->method('applyTrackEdits')->willReturn($path === 'mp4-fail' ? Result::commandFailure('/private/input tool detail') : Result::success());
        $this->fileInstaller->method('installNewVersion')->willReturn($path === 'install' ? Result::fileSystemFailure('/private/input tool detail') : Result::success());
        $extension = $skipped ? 'avi' : (in_array($path, ['mp4', 'mp4-fail'], true) ? 'mp4' : 'mkv');
        $result = $this->task($record, $path === 'media-fail' ? Result::commandFailure('/private/input tool detail') : null)->processItem(new TaskRunFile('/private/input.' . $extension));

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/private/', $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            self::assertStringNotContainsString($summary, $report->details[0]->text, 'The cause appears once.');
            self::assertStringContainsString($path === 'no-output' ? 'Temporary file was not created' : 'tool detail', $report->details[0]->text);
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame($skipped ? ItemResolution::Skipped : ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($changed, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        $actual = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === 'tags') {
                $actual[] = [$detail->label, $detail->tone];
                self::assertNotEmpty($detail->items);
            }
        }
        self::assertSame($tags, $actual);
    }


    /** A dry run over a MOV asks the copy whether it would lose a language and gives the reason the real run skips it with. */
    public function testADryRunOverAMovWhoseCopyWouldLoseALanguageGivesTheReason(): void
    {
        $this->runOptions = self::createStub(RunOptions::class);
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->config = self::createStub(Config::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $refusal = Result::invalidArgumentFailure(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::sentence('the language code "fil"'), \App\Core\Models\LogLevel::Info, \App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::NotHeld);
        $ffmpeg->expects($this->once())->method('applyTrackEdits')->willReturn(Result::commandFailure($refusal->getMessage())->withCause($refusal));
        $this->ffmpegProcessor = $ffmpeg;
        $record = new MediaInfoRecord(textTracks: [
            new MediaInfoText(streamOrder: 2, language: 'en'),
            new MediaInfoText(streamOrder: 3, language: 'fr'),
        ]);

        $result = $this->task($record)->processItem(new TaskRunFile('/library/Movie.mov'));

        self::assertNotNull(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::in($result));
    }
}

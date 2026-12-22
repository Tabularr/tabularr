<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Audio;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Models\LogLevel;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Audio\FixAudioDelay;
use App\Tasks\User\Audio\FixIncompatibleAac;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/** Audio removal preserves other streams and leaves at least one audio track. */
final class RemoveNonEnglishAudioTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private Config&Stub $config;
    private CommandRunner&Stub $commandRunner;
    private FileInstaller&Stub $installer;
    private FfmpegProcessor $ffmpeg;
    private OutputTempPathProvider&Stub $tempPaths;
    private SpyLogger $logger;
    private ResultHandler $resultHandler;
    private string $tempFile;
    private bool $dryRun = false;
    private bool $ignoreErrors = false;
    private int $installations = 0;

    /** @var list<string> */
    private array $commands = [];

    protected function setUp(): void
    {
        $this->tempFile = $this->createTemporaryDirectory('audio-removal') . '/output.mkv';
        $this->logger = new SpyLogger();
        $this->resultHandler = new ResultHandler($this->logger);
        $this->config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturnCallback(fn(): bool => $this->dryRun);
        $runOptions->method('isIgnoreErrors')->willReturnCallback(fn(): bool => $this->ignoreErrors);
        $this->config->method('runOptions')->willReturn($runOptions);
        $this->commandRunner = self::createStub(CommandRunner::class);
        $this->installer = self::createStub(FileInstaller::class);
        $this->installer->method('planNewVersionPath')->willReturn(Result::success());
        $this->installer->method('installNewVersion')->willReturnCallback(function (): Result {
            $this->installations++;
            return Result::successWithObject(FileReplacement::make('/library/Movie.mkv', '/library/Movie.v2.mkv', null));
        });
        $this->ffmpeg = self::createStub(FfmpegProcessor::class);
        $this->tempPaths = self::createStub(OutputTempPathProvider::class);
        $this->tempPaths->method('forSource')->willReturn(Result::successWithString($this->tempFile));
    }

    /**
     * @param list<MediaInfoAudio> $tracks
     * @param array<string, mixed> $options
     */
    private function task(array $tracks, array $options = [], ?MediaInfoService $mediaInfo = null): RemoveNonEnglishAudio
    {
        if ($mediaInfo === null) {
            $mediaInfo = self::createStub(MediaInfoService::class);
            $mediaInfo->method('getMediaInfoWithInMemoryFallback')
                ->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: $tracks)));
        }
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);

        return new RemoveNonEnglishAudio(
            $this->config,
            $this->logger,
            $this->resultHandler,
            $mediaInfo,
            $taskOptions,
            new LanguageUtils(),
            new TrackRemovalWriter($this->resultHandler, $this->installer, $this->tempPaths, $this->commandRunner, ToolPaths::offPath(), $this->ffmpeg, $this->config->runOptions(), UnreadSourceFactory::reading()),
            new LanguageMatcher(new LanguageUtils()),
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
            new \App\Tasks\Plans\TaskPlanRegistry(),
        );
    }

    /** @return list<MediaInfoAudio> */
    private function mixedTracks(): array
    {
        return [
            new MediaInfoAudio(streamOrder: 1, trackId: 2, language: 'eng'),
            new MediaInfoAudio(streamOrder: 3, trackId: 4, format: 'AC-3', title: 'French dub', language: 'fre'),
            new MediaInfoAudio(streamOrder: 5, trackId: 6, format: 'AAC', language: 'pt-BR'),
        ];
    }

    public function testTheRegistryPublishesAudioTasksWithStableIds(): void
    {
        $registry = new TaskRegistry();
        foreach ([TaskKeys::of(RemoveNonEnglishAudio::class), TaskKeys::of(FixIncompatibleAac::class), TaskKeys::of(FixAudioDelay::class)] as $id) {
            $definition = $registry->get($id);
            self::assertNotNull($definition);
            self::assertSame('audio', $definition->getCategory());
            self::assertTrue($definition->mutatesFiles());
            self::assertTrue($definition->writesFiles());
        }
        $definition = $registry->get(TaskKeys::of(RemoveNonEnglishAudio::class));
        self::assertNotNull($definition);
        self::assertSame('Remove Audio in Other Languages', $definition->getLabel());
        self::assertTrue($definition->stagesOutput());
        self::assertSame(['en', 'enm', 'mul'], $definition->getDefaultOptions()['languages_to_keep']);
        self::assertFalse($definition->getDefaultOptions()['remove_untagged']);
        self::assertSame(['languages_to_keep', 'remove_untagged'], array_column($definition->getOptionsSchema(), 'key'));
    }

    /** @return iterable<string, array{list<?string>, array<string, mixed>}> */
    public static function keptLanguages(): iterable
    {
        yield 'no audio' => [[], []];
        yield 'English aliases and regions' => [['en', 'eng', 'EN-US', 'English'], []];
        yield 'unknown languages' => [['eng', 'und', 'mul', null, '', 'null', '  '], []];
        yield 'empty list uses defaults' => [['eng', 'und', 'mul'], ['languages_to_keep' => []]];
        yield 'custom language aliases' => [['eng', 'fre', 'fr-CA'], ['languages_to_keep' => ['en', 'fr']]];
    }

    /**
     * @param list<?string> $languages
     * @param array<string, mixed> $options
     */
    #[DataProvider('keptLanguages')]
    public function testKeptTracksDoNotRewriteTheFile(array $languages, array $options): void
    {
        $tracks = array_map(static fn(?string $language): MediaInfoAudio => new MediaInfoAudio(language: $language), $languages);
        $result = $this->task($tracks, $options)->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue(($result->isSuccess() && !$result->getValue()->hasEffect()));
        self::assertFalse($result->isDryRunNoOp());
        self::assertSame([], $this->commands);
        self::assertSame(0, $this->installations);
    }

    public function testADryRunReportsLanguagesWithoutRemuxing(): void
    {
        $this->dryRun = true;
        $result = $this->task($this->mixedTracks())->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertNotNull($outcome->report);
        self::assertSame('Would remove 2 audio tracks', $outcome->report->summary);
        self::assertSame([
            ['text' => 'French', 'title' => 'Track 4, AC-3, French dub'],
            ['text' => 'Portuguese (Brazil)', 'title' => 'Track 6, AAC'],
        ], $outcome->report->details[0]->items);
        self::assertSame([], $this->commands);
    }

    /**
     * A dry run over a MOV asks the copy's question before anything is written, whether the copy keeps
     * a track whose language a MOV cannot hold, so it says the file would be skipped and why, as the
     * real run skips it, rather than that it would change the file.
     */
    public function testADryRunOfAMovAsksWhetherItsCopyWouldLoseALanguage(): void
    {
        $this->dryRun = true;
        $refusal = Result::invalidArgumentFailure(MovLanguageRefusal::sentence('the language code "fil"'), LogLevel::Info, MovLanguageRefusal::NotHeld);
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects($this->exactly(2))->method('setIsDryRun')->with(self::logicalOr(true, false));
        $ffmpeg->expects($this->once())->method('applyTrackEdits')
            ->with(self::isInstanceOf(TaskRunFile::class), ['-map', '0', '-map', '-0:3', '-map', '-0:5'])
            ->willReturn(Result::commandFailure($refusal->getMessage())->withCause($refusal));
        $this->ffmpeg = $ffmpeg;

        $result = $this->task($this->mixedTracks())->processItem(new TaskRunFile('/library/Movie.mov'));

        self::assertSame('A MOV file cannot hold the language code "fil". Convert this video to MKV first', MovLanguageRefusal::in($result)?->getMessage());
        self::assertSame(0, $this->installations);
    }

    public function testUntaggedRemovalIsOptional(): void
    {
        $this->dryRun = true;
        $tracks = [new MediaInfoAudio(streamOrder: 1, language: 'eng'), new MediaInfoAudio(streamOrder: 2)];
        self::assertTrue($this->task($tracks)->processItem(new TaskRunFile('/library/Movie.mkv'))->getValue()->hasEffect() === false);

        $result = $this->task($tracks, ['remove_untagged' => true])->processItem(new TaskRunFile('/library/Movie.mkv'));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertNotNull($outcome->report);
        self::assertSame('Would remove 1 audio track', $outcome->report->summary);
        self::assertSame('Undetermined', $outcome->report->details[0]->items[0]['text']);
    }

    /** @return iterable<string, array{bool}> */
    public static function runModes(): iterable
    {
        yield 'real run' => [false];
        yield 'dry run' => [true];
    }

    /** A language added to the list keeps no undetermined track, so that advice would not work. */
    public function testAFileOfUndeterminedTracksNamesTheOptionThatWouldRemoveThem(): void
    {
        $result = $this->task([new MediaInfoAudio(streamOrder: 1, language: 'und'), new MediaInfoAudio(streamOrder: 2)], ['remove_untagged' => true])
            ->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertSame(NameMark::fromStars('No audio tracks would remain. Every track is undetermined and *Remove Undetermined Audio* is on'), $result->getValue()->report?->summary);
        self::assertSame([], $this->commands);
    }

    #[DataProvider('runModes')]
    public function testRemovalNeverLeavesAFileWithoutAudio(bool $dryRun): void
    {
        $this->dryRun = $dryRun;
        $result = $this->task([new MediaInfoAudio(streamOrder: 1, language: 'fre')])
            ->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertFalse($outcome->changed);
        self::assertFalse($outcome->wouldChange);
        self::assertStringContainsString('No audio tracks would remain', $result->getMessage());
        self::assertSame([], $this->commands);
    }

    public function testMkvRemovesOnlySelectedAudioIdsAndInstallsTheOutput(): void
    {
        $this->commandRunner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->commands[] = $command->render();
            file_put_contents($this->tempFile, 'remuxed');
            return Result::success();
        });

        $result = $this->task($this->mixedTracks())->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $this->installations);
        self::assertSame([
            'mkvmerge -o ' . CommandLine::quote($this->tempFile) . ' --audio-tracks '
            . CommandLine::quote('!3,5') . ' ' . CommandLine::quote('/library/Movie.mkv'),
        ], $this->commands);
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertNotNull($outcome->report);
        self::assertSame('Removed 2 audio tracks', $outcome->report->summary);
    }

    /** @return iterable<string, array{string}> */
    public static function mp4Containers(): iterable
    {
        foreach (['mp4', 'm4v', 'mov'] as $extension) {
            yield $extension => [$extension];
        }
    }

    #[DataProvider('mp4Containers')]
    public function testMp4FamilyPreservesTheContainerAndAllOtherStreams(string $extension): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects($this->once())->method('setPreserveContainer')->with(true);
        $ffmpeg->expects($this->once())->method('setForcedOutputContainer')->with(null);
        $ffmpeg->expects($this->once())->method('setFinalize')->with(true);
        $ffmpeg->expects($this->once())->method('applyTrackEdits')
            ->with(self::isInstanceOf(TaskRunFile::class), ['-map', '0', '-map', '-0:3', '-map', '-0:5'])
            ->willReturn(Result::success());
        $this->ffmpeg = $ffmpeg;

        $result = $this->task($this->mixedTracks())->processItem(new TaskRunFile('/library/Movie.' . $extension));

        self::assertTrue($result->isSuccess());
        self::assertSame([], $this->commands);
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
    }

    public function testTheKeepListDeterminesTheCommandSelection(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects($this->once())->method('applyTrackEdits')
            ->with(self::isInstanceOf(TaskRunFile::class), ['-map', '0', '-map', '-0:5'])
            ->willReturn(Result::success());
        $this->ffmpeg = $ffmpeg;

        $result = $this->task($this->mixedTracks(), ['languages_to_keep' => ['en', 'fr']])
            ->processItem(new TaskRunFile('/library/Movie.mp4'));
        self::assertTrue($result->isSuccess());
    }

    /** A regional code keeps only its own region, while a base code keeps every region. */
    public function testARegionalCodeKeepsOnlyItsRegion(): void
    {
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects($this->once())->method('applyTrackEdits')
            ->with(self::isInstanceOf(TaskRunFile::class), ['-map', '0', '-map', '-0:3'])
            ->willReturn(Result::success());
        $this->ffmpeg = $ffmpeg;
        $tracks = [
            new MediaInfoAudio(streamOrder: 1, language: 'en-US'),
            new MediaInfoAudio(streamOrder: 3, language: 'en-GB'),
            new MediaInfoAudio(streamOrder: 5, language: 'pt-BR'),
        ];

        $result = $this->task($tracks, ['languages_to_keep' => ['en-US', 'pt']])
            ->processItem(new TaskRunFile('/library/Movie.mp4'));
        self::assertTrue($result->isSuccess());
    }

    public function testUnsupportedContainersAreSkipped(): void
    {
        $result = $this->task($this->mixedTracks())->processItem(new TaskRunFile('/library/Movie.avi'));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame([], $this->commands);
    }

    #[DataProvider('runModes')]
    public function testMissingStreamOrderFailsBeforeRemoval(bool $dryRun): void
    {
        $this->dryRun = $dryRun;
        $result = $this->task([new MediaInfoAudio(language: 'eng'), new MediaInfoAudio(language: 'fre')])
            ->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isInvalidMetadataFailure());
        self::assertStringContainsString('stream order', $result->getMessage());
        self::assertSame([], $this->commands);
    }

    public function testRemuxFailureDoesNotReportAChange(): void
    {
        $this->commandRunner->method('run')->willReturn(Result::commandFailure('remux failed'));
        $this->commandRunner->method('returnCode')->willReturn(2);
        $result = $this->task($this->mixedTracks())->processItem(new TaskRunFile('/library/Movie.mkv'));
        self::assertTrue($result->isCommandFailure());
        self::assertSame(0, $this->installations);
    }

    public function testFfmpegFailureIsReturned(): void
    {
        $ffmpeg = self::createStub(FfmpegProcessor::class);
        $ffmpeg->method('applyTrackEdits')->willReturn(Result::commandFailure('muxer refused'));
        $this->ffmpeg = $ffmpeg;
        $result = $this->task($this->mixedTracks())->processItem(new TaskRunFile('/library/Movie.mp4'));
        self::assertTrue($result->isCommandFailure());
    }

    public function testMetadataFailureIsReturnedWithoutRemuxing(): void
    {
        $mediaInfo = self::createStub(MediaInfoService::class);
        $mediaInfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::invalidMetadataFailure('probe failed'));
        $result = $this->task([], [], $mediaInfo)->processItem(new TaskRunFile('/library/Movie.mkv'));
        self::assertTrue($result->isSubtype(\App\Core\Models\ResultSubtype::DependencyFailure));
        self::assertSame(0, $this->installations);
    }

    public function testMissingRemuxOutputNeverReachesTheInstaller(): void
    {
        $this->commandRunner->method('run')->willReturn(Result::success());
        $result = $this->task($this->mixedTracks())->processItem(new TaskRunFile('/library/Movie.mkv'));
        self::assertTrue($result->isCommandFailure());
        self::assertSame(0, $this->installations);
    }

    /** Interrupted commands leave no installed output even with ignore_errors enabled. */
    #[DataProvider('interruptedRemoval')]
    public function testInterruptedRemovalNeverReportsAChange(bool $timedOut): void
    {
        $this->ignoreErrors = true;
        $this->commandRunner->method('timedOut')->willReturn($timedOut);
        $this->commandRunner->method('run')->willReturnCallback(function () use ($timedOut): Result {
            file_put_contents($this->tempFile, 'partial');
            return $timedOut ? Result::commandFailure('timeout') : Result::noOp('stopped');
        });
        $source = dirname($this->tempFile) . '/Movie.mkv';
        file_put_contents($source, 'original');
        $file = new TaskRunFile($source);
        $result = $this->task($this->mixedTracks())->processItem($file);
        self::assertTrue($result->isCommandFailure());
        self::assertSame(0, $this->installations);
        self::assertNull($file->getReplacement());
        self::assertSame('original', file_get_contents($source));
        self::assertFileDoesNotExist($this->tempFile);
    }

    /** @return iterable<string, array{bool}> */
    public static function interruptedRemoval(): iterable
    {
        yield 'timeout' => [true];
        yield 'stopped' => [false];
    }

    public function testMp4RunFlagsAndZeroStreamOrderReachTheProcessor(): void
    {
        $this->ignoreErrors = true;
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::once())->method('setIsDryRun')->with(false);
        $ffmpeg->expects(self::once())->method('setIsIgnoreErrors')->with(true);
        $ffmpeg->expects(self::once())->method('applyTrackEdits')
            ->with(self::anything(), ['-map', '0', '-map', '-0:0'])
            ->willReturn(Result::noOp('no edit'));
        $this->ffmpeg = $ffmpeg;
        $result = $this->task([new MediaInfoAudio(streamOrder: 1, language: 'eng'), new MediaInfoAudio(streamOrder: 0, language: 'fre')])
            ->processItem(new TaskRunFile('/library/Movie.MP4'));
        self::assertTrue($result->isCommandFailure());
        self::assertFalse($result->isDryRunNoOp());
        self::assertSame(0, $this->installations);
    }


    /** A file with no audio says so, rather than that every track of it is in a kept language. */
    public function testAFileWithNoAudioSaysItHasNone(): void
    {
        $result = $this->task([])->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertSame('The file has no audio tracks', $result->getValue()->report?->summary);
    }

    /** The default keep list reads by name, so `mul` is "Multiple languages" and not its code. */
    public function testTheDefaultReportNamesMultipleLanguages(): void
    {
        $this->dryRun = true;
        $result = $this->task([new MediaInfoAudio(streamOrder: 1, language: 'eng')])->processItem(new TaskRunFile('/library/Movie.mkv'));

        self::assertTrue($result->isSuccess());
        self::assertSame('Every audio track is in English or Multiple languages', $result->getValue()->report?->summary);
    }

    /** All undetermined spellings follow the option even when omitted from the keep list. */
    #[DataProvider('undeterminedCases')]
    public function testUndeterminedAudioFollowsTheRemovalOption(?string $language, bool $remove): void
    {
        $this->dryRun = true;
        $result = $this->task([
            new MediaInfoAudio(streamOrder: 1, language: 'eng'),
            new MediaInfoAudio(streamOrder: 2, language: $language),
        ], ['languages_to_keep' => ['en'], 'remove_untagged' => $remove])->processItem(new TaskRunFile('/library/Movie.mkv'));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertSame([true, false, $remove], [$outcome->isEvaluated(), $outcome->changed, $outcome->wouldChange]);
        self::assertSame($remove ? 'Would remove 1 audio track' : 'Every audio track is in English or has no language tag', $outcome->report?->summary);
        if ($remove) {
            self::assertSame(
                ['Would remove', \App\Tasks\Batch\Results\FileReportTagTone::Removed, 'Undetermined'],
                [$outcome->report->details[0]->label, $outcome->report->details[0]->tone, $outcome->report->details[0]->items[0]['text']],
            );
        }
        self::assertSame([], $this->commands);
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function undeterminedCases(): iterable
    {
        foreach (['und', '', 'null', null, ' UND '] as $language) {
            foreach ([false, true] as $remove) {
                yield var_export($language, true) . ($remove ? ' removed' : ' kept') => [$language, $remove];
            }
        }
    }

    /** Every task result records what it left, removed or could not read. */
    #[DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $mode, string $summary): void
    {
        $this->dryRun = $mode === 'dry';
        $tracks = $mode === 'unchanged' ? [new MediaInfoAudio(language: 'eng')] : $this->mixedTracks();
        if ($mode === 'all') {
            $tracks = [new MediaInfoAudio(language: 'fr')];
        }
        $mediaInfo = null;
        if ($mode === 'probe') {
            $mediaInfo = self::createStub(MediaInfoService::class);
            $mediaInfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::commandFailure('/tool/probe failed'));
        }
        $ffmpeg = self::createStub(FfmpegProcessor::class);
        $this->ffmpeg = $ffmpeg;
        $ffmpeg->method('applyTrackEdits')->willReturn(match ($mode) {
            'remove' => Result::commandFailure('/tool/remove failed'),
            'noop' => Result::noOp('/tool/remove stopped'),
            default => Result::success(),
        });
        $result = $this->task($tracks, ['languages_to_keep' => ['en']], $mediaInfo)->processItem(new TaskRunFile('/library/Movie.' . ($mode === 'container' ? 'avi' : 'mp4')));
        if (in_array($mode, ['probe', 'remove', 'noop'], true)) {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/tool', $report->summary);
            self::assertNotEmpty($report->details);
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertSame(
            [in_array($mode, ['all', 'container'], true), $mode === 'changed', $mode === 'dry', false],
            [$outcome->isSkipped(), $outcome->changed, $outcome->wouldChange, $outcome->matched],
        );
        self::assertSame($summary, $outcome->report?->summary);
        if (in_array($mode, ['changed', 'dry'], true)) {
            self::assertSame(
                [$mode === 'dry' ? 'Would remove' : 'Removed', \App\Tasks\Batch\Results\FileReportTagTone::Removed],
                [$outcome->report->details[0]->label, $outcome->report->details[0]->tone],
            );
        } else {
            self::assertSame([], $outcome->report->details);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportCases(): iterable
    {
        foreach ([
            'unchanged' => 'Every audio track is in English', 'changed' => 'Removed 2 audio tracks', 'dry' => 'Would remove 2 audio tracks',
            'all' => NameMark::fromStars('No audio tracks would remain. Add one of this file\'s languages to *Audio Languages to Keep*'),
            'container' => 'Audio tracks are removed from MKV, MP4, M4V, and MOV files only. Convert this video to MKV first',
            'probe' => 'Could not read the MediaInfo', 'remove' => 'Could not remove the audio tracks', 'noop' => 'Could not remove the audio tracks',
        ] as $mode => $summary) {
            yield $mode => [$mode, $summary];
        }
    }

}

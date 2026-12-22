<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\FileStamp;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
use App\MediaProcessing\Subtitles\Analysis\AssStyling;
use App\MediaProcessing\Subtitles\Analysis\AssSubtitleAnalyzer;
use App\MediaProcessing\Subtitles\Cleaning\CleanFailure;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionOutcome;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverter;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Conversion\TrackLeftReason;
use App\MediaProcessing\Subtitles\Embedding\AddedSubtitleTracks;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Embedding\SubtitleTrackAddition;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedFixOutcome;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\PlannedTracks;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildsHardLinkGuard;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * SubtitlesWorkflow orchestrates extract. (convert). Clean/trim. Embed. Its
 * filesystem-heavy success paths belong to integration coverage; this suite pins the
 * deterministic branch decisions:
 *   - container-format routing (mkv. Mkvmerge tools, otherwise ffmpeg tools),
 *   - the early return that propagates an extraction failure verbatim,
 *   - cleanSubtitle's input guards.
 */
#[AllowMockObjectsWithoutExpectations]
final class SubtitlesWorkflowTest extends TestCase
{
    use BuildsHardLinkGuard;
    use CreatesTemporaryDirectories;
    /** @var Result<never>|null */
    private ?Result $namePlanRefusal = null;

    /** @var Result<null>|null What the rewriter answers a dry run's question, success when null. */
    private ?Result $dryRunCheck = null;

    /** @var Config&Stub */
    private Config $config;
    /** @var RunOptions&Stub */
    private RunOptions $runOptions;
    /** @var SubtitleExtractorUsingMkvMerge&MockObject */
    private SubtitleExtractorUsingMkvMerge $extractorMkv;
    /** @var SubtitleExtractorUsingFfmpeg&MockObject */
    private SubtitleExtractorUsingFfmpeg $extractorFfmpeg;
    /** @var SubtitleCleaner&MockObject */
    private SubtitleCleaner $cleaner;
    /** @var EmbeddedTrackRewriter&MockObject */
    private EmbeddedTrackRewriter $rewriter;
    /** @var FileInstaller&MockObject */
    private FileInstaller $fileInstaller;
    /** @var SubtitleTrimmer&MockObject */
    private SubtitleTrimmer $trimmer;
    /** @var SubtitleConverter&Stub */
    private SubtitleConverter $converter;
    private FlatTrashPathProvider $trash;
    private SubtitlesWorkflow $workflow;

    /** @var string[] directories to clean up */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->extractorMkv = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
        $this->extractorFfmpeg = $this->createMock(SubtitleExtractorUsingFfmpeg::class);
        $this->cleaner = $this->createMock(SubtitleCleaner::class);
        $this->rewriter = $this->createMock(EmbeddedTrackRewriter::class);
        $this->rewriter->method('supports')->willReturnCallback(
            static fn(string $extension): bool => in_array(strtolower($extension), ['mkv', 'mp4', 'm4v', 'mov'], true),
        );
        $this->rewriter->method('checkInADryRun')->willReturnCallback(fn(): Result => $this->dryRunCheck ?? Result::success());
        $this->fileInstaller = $this->createMock(FileInstaller::class);
        $this->fileInstaller->method('planNewVersionPath')->willReturnCallback(fn(): Result => $this->namePlanRefusal ?? Result::success());
        $this->trimmer = $this->createMock(SubtitleTrimmer::class);
        $this->converter = self::createStub(SubtitleConverter::class);

        $this->workflow = new SubtitlesWorkflow(
            $this->runOptions,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::createStub(SubtitleHelper::class),
            $this->extractorMkv,
            $this->extractorFfmpeg,
            $this->rewriter,
            self::createStub(AssSubtitleAnalyzer::class),
            $this->converter,
            $this->cleaner,
            $this->trimmer,
            $this->fileInstaller,
            $this->trash = new FlatTrashPathProvider(fn(): string => $this->config->getTrashDir()),
            FileTransferFactory::sameDevice(),
            new LanguageMatcher(new LanguageUtils()),
            $this->unlinkedFileGuard(),
        );
    }


    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            // scandir(), not glob('/*'): every file this directory collects is a
            // dotfile in the legacy layout, and glob skips those - which left the directory
            // non-empty and rmdir() warning.
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $inside = $dir . '/' . $entry;
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedWorkflows(): iterable
    {
        foreach (['convert', 'clean', 'fix', 'trim'] as $operation) {
            foreach ($operation === 'trim' ? ['mkv'] : ['mkv', 'mp4'] as $container) {
                yield $operation . ' ' . $container => [$operation, $container];
            }
        }
    }

    /** @param 'convert'|'clean'|'fix'|'trim' $operation */
    #[DataProvider('refusedWorkflows')]
    public function testNameRefusalPreventsSubtitleExtraction(string $operation, string $container): void
    {
        $message = 'The new version cannot be installed';
        $this->namePlanRefusal = Result::fileSystemFailure($message);
        $this->fileInstaller->expects(self::once())->method('planNewVersionPath')->willReturn(Result::fileSystemFailure($message));
        $this->extractorMkv->expects(self::never())->method('extractSubtitles');
        $this->extractorFfmpeg->expects(self::never())->method('extractSubtitles');
        $this->rewriter->expects(self::never())->method('rewrite');
        $item = new TaskRunFile('/media/episode.' . $container);
        $tracks = $this->oneTrack();
        $result = match ($operation) {
            'convert' => $this->workflow->extractConvertCleanEmbed($item, $tracks, 'srt', 'ass', finalize: false),
            'clean' => $this->workflow->extractCleanEmbed($item, $tracks, finalize: false),
            'fix' => $this->workflow->extractFixEmbed($item, $tracks, null, static fn(SubtitleTrack $track, string $path): Result => Result::successWithString($path), finalize: false),
            'trim' => $this->workflow->extractTrimEmbed($item, $tracks, 60.0, finalize: false),
        };

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame($message, $result->getMessage());
    }

    // Container-format routing on extract

    public function testExtractConvertCleanEmbedUsesMkvMergeExtractorForMkv(): void
    {
        $item = new TaskRunFile('/media/show.mkv');
        $this->extractorFfmpeg->expects($this->never())->method('extractSubtitles');
        $this->extractorMkv->expects($this->once())->method('extractSubtitles')
            ->willReturn(Result::commandFailure('extract exploded'));

        $result = $this->workflow->extractConvertCleanEmbed($item, $this->oneTrack(), 'ass', 'srt');

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('extract exploded', $result->getMessage());
    }

    public function testExtractConvertCleanEmbedUsesFfmpegExtractorForNonMkv(): void
    {
        $item = new TaskRunFile('/media/show.mp4');
        $this->extractorMkv->expects($this->never())->method('extractSubtitles');
        $this->extractorFfmpeg->expects($this->once())->method('extractSubtitles')
            ->willReturn(Result::commandFailure('ffmpeg extract exploded'));

        $result = $this->workflow->extractConvertCleanEmbed($item, $this->oneTrack(), 'ass', 'srt');

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('ffmpeg extract exploded', $result->getMessage());
    }

    public function testAnEmptyCleaningLanguageSelectionExtractsEveryLanguage(): void
    {
        $spanish = $this->track($this->subtitleFile(name: 'show.3.srt'), id: 3, language: 'spa');
        $untagged = $this->track($this->subtitleFile(name: 'show.4.srt'), id: 4, language: '');
        $bitmap = $this->track($this->subtitleFile(name: 'show.5.sup'), extension: 'sup', id: 5, language: 'eng');
        $this->extractorMkv->expects($this->once())->method('extractSubtitles')
            ->with($this->anything(), $this->callback(
                static fn(SubtitleTrackCollection $tracks): bool => $tracks->toArray() === [$spanish, $untagged],
            ))->willReturn(Result::commandFailure('Extraction stopped.'));

        $result = $this->workflow->extractCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$spanish, $untagged, $bitmap]),
            langToClean: [],
            options: new SubtitleCleaningOptions(languages: []),
        );

        self::assertTrue($result->isFailure());
        self::assertSame('Extraction stopped.', $result->getMessage());
    }

    public function testExtractCleanEmbedUsesMkvMergeExtractorForMkv(): void
    {
        $item = new TaskRunFile('/media/show.mkv');
        $this->extractorFfmpeg->expects($this->never())->method('extractSubtitles');
        $this->extractorMkv->expects($this->once())->method('extractSubtitles')
            ->willReturn(Result::commandFailure('boom'));

        $result = $this->workflow->extractCleanEmbed($item, $this->oneTrack());

        $this->assertTrue($result->isFailure());
    }

    public function testExtractCleanEmbedUsesFfmpegExtractorForNonMkv(): void
    {
        $item = new TaskRunFile('/media/show.mp4');
        $this->extractorMkv->expects($this->never())->method('extractSubtitles');
        $this->extractorFfmpeg->expects($this->once())->method('extractSubtitles')
            ->willReturn(Result::commandFailure('boom'));

        $result = $this->workflow->extractCleanEmbed($item, $this->oneTrack());

        $this->assertTrue($result->isFailure());
    }

    /**
     * ffmpeg cannot carry the other streams of an AVI or a transport stream through a
     * stream copy, so their tracks are refused before anything is extracted.
     */
    public function testAContainerTheRewriteCannotWriteIsRefusedBeforeExtracting(): void
    {
        $this->extractorMkv->expects($this->never())->method('extractSubtitles');
        $this->extractorFfmpeg->expects($this->never())->method('extractSubtitles');

        $result = $this->workflow->extractCleanEmbed(new TaskRunFile('/media/show.avi'), $this->oneTrack());

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('MKV, MP4, M4V, and MOV', $result->getMessage());
    }

    /** Only the tracks a pipeline may change are extracted, so a file with none extracts nothing. */
    public function testAFileWithNoCandidateTrackExtractsNothing(): void
    {
        $this->extractorMkv->expects($this->never())->method('extractSubtitles');

        $clean = $this->workflow->extractCleanEmbed(new TaskRunFile('/media/show.mkv'), $this->oneTrack(), ['ass']);
        $trim = $this->workflow->extractTrimEmbed(new TaskRunFile('/media/show.mkv'), $this->oneTrack(), 120.0, ['srt'], ['fre']);

        $this->assertTrue($clean->isSuccess());
        $this->assertStringContainsString('subtitles to clean', $clean->getMessage());
        $this->assertTrue($trim->isSuccess());
        self::assertFalse($clean->getValue()->hasChanges());
        self::assertSame([], $trim->getValue()->trimmed);
    }

    public function testOnlyTheCandidateTracksAreHandedToTheExtractor(): void
    {
        $candidate = $this->track($this->subtitleFile(name: 'show.4.srt'));
        $other = $this->track($this->subtitleFile(name: 'show.5.sup'), extension: 'sup', id: 5);
        $this->extractorMkv->expects($this->once())->method('extractSubtitles')
            ->with($this->anything(), $this->callback(static fn(SubtitleTrackCollection $tracks): bool => $tracks->toArray() === [$candidate]))
            ->willReturn(Result::commandFailure('stop here'));

        $result = $this->workflow->extractCleanEmbed(new TaskRunFile('/media/show.mkv'), new SubtitleTrackCollection([$candidate, $other]));

        $this->assertTrue($result->isFailure());
    }

    /** No language list takes a track in any language, as Repair Duration Mismatch asks. */
    public function testATrimWithNoLanguageListTakesEveryLanguage(): void
    {
        $french = $this->track($this->subtitleFile(name: 'show.4.srt'), language: 'fre');
        $this->extractorMkv->expects($this->once())->method('extractSubtitles')
            ->with($this->anything(), $this->callback(static fn(SubtitleTrackCollection $tracks): bool => $tracks->toArray() === [$french]))
            ->willReturn(Result::commandFailure('stop here'));

        $result = $this->workflow->extractTrimEmbed(new TaskRunFile('/media/show.mkv'), new SubtitleTrackCollection([$french]), 120.0, null, null);

        $this->assertTrue($result->isFailure());
    }

    public function testExtractTrimEmbedUsesTheMkvMergeExtractor(): void
    {
        $item = new TaskRunFile('/media/show.mkv');
        $this->extractorFfmpeg->expects($this->never())->method('extractSubtitles');
        $this->extractorMkv->expects($this->once())->method('extractSubtitles')
            ->willReturn(Result::commandFailure('trim-pipeline extract failed'));

        $result = $this->workflow->extractTrimEmbed($item, $this->oneTrack(), 1200.0);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('trim-pipeline extract failed', $result->getMessage());
    }

    /**
     * Trimming is a Matroska task whose track ids are mkvmerge's. An MP4 fails before
     * anything is extracted.
     */
    public function testExtractTrimEmbedRefusesAnMp4BeforeExtracting(): void
    {
        $this->extractorFfmpeg->expects($this->never())->method('extractSubtitles');
        $this->extractorMkv->expects($this->never())->method('extractSubtitles');

        $result = $this->workflow->extractTrimEmbed(new TaskRunFile('/media/show.mp4'), new SubtitleTrackCollection(), 1200.0);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('MKV files only', $result->getMessage());
    }

    // cleanSubtitle input guards

    public function testCleanSubtitleFailsWhenFileMissing(): void
    {
        $item = new TaskRunFile('/media/show.mkv');
        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);
        $file->method('getRealPath')->willReturn('/definitely/not/here.srt');

        // The cleaner must never be reached. The guard short-circuits first.
        $this->cleaner->expects($this->never())->method('cleanSubtitle');

        $result = $this->workflow->cleanSubtitle($item, $file);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('not found or empty', $result->getMessage());
    }

    public function testCleanSubtitleRejectsNonSrtAssExtension(): void
    {
        $item = new TaskRunFile('/media/show.mkv');
        $realFile = $this->makeTempFile('this file has more than four bytes');

        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);
        $file->method('getRealPath')->willReturn($realFile);
        $file->method('getExtension')->willReturn('txt'); // exists & non-empty, but wrong type

        $this->cleaner->expects($this->never())->method('cleanSubtitle');

        $result = $this->workflow->cleanSubtitle($item, $file);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('not an SRT, ASS, or SSA file', $result->getMessage());
    }

    /**
     * A subtitle the cleaner refuses on language grounds is refused here, before the
     * backup copy. The cleaner gates it on its own either way, and asking first is what
     * keeps a run over a library from copying every foreign sidecar into the trash and
     * deleting it again.
     */
    public function testCleanSubtitleStopsAtTheLanguageGateBeforeTakingABackup(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);

        $this->cleaner->method('languageSkipResult')->willReturn(Result::noOp('show.hr.srt: skipped, Croatian.'));
        $this->cleaner->expects($this->never())->method('cleanSubtitle');

        $result = $this->workflow->cleanSubtitle(new TaskRunFile('/media/show.mkv'), $this->subtitleFile());

        $this->assertTrue($result->isNoOp());
        $this->assertStringContainsString('skipped', $result->getMessage());
        $this->assertSame([], glob($trashDir . '/*') ?: [], 'nothing is copied for a file that is never touched');
    }

    /** Keep and Remove choices reach the cleaner unchanged, so a planned clean applies them. */
    public function testCleanSubtitleHandsTheLineChoicesToTheCleaner(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(false);
        $choices = ['10000:abc' => 'keep', '30000:def' => 'remove'];
        $this->cleaner->expects($this->once())->method('cleanSubtitle')
            ->with(self::anything(), self::anything(), self::anything(), $choices)
            ->willReturn(Result::noOp('already clean'));

        $result = $this->workflow->cleanSubtitle(new TaskRunFile('/media/show.mkv'), $this->subtitleFile(), null, null, $choices);

        $this->assertTrue($result->isNoOp());
    }

    // The dry run stops before the rewrite

    /**
     * The embed is a full re-mux of the video, 3 to 25 seconds a file. The dry run ran it
     * and only then checked the flag, so a dry run over a library did all the work and
     * threw it away. The per-track analysis above it is what the dry run exists to show.
     */
    public function testADryRunNeverRunsTheEmbedder(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::dryRunNoOp('would clean'));
        $this->rewriter->expects($this->never())->method('rewrite');

        $result = $this->workflow->extractCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile(substantive: true))]),
        );

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isDryRun(), 'the run books this item as would-change');
        self::assertCount(1, $result->getValue()->cleaned);
        self::assertStringContainsString('1 of 1 tracks', $result->getMessage());
    }

    /**
     * A dry run over a MOV that the rewrite would skip for a language QuickTime's table lacks says
     * the file would be skipped and why, as the real run skips it, rather than that it would change.
     */
    public function testADryRunOverAMovTheRewriteWouldSkipIsTheRefusal(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorFfmpeg->method('extractSubtitles')->willReturn(Result::success());
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::dryRunNoOp('would clean'));
        $this->rewriter->expects($this->never())->method('rewrite');
        $this->dryRunCheck = Result::invalidArgumentFailure('A MOV file cannot hold the language code "fil". Convert this video to MKV first', LogLevel::Info, MovLanguageRefusal::NotHeld);

        $result = $this->workflow->extractCleanEmbed(
            new TaskRunFile('/media/show.mov'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile(substantive: true))]),
        );

        self::assertNotNull(MovLanguageRefusal::in($result), $result->getMessage());
    }

    /**
     * A subtitle whose only change is its line endings, byte order mark or encoding is
     * clean. Counting it as work to do meant a dry run proposed re-muxing nearly every
     * file in the library.
     */
    public function testANormalizationOnlyTrackIsNotWorthEmbedding(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::noOp('already clean'));
        $this->rewriter->expects($this->never())->method('rewrite');

        $result = $this->workflow->extractCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile(substantive: false))]),
        );

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->hasChanges());
        self::assertStringContainsString('are clean', $result->getMessage());
    }

    /**
     * A track whose every cue scores as an ad is kept whole under its own reason, and the
     * other track is still cleaned and rewritten.
     */
    public function testATrackOfAdsAloneIsKeptAndTheOtherTrackIsCleaned(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $ads = $this->subtitleFile(name: 'ads.tmp');
        $dialogue = $this->subtitleFile(modified: true, substantive: true, name: 'dialogue.tmp');
        $this->cleaner->method('cleanSubtitle')->willReturnCallback(
            static fn(SubtitleFile $file, ?SubtitleCleaningOptions $options, callable $beforeWrite): Result => $file === $ads
                ? Result::commandFailure('Cleaning stops, because it would remove every line of the subtitle. Check the cleaning options.')->withFailureReason(CleanFailure::EveryCueIsAnAd)
                : self::resultAfterWrite($beforeWrite, Result::success()),
        );
        $this->rewriter->expects($this->once())->method('rewrite')
            ->with(self::anything(), self::countOf(1))
            ->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv'));

        $result = $this->workflow->extractCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($ads, id: 3), $this->track($dialogue, id: 5)]),
            finalize: false,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertSame([5], array_map(static fn(SubtitleTrackSummary $track): int => $track->trackId, $outcome->cleaned));
        self::assertSame([[3, TrackLeftReason::EveryCueIsAnAd]], array_map(
            static fn(array $left): array => [$left['track']->trackId, $left['reason']],
            $outcome->left,
        ));
    }

    /** Any other failure of a track still fails the video. */
    public function testAnyOtherCleanFailureStillFailsTheVideo(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::fileSystemFailure('Failed to write'));
        $this->rewriter->expects($this->never())->method('rewrite');

        $result = $this->workflow->extractCleanEmbed(new TaskRunFile('/media/show.mkv'), $this->oneTrack(), finalize: false);

        self::assertTrue($result->isFailure());
    }

    /** The other side of the same gate: a real run still rewrites. */
    public function testARealRunStillRunsTheEmbedder(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->cleanerResultAfterWrite(Result::success());
        $this->rewriter->expects($this->once())->method('rewrite')
            ->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv'));

        $result = $this->workflow->extractCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile(modified: true, substantive: true))]),
            finalize: false,
        );

        self::assertTrue($result->isSuccess());
    }

    /**
     * A copy is cleaned with the language gate read from the file's own name, and the file itself
     * stays as it was, because the copy waits in Staged Files or is installed once the run is sure.
     */
    public function testACleanedCopyLeavesTheFileAsItWas(): void
    {
        $path = $this->makeTempFile("1\n00:00:01,000 --> 00:00:02,000\nhello\n", 'Show.en.srt');
        $copy = dirname($path) . '/copy.srt';
        $this->cleaner->expects($this->once())->method('languageSkipResult')
            ->with(self::callback(static fn(SubtitleFile $file): bool => $file->getRealPath() === $path))
            ->willReturn(null);
        $this->cleaner->expects($this->once())->method('cleanSubtitle')
            ->with(self::callback(static fn(SubtitleFile $file): bool => $file->getRealPath() === $copy))
            ->willReturnCallback(static function (SubtitleFile $file) use ($copy): Result {
                file_put_contents($copy, 'cleaned');

                return Result::success();
            });

        $result = $this->workflow->cleanSubtitleCopy(new SubtitleFile($path, new SubtitleCleanerFileData()), new SubtitleFile($copy, new SubtitleCleanerFileData()), new SubtitleCleaningOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($copy, $result->getValue()->getRealPath());
        self::assertStringEqualsFile($copy, 'cleaned');
        self::assertStringEqualsFile($path, "1\n00:00:01,000 --> 00:00:02,000\nhello\n");
    }

    public function testACopyOfASubtitleOutsideTheLanguagesIsNeverMade(): void
    {
        $path = $this->makeTempFile("1\n00:00:01,000 --> 00:00:02,000\nhola\n", 'Show.es.srt');
        $this->cleaner->method('languageSkipResult')->willReturn(Result::noOp('Spanish subtitle is not cleaned.'));
        $this->cleaner->expects($this->never())->method('cleanSubtitle');

        $result = $this->workflow->cleanSubtitleCopy(new SubtitleFile($path, new SubtitleCleanerFileData()), new SubtitleFile(dirname($path) . '/copy.srt', new SubtitleCleanerFileData()), new SubtitleCleaningOptions());

        self::assertTrue($result->isNoOp());
        self::assertFileDoesNotExist(dirname($path) . '/copy.srt');
    }

    /** A cue the cleaner removed at exactly the threshold leaves the workflow with its track, for Wait When Unsure. */
    public function testTheCleanPipelineCarriesTheCuesRemovedAtTheThreshold(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->cleanerResultAfterWrite(Result::success());
        $this->rewriter->method('rewrite')->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv'));
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setText('Subtitles by someone');
        $line->setStartTime(12.0);
        $file = $this->subtitleFile(modified: true, substantive: true);
        $file->getCleanerData()->addThresholdRemoval($line);

        $result = $this->workflow->extractCleanEmbed(new TaskRunFile('/media/show.mkv'), new SubtitleTrackCollection([$this->track($file, id: 3)]), finalize: false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['at' => 12.0, 'text' => 'Subtitles by someone', 'track' => 'track 3, eng']], $result->getValue()->thresholdRemovals);
    }

    /**
     * The pipelines hand the cleaner the run's options rather than the defaults.
     *
     * The language gate rides in that object, so a pipeline that dropped it would clean an
     * extracted Spanish track against the English ad profile whatever the task was told.
     */
    public function testTheExtractCleanPipelineHandsTheCleanerTheRunsOptions(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());

        $received = null;
        $this->cleaner->method('cleanSubtitle')->willReturnCallback(
            function (SubtitleFile $file, ?SubtitleCleaningOptions $options = null) use (&$received): Result {
                $received = $options;

                return Result::noOp('already clean');
            },
        );

        $run = $this->workflow->extractCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile())]),
            ['srt', 'ass'],
            ['eng', 'en'],
            new SubtitleCleaningOptions(languages: []),
        );

        self::assertTrue($run->isSuccess(), $run->getMessage());

        self::assertInstanceOf(SubtitleCleaningOptions::class, $received);
        self::assertSame([], $received->languages);
    }

    public function testTheConvertPipelineHandsTheCleanerTheRunsOptions(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());

        $received = null;
        $this->cleaner->method('cleanSubtitle')->willReturnCallback(
            function (SubtitleFile $file, ?SubtitleCleaningOptions $options = null) use (&$received): Result {
                $received = $options;

                return Result::noOp('already clean');
            },
        );

        $run = $this->workflow->extractConvertCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile())]),
            'vtt',
            'srt',
            ['srt', 'ass'],
            ['eng', 'en'],
            new SubtitleCleaningOptions(languages: []),
        );

        self::assertSame([TrackLeftReason::AlreadyClean], $this->leftReasons($run));

        self::assertInstanceOf(SubtitleCleaningOptions::class, $received);
        self::assertSame([], $received->languages);
    }

    /**
     * A dry run of the convert pipeline says which tracks a real run would convert and
     * which it would only clean, and embeds nothing.
     */
    public function testADryRunOfTheConvertPipelineReportsWhatItWouldChange(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::dryRunNoOp('would clean'));
        $this->rewriter->expects($this->never())->method('rewrite');

        $run = $this->workflow->extractConvertCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([
                $this->track($this->subtitleFile(name: 'show.3.vtt'), extension: 'vtt', id: 3, title: 'SDH'),
                $this->track($this->subtitleFile(substantive: true, name: 'show.4.srt')),
                $this->track($this->subtitleFile(name: 'show.5.srt'), id: 5),
            ]),
            'vtt',
            'srt',
        );

        self::assertTrue($run->isSuccess(), $run->getMessage());
        $outcome = $run->getValue();
        self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
        self::assertTrue($outcome->isDryRun());
        self::assertNull($outcome->embeddedFile);
        self::assertEquals([new SubtitleTrackSummary(3, 'eng', 'vtt', 'SDH')], $outcome->converted);
        self::assertEquals([new SubtitleTrackSummary(4, 'eng', 'srt')], $outcome->cleaned);
        self::assertStringContainsString('2 of 3 tracks', $run->getMessage());
    }

    /**
     * A dry run still converts the extracted temp copy to learn what it would convert, and
     * copies nothing into the trash, because it changes no file a restore could undo.
     */
    public function testADryRunOfTheConvertPipelineWritesNothingToTheTrash(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::dryRunNoOp('would clean'));

        $item = new TaskRunFile('/media/show.mkv');
        $run = $this->workflow->extractConvertCleanEmbed(
            $item,
            new SubtitleTrackCollection([
                $this->track($this->subtitleFile(name: 'show.3.vtt'), extension: 'vtt', id: 3),
                $this->track($this->subtitleFile(substantive: true, name: 'show.4.srt')),
            ]),
            'vtt',
            'srt',
        );

        self::assertTrue($run->isSuccess(), $run->getMessage());
        $outcome = $run->getValue();
        self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
        self::assertCount(1, $outcome->converted);
        self::assertSame([], array_values(array_diff(scandir($trashDir) ?: [], ['.', '..'])));
        self::assertNull($item->getItemDataValue('__trash_files'));
    }

    /** A real run carries the same record out with the file it embedded. */
    public function testARealRunOfTheConvertPipelineReportsWhatItConverted(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        // The cleaner passes over both tracks, so the converted one is all there is to list.
        $this->cleaner->method('languageSkipResult')->willReturn(Result::noOp('not cleaned'));
        $this->rewriter->expects($this->once())->method('rewrite')
            ->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv'));

        $run = $this->workflow->extractConvertCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([
                $this->track($this->subtitleFile(name: 'show.3.vtt'), extension: 'vtt', id: 3),
                $this->track($this->subtitleFile(name: 'show.4.srt')),
            ]),
            'vtt',
            'srt',
            finalize: false,
        );

        self::assertTrue($run->isSuccess(), $run->getMessage());
        $outcome = $run->getValue();
        self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
        self::assertFalse($outcome->isDryRun());
        self::assertSame('/media/.tmp/show.abcd1234.mkv', $outcome->embeddedFile);
        self::assertEquals([new SubtitleTrackSummary(3, 'eng', 'vtt')], $outcome->converted);
        self::assertSame([], $outcome->cleaned, 'a track the cleaner left alone is not listed');
    }

    /**
     * Only the changed tracks reach the rewrite. A Matroska track is addressed by its
     * mkvmerge id and UID, and an MP4 track by its position among the subtitle streams.
     *
     * @return iterable<string, array{string, TrackRewrite}>
     */
    public static function addressing(): iterable
    {
        yield 'matroska' => ['/media/show.mkv', TrackRewrite::atStreamIndex(3, '77')];
        yield 'mp4' => ['/media/show.mp4', TrackRewrite::atSubtitleOrdinal(3)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('addressing')]
    public function testOnlyTheChangedTrackIsHandedToTheRewrite(string $video, TrackRewrite $address): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->extractorFfmpeg->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->cleaner->method('languageSkipResult')->willReturn(Result::noOp('not cleaned'));
        $converted = $this->subtitleFile(name: 'show.3.vtt');
        $received = null;
        $this->rewriter->expects($this->once())->method('rewrite')
            ->willReturnCallback(static function (TaskRunFile $item, array $rewrites) use (&$received): Result {
                $received = $rewrites;
                return Result::successWithString('/media/.tmp/show.abcd1234.mkv');
            });

        $run = $this->workflow->extractConvertCleanEmbed(
            new TaskRunFile($video),
            new SubtitleTrackCollection([
                $this->track($converted, extension: 'vtt', id: 3, uid: '77'),
                $this->track($this->subtitleFile(name: 'show.4.srt'), uid: '88'),
            ]),
            'vtt',
            'srt',
            finalize: false,
        );

        self::assertTrue($run->isSuccess(), $run->getMessage());
        self::assertEquals([$address->withContent($converted->getRealPath())], $received);
    }

    /**
     * The add pipeline adds a track named after its source right after it, rewrites no track,
     * leaves the video's other tracks out of the extraction, and keeps no copy in the trash.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('addressing')]
    public function testTheAddPipelineAddsANamedTrackAfterItsSourceAndRewritesNone(string $video, TrackRewrite $address): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->extractorFfmpeg->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->rewriter->expects($this->never())->method('rewrite');
        $source = $this->subtitleFile(name: 'show.3.vtt');
        $received = null;
        $this->rewriter->expects($this->once())->method('addBeside')
            ->willReturnCallback(static function (TaskRunFile $item, array $additions) use (&$received): Result {
                $received = $additions;
                return Result::successWithObject(new AddedSubtitleTracks('/media/.tmp/show.abcd1234.mkv', [['ordinal' => 1, 'sourceOrdinal' => 0]]));
            });

        $item = new TaskRunFile($video);
        $run = $this->workflow->extractConvertAddBeside(
            $item,
            new SubtitleTrackCollection([
                $this->track($source, extension: 'vtt', id: 3, title: 'English', uid: '77'),
                $this->track($this->subtitleFile(name: 'show.4.srt'), uid: '88'),
            ]),
            ['ass', 'vtt'],
            ['en'],
            finalize: false,
        );

        self::assertTrue($run->isSuccess(), $run->getMessage());
        self::assertEquals([new SubtitleTrackAddition($address, $source->getRealPath(), 'English (Converted from WebVTT)')], $received);
        $outcome = $run->getValue();
        self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
        self::assertEquals([new SubtitleTrackSummary(3, 'eng', 'vtt', 'English')], $outcome->converted);
        self::assertSame('/media/.tmp/show.abcd1234.mkv', $outcome->embeddedFile);
        self::assertNull($item->getItemDataValue('__trash_files'));
    }

    /** A dry run of the add pipeline converts the copy, adds nothing, and says what it would add. */
    public function testADryRunOfTheAddPipelineAddsNothing(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->rewriter->expects($this->never())->method('addBeside');

        $run = $this->workflow->extractConvertAddBeside(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile(name: 'show.3.vtt'), extension: 'vtt', id: 3)]),
            ['vtt'],
            ['en'],
        );

        self::assertTrue($run->isSuccess(), $run->getMessage());
        $outcome = $run->getValue();
        self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
        self::assertTrue($outcome->isDryRun());
        self::assertCount(1, $outcome->converted);
    }

    /** A clean track in the convert pipeline has no conversion or cleaning to back up. */
    public function testARealConvertRunLeavesAnUnchangedTrackOutOfTrash(): void
    {
        $this->config->method('getTrashDir')->willReturn('');
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::noOp('already clean'));
        $this->rewriter->expects($this->never())->method('rewrite');

        $item = new TaskRunFile('/media/show.mkv');
        $run = $this->workflow->extractConvertCleanEmbed(
            $item,
            new SubtitleTrackCollection([$this->track($this->subtitleFile(name: 'show.4.srt'))]),
            'vtt',
            'srt',
        );

        self::assertSame([TrackLeftReason::AlreadyClean], $this->leftReasons($run));
        self::assertNull($item->getItemDataValue('__trash_files'));
    }

    /**
     * A MOV the rewrite refuses for a language QuickTime's table lacks is left as it was, so the
     * copies the run kept in the trash of its tracks, the extracted original and the cleaned one,
     * are taken back, files and records both, and the Trash page lists nothing for it. Copies the
     * file had before the pipeline began stay.
     */
    public function testAMovTheRewriteRefusesTakesBackTheCopiesItsTracksLeftInTheTrash(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorFfmpeg->method('extractSubtitles')->willReturn(Result::success());
        $this->cleanerResultAfterWrite(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->rewriter->method('rewrite')->willReturn(
            Result::invalidArgumentFailure('A MOV file cannot hold the language code "fil". Convert this video to MKV first', LogLevel::Info, MovLanguageRefusal::NotHeld),
        );
        file_put_contents($trashDir . '/earlier.srt', 'kept by an earlier step');

        foreach (['clean', 'convert'] as $pipeline) {
            $item = new TaskRunFile('/media/show.mov');
            $item->addTrashFile('original_subtitle', 'earlier.srt');
            $run = $pipeline === 'clean'
                ? $this->workflow->extractCleanEmbed($item, new SubtitleTrackCollection([$this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.4.srt'))]), finalize: false)
                : $this->workflow->extractConvertCleanEmbed($item, new SubtitleTrackCollection([$this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.3.vtt'), extension: 'vtt', id: 3)]), 'vtt', 'srt', finalize: false);

            self::assertNotNull(MovLanguageRefusal::in($run), $pipeline . ': ' . $run->getMessage());
            self::assertSame([['role' => 'original_subtitle', 'filename' => 'earlier.srt', 'track' => null, 'original_path' => null, 'track_info' => null]], $item->getItemDataValue('__trash_files'), $pipeline);
            self::assertSame(['earlier.srt'], array_values(array_diff(scandir($trashDir) ?: [], ['.', '..'])), $pipeline . ' leaves no copy of a track in the trash.');
        }
    }

    /**
     * What leaves a video as it was after a pipeline kept copies of its tracks: a rewrite that
     * fails or stops, a rewrite that finds every track equal, an install that fails, and a throw.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function runsThatLeaveTheVideo(): iterable
    {
        foreach (['clean', 'convert', 'fix', 'trim'] as $pipeline) {
            foreach (['the rewrite fails', 'the rewrite changes nothing', 'the install fails', 'the rewrite throws', 'the install throws'] as $ending) {
                yield $pipeline . ', ' . $ending => [$pipeline, $ending];
            }
        }
    }

    /**
     * A run that leaves the video as it was takes back the copies of its tracks it kept in the
     * trash, files and records both, whatever ended it, so the Trash page lists only copies of
     * changes that happened. A copy an earlier step of the run kept stays.
     */
    #[DataProvider('runsThatLeaveTheVideo')]
    public function testARunThatLeavesTheVideoTakesBackItsTrackCopies(string $pipeline, string $ending): void
    {
        $trashDir = $this->trashWithAnEarlierCopy();
        $rewrite = $this->rewriter->method('rewrite');
        $install = $this->fileInstaller->method('installNewVersion');
        $ending === 'the install throws'
            ? $install->willThrowException(new \RuntimeException('The step stopped.'))
            : $install->willReturn(Result::fileSystemFailure('The trash folder cannot be written.'));
        match ($ending) {
            'the rewrite throws' => $rewrite->willThrowException(new \RuntimeException('The step stopped.')),
            'the rewrite fails' => $rewrite->willReturn(Result::commandFailure('Stopped after 8 seconds, the time limit per file.')),
            'the rewrite changes nothing' => $rewrite->willReturn(Result::noOp('No subtitle track changes')),
            default => $rewrite->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv')),
        };
        $item = $this->itemWithAnEarlierCopy();

        try {
            $run = $this->runPipelineThatKeepsACopy($pipeline, $item, $trashDir);
        } catch (\RuntimeException $e) {
            $run = Result::commandFailure('Thrown: ' . $e->getMessage());
        }

        self::assertSame($ending !== 'the rewrite changes nothing', $run->isFailure());
        self::assertSame(str_contains($ending, 'throws'), $run->getMessage() === 'Thrown: The step stopped.', $run->getMessage());
        $this->assertOnlyTheEarlierCopyIsLeft($item, $trashDir);
    }

    /** A track whose clean fails after another track's copies were kept fails the video, so those copies go too. */
    public function testALaterTrackThatFailsTakesBackTheCopiesOfTheEarlierOne(): void
    {
        $trashDir = $this->trashWithAnEarlierCopy();
        $cleaned = 0;
        $this->cleaner->method('cleanSubtitle')->willReturnCallback(static function (SubtitleFile $file, ?SubtitleCleaningOptions $options, ?callable $beforeWrite) use (&$cleaned): Result {
            self::assertNotNull($beforeWrite);
            $beforeWrite();

            return ++$cleaned === 1 ? Result::success() : Result::parsingFailure('The subtitle cannot be read.');
        });
        $item = $this->itemWithAnEarlierCopy();

        $run = $this->workflow->extractCleanEmbed($item, new SubtitleTrackCollection([
            $this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.4.srt')),
            $this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.5.srt'), id: 5),
        ]));

        self::assertTrue($run->isFailure());
        self::assertSame(2, $cleaned);
        $this->assertOnlyTheEarlierCopyIsLeft($item, $trashDir);
    }

    /** A track whose conversion fails is left, and when no other track changes the video stays as it was. */
    public function testATrackThatCannotBeConvertedLeavesNoCopyWhereNothingElseChanged(): void
    {
        $trashDir = $this->trashWithAnEarlierCopy();
        $this->converter->method('convertSubtitle')->willReturn(Result::parsingFailure('The subtitle cannot be converted.'));
        $item = $this->itemWithAnEarlierCopy();

        $run = $this->workflow->extractConvertCleanEmbed($item, new SubtitleTrackCollection([$this->track($this->subtitleFile(name: 'show.3.vtt'), extension: 'vtt', id: 3)]), 'vtt', 'srt');

        self::assertTrue($run->isSuccess(), $run->getMessage());
        self::assertSame([TrackLeftReason::ConversionFailed], $this->leftReasons($run));
        $this->assertOnlyTheEarlierCopyIsLeft($item, $trashDir);
    }

    /**
     * A task that installs the file itself, as Clean Embedded Subtitles does at Wait When Unsure,
     * passes the copies the file had before, and an install that fails takes back the ones after them.
     */
    public function testAnInstallTheTaskMakesItselfTakesBackTheCopiesWhenItFails(): void
    {
        $trashDir = $this->trashWithAnEarlierCopy();
        $this->rewriter->method('rewrite')->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv'));
        $this->fileInstaller->method('installNewVersion')->willReturn(Result::fileSystemFailure('The trash folder cannot be written.'));
        $item = $this->itemWithAnEarlierCopy();
        $tracks = new SubtitleTrackCollection([$this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.4.srt'))]);
        $this->cleanerResultAfterWrite(Result::success());
        self::assertTrue($this->workflow->extractCleanEmbed($item, $tracks, finalize: false)->isSuccess());
        self::assertSame(3, $item->trashFileCount(), 'The copies stay while the task decides.');

        self::assertTrue($this->workflow->finalize($item, $tracks, '/media/.tmp/show.abcd1234.mkv', 1)->isFailure());

        $this->assertOnlyTheEarlierCopyIsLeft($item, $trashDir);
    }

    /**
     * An install that put the new version in place and then failed, or one that could not put the
     * original back, did not leave the video as it was, so every copy stays, the original's included.
     */
    public function testAnInstallThatFailsAfterTheVideoChangedKeepsEveryCopy(): void
    {
        $trashDir = $this->trashWithAnEarlierCopy();
        $video = $this->makeTempFile('the video as it was', 'show.mkv');
        $this->rewriter->method('rewrite')->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv'));
        $this->fileInstaller->method('installNewVersion')->willReturnCallback(static function (TaskRunFile $item) use ($video, $trashDir): Result {
            rename($video, $trashDir . '/show.mkv');
            $item->addTrashFile('original', 'show.mkv');

            return Result::fileSystemFailure('The new version could not be recorded.');
        });
        $item = $this->itemWithAnEarlierCopy($video);

        self::assertTrue($this->runPipelineThatKeepsACopy('clean', $item, $trashDir)->isFailure());

        self::assertSame(4, $item->trashFileCount(), 'The earlier copy, the track\'s two, and the original.');
        self::assertFileExists($trashDir . '/show.mkv');
        self::assertCount(4, array_diff(scandir($trashDir) ?: [], ['.', '..']));
    }

    /**
     * The record of each copy of a track names the video as it was before the change, so a run that is
     * stopped leaves records that say whether the change happened. A copy of a subtitle file the run
     * works on names no video, because it may be the only copy of what the person had.
     */
    public function testTheRecordOfATracksCopyNamesTheVideoAsItWas(): void
    {
        $this->trashWithAnEarlierCopy();
        $video = $this->makeTempFile('the video as it was', 'show.mkv');
        $stamp = FileStamp::of($video);
        self::assertNotNull($stamp);
        $this->rewriter->method('rewrite')->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv'));
        $this->cleanerResultAfterWrite(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());

        self::assertTrue($this->workflow->extractConvertCleanEmbed(new TaskRunFile($video), new SubtitleTrackCollection([$this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.3.vtt'), extension: 'vtt', id: 3)]), 'vtt', 'srt', finalize: false)->isSuccess());

        self::assertSame(['ORIGINAL', 'CONVERTED', 'CLEANED'], array_values(array_intersect(['ORIGINAL', 'CONVERTED', 'CLEANED'], array_keys($this->trash->hints))));
        foreach ($this->trash->hints as $variant => $hint) {
            self::assertEquals($stamp, $hint?->videoBefore, $variant);
        }
        self::assertSame('converted_subtitle', ($this->trash->hints['CONVERTED'] ?? null)?->role);

        $file = $this->subtitleFile(modified: true, substantive: true, name: 'show.en.srt');
        $this->fileInstaller->method('recordInPlaceEdit')->willReturn(Result::success());

        $cleaned = $this->workflow->cleanSubtitle(new TaskRunFile($file->getRealPath()), $file);

        self::assertTrue($cleaned->isSuccess(), $cleaned->getMessage());
        self::assertNull(($this->trash->hints['ORIGINAL'] ?? null)?->videoBefore);
    }

    private function trashWithAnEarlierCopy(): string
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        file_put_contents($trashDir . '/earlier.srt', 'kept by an earlier step');

        return $trashDir;
    }

    private function itemWithAnEarlierCopy(string $video = '/media/show.mkv'): TaskRunFile
    {
        $item = new TaskRunFile($video);
        $item->addTrashFile('original_subtitle', 'earlier.srt');

        return $item;
    }

    /**
     * Runs one pipeline over one track, whose copy is in the trash when the rewrite begins. The fix and
     * the trim keep no copy of their own today, so the step each is given keeps one.
     *
     * @return Result<mixed>
     */
    private function runPipelineThatKeepsACopy(string $pipeline, TaskRunFile $item, string $trashDir): Result
    {
        $keep = static function () use ($item, $trashDir): void {
            file_put_contents($trashDir . '/show.ORIGINAL.srt', 'the track');
            $item->addTrashFile('extracted_subtitle', 'show.ORIGINAL.srt', 4);
        };
        $track = $this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.4.srt'));
        $tracks = new SubtitleTrackCollection([$track]);
        if ($pipeline === 'clean' || $pipeline === 'convert') {
            $this->cleanerResultAfterWrite(Result::success());
            $this->converter->method('convertSubtitle')->willReturn(Result::success());
        }
        $this->trimmer->method('trimToDuration')->willReturnCallback(static function () use ($keep): Result {
            $keep();

            return Result::success();
        });
        return match ($pipeline) {
            'clean' => $this->workflow->extractCleanEmbed($item, $tracks),
            'convert' => $this->workflow->extractConvertCleanEmbed($item, new SubtitleTrackCollection([$this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.3.vtt'), extension: 'vtt', id: 3)]), 'vtt', 'srt'),
            'fix' => $this->workflow->extractFixEmbed($item, $tracks, null, static function () use ($keep): Result {
                $keep();

                return Result::successWithString("1\n00:00:01,000 --> 00:00:02,000\nfixed\n");
            }),
            default => $this->workflow->extractTrimEmbed($item, $tracks, 60.0),
        };
    }

    private function assertOnlyTheEarlierCopyIsLeft(TaskRunFile $item, string $trashDir): void
    {
        self::assertSame([['role' => 'original_subtitle', 'filename' => 'earlier.srt', 'track' => null, 'original_path' => null, 'track_info' => null]], $item->getItemDataValue('__trash_files'));
        self::assertSame(['earlier.srt'], array_values(array_diff(scandir($trashDir) ?: [], ['.', '..'])));
    }

    /** A rewrite that writes the MOV keeps the copies, as every other run does. */
    public function testAMovTheRewriteWritesKeepsTheCopiesInTheTrash(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorFfmpeg->method('extractSubtitles')->willReturn(Result::success());
        $this->cleanerResultAfterWrite(Result::success());
        $this->rewriter->method('rewrite')->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mov'));

        $item = new TaskRunFile('/media/show.mov');
        $run = $this->workflow->extractCleanEmbed($item, new SubtitleTrackCollection([$this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.4.srt'))]), finalize: false);

        self::assertTrue($run->isSuccess(), $run->getMessage());
        $kept = $item->getItemDataValue('__trash_files');
        self::assertIsArray($kept);
        self::assertCount(2, $kept, 'The original and the cleaned copy.');
        self::assertCount(2, array_diff(scandir($trashDir) ?: [], ['.', '..']));
    }

    /** The trim pipeline gates in the same place. */
    public function testADryRunOfTheTrimPipelineNeverRunsTheEmbedder(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->trimmer->method('trimToDuration')->willReturn(Result::success());
        $this->rewriter->expects($this->never())->method('rewrite');

        $result = $this->workflow->extractTrimEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile())]),
            120.0,
        );

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->dryRun);
        self::assertCount(1, $result->getValue()->trimmed);
    }

    /**
     * A track the trimmer reported no-op on is not a track worth re-embedding. The trim
     * pipeline books a normalization-only read as a no-op, and counting one as a trim put
     * the run back to re-muxing the video for a change the trimmer did not make.
     */
    public function testATrimmerNoOpOnTheOnlyTrackNeverReachesTheEmbedder(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->trimmer->method('trimToDuration')->willReturn(Result::noOp('No subtitles needed trimming.'));
        $this->rewriter->expects($this->never())->method('rewrite');

        $result = $this->workflow->extractTrimEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile())]),
            120.0,
        );

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->dryRun, 'nothing would change, so nothing is booked as would-change');
        self::assertSame('No subtitles were trimmed.', $result->getMessage());
    }

    // cleanSubtitle: the backup is for a rewrite that will happen

    /**
     * A dry run rewrites nothing, so it must leave no `.ORIGINAL_` backup behind. It used
     * to copy before deciding, which meant a dry run over a season deposited one backup
     * per subtitle it had just decided not to touch.
     */
    public function testCleanSubtitleWritesNoBackupOnADryRun(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(true);

        $this->cleaner->method('cleanSubtitle')->willReturn(Result::dryRunNoOp('Dry-run! Subtitle will be cleaned.'));

        $result = $this->workflow->cleanSubtitle(new TaskRunFile('/media/show.mkv'), $this->subtitleFile());

        $this->assertTrue($result->isNoOp());
        $this->assertSame([], glob($trashDir . '/*.ORIGINAL.*') ?: []);
    }

    /** A clean subtitle never creates a backup or a trash history entry. */
    public function testCleanSubtitleDoesNotBackUpAFileThatNeedsNoWrite(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);

        $this->cleaner->method('cleanSubtitle')->willReturn(Result::noOp('Subtitle is already clean.'));

        $item = new TaskRunFile('/media/show.mkv');
        $result = $this->workflow->cleanSubtitle($item, $this->subtitleFile());

        $this->assertTrue($result->isNoOp());
        $this->assertSame([], glob($trashDir . '/*.ORIGINAL.*') ?: []);
        $this->assertSame([], $item->getItemDataValue('__trash_files', []));
    }

    /**
     * A cleaner FAILURE is the one case a restore exists for: the file may have been
     * left half-written, so the backup is kept and recorded even though nothing was
     * reported as modified.
     */
    public function testCleanSubtitleKeepsTheBackupWhenTheCleanerFails(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);

        $this->cleanerResultAfterWrite(Result::commandFailure('cleaner exploded mid-write'));

        $item = new TaskRunFile('/media/show.mkv');
        $result = $this->workflow->cleanSubtitle($item, $this->subtitleFile());

        $this->assertTrue($result->isFailure());
        $this->assertCount(1, glob($trashDir . '/*.ORIGINAL.*') ?: []);

        /** @var list<array{role: string, filename: string, track: int|null}> $trashFiles */
        $trashFiles = $item->getItemDataValue('__trash_files', []);
        $this->assertCount(1, $trashFiles);
        $this->assertSame('extracted_subtitle', $trashFiles[0]['role']);
    }

    /** A run that actually rewrote the file keeps the backup and records it for restore. */
    public function testCleanSubtitleKeepsTheBackupWhenTheFileWasRewritten(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);

        $this->cleanerResultAfterWrite(Result::success());

        $item = new TaskRunFile('/media/show.mkv');
        $result = $this->workflow->cleanSubtitle($item, $this->subtitleFile(modified: true));

        $this->assertTrue($result->isSuccess());
        $this->assertCount(1, glob($trashDir . '/*.ORIGINAL.*') ?: []);

        /** @var list<array{role: string, filename: string, track: int|null}> $trashFiles */
        $trashFiles = $item->getItemDataValue('__trash_files', []);
        $roles = array_column($trashFiles, 'role');
        $this->assertContains('extracted_subtitle', $roles);
        $this->assertContains('cleaned_subtitle', $roles);
    }

    /**
     * The reconciler fails any item reported as `changed` that carries no evidence of
     * what happened to the file. A subtitle rewritten in place produces no new path and
     * no trash swap, so nothing was ever recorded - and every successful SubCleaner run
     * was filed as an error while the clean itself had worked perfectly.
     */
    public function testCleanSubtitleRecordsTheInPlaceEditWhenTheItemIsTheSubtitle(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleanerResultAfterWrite(Result::success());

        $file = $this->subtitleFile(modified: true);
        $item = new TaskRunFile($file->getRealPath());

        $recordedBackup = null;
        $this->fileInstaller->expects($this->once())
            ->method('recordInPlaceEdit')
            ->willReturnCallback(function (TaskRunFile $recorded, ?string $backupPath) use ($item, &$recordedBackup): Result {
                $this->assertSame($item, $recorded);
                $recordedBackup = $backupPath;
                return Result::success();
            });

        $this->assertTrue($this->workflow->cleanSubtitle($item, $file)->isSuccess());

        // The pre-clean copy travels with the edit. It is named `<name>.ORIGINAL.<ext>`, so
        // a restore that is not told where it is looks for the sidecar's own name and never
        // finds it.
        $backups = glob($trashDir . '/*.ORIGINAL.*') ?: [];
        $this->assertCount(1, $backups);
        $this->assertSame($backups[0], $recordedBackup);
        $this->assertFileExists((string) $recordedBackup);
    }

    /**
     * The embed pipelines call cleanSubtitle() with the VIDEO as the item and an
     * extracted track as the file. Recording there would claim the video was rewritten
     * and collide with the real install finalize() performs - recordReplacement is
     * write-once.
     */
    public function testCleanSubtitleDoesNotRecordWhenTheItemIsNotTheSubtitle(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleanerResultAfterWrite(Result::success());

        $this->fileInstaller->expects($this->never())->method('recordInPlaceEdit');

        $result = $this->workflow->cleanSubtitle(
            new TaskRunFile('/media/show.mkv'),
            $this->subtitleFile(modified: true),
        );

        $this->assertTrue($result->isSuccess());
    }

    /** Nothing was rewritten, so there is no transition to record. */
    public function testCleanSubtitleRecordsNothingWhenTheFileWasNotRewritten(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::noOp('Subtitle is already clean.'));

        $this->fileInstaller->expects($this->never())->method('recordInPlaceEdit');

        $file = $this->subtitleFile();
        $this->assertTrue($this->workflow->cleanSubtitle(new TaskRunFile($file->getRealPath()), $file)->isNoOp());
    }

    public function testAFileOfNothingButAByteOrderMarkIsRefusedAsEmpty(): void
    {
        // A 4-byte file is a BOM and no cues. Cleaning it would rewrite an empty file
        // and report a change.
        $path = $this->makeTempFile("\xEF\xBB\xBF\n");
        self::assertSame(4, filesize($path));
        $this->cleaner->expects($this->never())->method('cleanSubtitle');

        $result = $this->workflow->cleanSubtitle(new TaskRunFile('/media/show.mkv'), $this->fileAt($path));

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isFileNotFoundFailure());
    }

    /** @return iterable<string, array{string}> */
    public static function pipelines(): iterable
    {
        yield 'convert' => ['convert'];
        yield 'clean' => ['clean'];
        yield 'fix' => ['fix'];
        yield 'trim' => ['trim'];
    }

    /** An extracted track that is gone fails the video alone. It is no empty track, and the video stays. */
    #[DataProvider('pipelines')]
    public function testATrackThatCannotBeReadFailsTheVideo(string $pipeline): void
    {
        $this->rewriter->expects($this->never())->method('rewrite');
        $this->fileInstaller->expects($this->never())->method('installNewVersion');
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $gone = $this->makeTempDir() . '/gone.srt';
        $track = $this->track($this->fileAt($gone));
        $item = new TaskRunFile('/media/show.mkv');
        $tracks = new SubtitleTrackCollection([$track]);

        $result = match ($pipeline) {
            'convert' => $this->workflow->extractConvertCleanEmbed($item, $tracks, 'srt', 'srt'),
            'clean'   => $this->workflow->extractCleanEmbed($item, $tracks),
            'fix'     => $this->workflow->extractFixEmbed($item, $tracks, null, static fn(SubtitleTrack $track, string $text): Result => Result::successWithString($text)),
            default   => $this->workflow->extractTrimEmbed($item, $tracks, 10.0),
        };

        $this->assertTrue($result->isFailure());
        $this->assertStringStartsWith("The subtitle could not be read\n" . PathNormalizer::forDisplay($gone) . ': ', $result->getMessage());
    }

    /** A sidecar that refuses the write stays as it is, and no copy of it goes to the trash. */
    public function testASidecarThatRefusesTheWriteLeavesTheTrashAlone(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleanerResultAfterWrite(Result::success());
        $this->fileInstaller->expects($this->never())->method('recordInPlaceEdit');
        $file = $this->subtitleFile(modified: true);
        $before = file_get_contents($file->getRealPath());
        chmod($file->getRealPath(), 0444);
        if (is_writable($file->getRealPath())) {
            self::markTestSkipped('This account writes a read-only file.');
        }

        $item = new TaskRunFile($file->getRealPath());
        $result = $this->workflow->cleanSubtitle($item, $file);
        $after = file_get_contents($file->getRealPath());
        chmod($file->getRealPath(), 0666);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('Permission denied', $result->getMessage());
        $this->assertSame($before, $after);
        $this->assertSame([], glob($trashDir . '/*.srt') ?: []);
        $this->assertSame([], $item->getItemDataValue('__trash_files', []));
    }

    /** The subtitle is cleaned by then, so a second copy that cannot be made fails nothing and is not recorded. */
    public function testACleanedCopyThatCannotBeMadeFailsNothing(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleaner->method('cleanSubtitle')->willReturnCallback(
            static function (SubtitleFile $file, ?SubtitleCleaningOptions $options, callable $beforeWrite): Result {
                $result = self::resultAfterWrite($beforeWrite, Result::success());
                // The subtitle goes once its original is in the trash.
                unlink($file->getRealPath());

                return $result;
            },
        );
        $item = new TaskRunFile('/media/show.mkv');

        $result = $this->workflow->cleanSubtitle($item, $this->subtitleFile(modified: true));

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        /** @var list<array{role: string}> $trashFiles */
        $trashFiles = $item->getItemDataValue('__trash_files', []);
        $this->assertSame(['extracted_subtitle'], array_column($trashFiles, 'role'));
    }

    public function testOneByteMoreThanAByteOrderMarkIsCleaned(): void
    {
        // The bound is exclusive on this side; a 5-byte file has content.
        $path = $this->makeTempFile("\xEF\xBB\xBF1\n");
        self::assertSame(5, filesize($path));
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleaner->expects($this->once())->method('cleanSubtitle')->willReturn(Result::noOp('clean'));

        $this->assertTrue($this->workflow->cleanSubtitle(new TaskRunFile('/media/show.mkv'), $this->fileAt($path))->isNoOp());
    }

    public function testAFileThatOnlyPurgedLinesStillGetsACleanedCopyOnDisk(): void
    {
        // `isModified` is false. The cleaner removed whole lines rather than editing
        // any, and that is still a rewrite the user may want to undo.
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleanerResultAfterWrite(Result::success());

        $this->fileInstaller->method('recordInPlaceEdit')->willReturn(Result::success());

        $file = $this->subtitleFileWithAPurgedLine();
        $item = new TaskRunFile($file->getRealPath());

        $this->assertTrue($this->workflow->cleanSubtitle($item, $file)->isSuccess());

        // Both copies: the pristine ORIGINAL and the post-clean CLEANED one. The
        // CLEANED copy is what a user compares against to see what was taken out.
        $this->assertCount(1, glob($trashDir . '/*.ORIGINAL.*') ?: []);
        $this->assertCount(1, glob($trashDir . '/*.CLEANED.*') ?: []);

        /** @var list<array{role: string, filename: string, track: int|null}> $trashFiles */
        $trashFiles = $item->getItemDataValue('__trash_files', []);
        $this->assertContains('cleaned_subtitle', array_column($trashFiles, 'role'));
    }

    public function testAFileThatChangedInNoWayLeavesNoCopyBehindAtAll(): void
    {
        // Nothing was rewritten, so the "original" and the live file are the same
        // bytes: a restore entry pointing at it is noise in the trash view, and the
        // copy is dead weight retention has to sweep.
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::success());

        $file = $this->subtitleFile();
        $item = new TaskRunFile($file->getRealPath());

        $this->assertTrue($this->workflow->cleanSubtitle($item, $file)->isNoOp());

        $this->assertSame([], glob($trashDir . '/*.ORIGINAL.*') ?: []);
        $this->assertSame([], glob($trashDir . '/*.CLEANED.*') ?: []);
        $this->assertSame([], $item->getItemDataValue('__trash_files', []));
    }

    public function testACleanerNoOpNeedsNoTrashDirectory(): void
    {
        $this->config->method('getTrashDir')->willReturn('');
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::noOp('Subtitle is already clean.'));

        $file = $this->subtitleFile();
        $result = $this->workflow->cleanSubtitle(new TaskRunFile('/media/show.mkv'), $file);
        $this->assertTrue($result->isNoOp(), $result->getMessage());
    }

    public function testADryRunTakesNoBackupSoThereIsNothingToDiscard(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::noOp('nothing'));
        // …and no in-place edit is recorded either: a dry run rewrote nothing.
        $this->fileInstaller->expects($this->never())->method('recordInPlaceEdit');

        $file = $this->subtitleFile();
        $this->assertTrue($this->workflow->cleanSubtitle(new TaskRunFile($file->getRealPath()), $file)->isNoOp());

        $this->assertSame([], array_values(array_diff(scandir($trashDir) ?: [], ['.', '..'])));
    }

    public function testAFailedInPlaceRecordFailsTheClean(): void
    {
        // The record is the evidence the reconciler reads; a clean that could not
        // produce it must not be reported as a success.
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleanerResultAfterWrite(Result::success());
        $this->fileInstaller->method('recordInPlaceEdit')
            ->willReturn(Result::invalidArgumentFailure('Conflicting replacement'));

        $file = $this->subtitleFile(modified: true);
        $result = $this->workflow->cleanSubtitle(new TaskRunFile($file->getRealPath()), $file);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('Conflicting replacement', $result->getMessage());
    }

    public function testAFailedCleanKeepsTheBackupBecauseThatIsWhatARestoreIsFor(): void
    {
        // A cleaner that failed may have left a half-written file behind. Precisely
        // the case the pre-clean copy exists for.
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleanerResultAfterWrite(Result::runtimeFailure('cleaner exploded'));

        $file = $this->subtitleFile();
        $item = new TaskRunFile($file->getRealPath());
        $result = $this->workflow->cleanSubtitle($item, $file);

        $this->assertTrue($result->isFailure());
        $this->assertCount(1, glob($trashDir . '/*.ORIGINAL.*') ?: []);
        /** @var list<array{role: string, filename: string, track: int|null}> $trashFiles */
        $trashFiles = $item->getItemDataValue('__trash_files', []);
        $this->assertContains('extracted_subtitle', array_column($trashFiles, 'role'));
    }

    /**
     * The cleaner invokes the backup callback immediately before writing.
     *
     * @param Result<mixed> $result
     */
    private function cleanerResultAfterWrite(Result $result): void
    {
        $this->cleaner->method('cleanSubtitle')->willReturnCallback(
            static fn(SubtitleFile $file, ?SubtitleCleaningOptions $options, callable $beforeWrite): Result
                => self::resultAfterWrite($beforeWrite, $result),
        );
    }

    /**
     * @param callable(): Result<mixed> $beforeWrite
     * @param Result<mixed> $result
     * @return Result<mixed>
     */
    private static function resultAfterWrite(callable $beforeWrite, Result $result): Result
    {
        $ready = $beforeWrite();

        return $ready->isFailureOrNoOp() ? $ready : $result;
    }

    // Planned tracks

    /** A plan names its tracks by stream order, so a planned Spanish track is cleaned and an unplanned English one is not. */
    public function testAPlanReplacesTheLanguageListOfTheCleanPipeline(): void
    {
        $spanish = $this->track($this->subtitleFile(name: 'show.3.srt'), id: 3, language: 'spa');
        $english = $this->track($this->subtitleFile(name: 'show.4.srt'), id: 4);
        $this->extractorMkv->expects($this->once())->method('extractSubtitles')
            ->with($this->anything(), $this->callback(static fn(SubtitleTrackCollection $tracks): bool => $tracks->toArray() === [$spanish]))
            ->willReturn(Result::commandFailure('stop here'));

        $result = $this->workflow->extractCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$spanish, $english]),
            planned: new PlannedTracks([3 => []]),
        );

        self::assertTrue($result->isFailure());
    }

    public function testAPlanNamingNoTrackOfTheVideoCleansNothing(): void
    {
        $this->extractorMkv->expects($this->never())->method('extractSubtitles');

        $result = $this->workflow->extractCleanEmbed(new TaskRunFile('/media/show.mkv'), $this->oneTrack(), planned: new PlannedTracks([9 => []]));

        self::assertTrue($result->isSuccess());
        self::assertSame('Skipping. No planned SRT|ASS|SSA subtitles to clean.', $result->getMessage());
        self::assertFalse($result->getValue()->hasChanges());
    }

    /** Each planned track reaches the cleaner with its own Keep and Remove choices, and the outcome names the tracks cleaned. */
    public function testTheCleanPipelineHandsEachPlannedTrackItsLineChoices(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $received = [];
        $this->cleaner->method('cleanSubtitle')->willReturnCallback(
            static function (SubtitleFile $file, ?SubtitleCleaningOptions $options, callable $beforeWrite, array $choices) use (&$received): Result {
                $received[] = $choices;

                return self::resultAfterWrite($beforeWrite, Result::success());
            },
        );
        $this->rewriter->method('rewrite')->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv'));

        $result = $this->workflow->extractCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([
                $this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.3.srt'), id: 3, title: 'Signs', language: 'jpn'),
                $this->track($this->subtitleFile(modified: true, substantive: true, name: 'show.4.srt'), id: 4),
            ]),
            planned: new PlannedTracks([3 => ['1000:abc' => 'keep'], 4 => []]),
            finalize: false,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['1000:abc' => 'keep'], []], $received);
        $outcome = $result->getValue();
        self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
        self::assertEquals(
            [new SubtitleTrackSummary(3, 'jpn', 'srt', 'Signs'), new SubtitleTrackSummary(4, 'eng', 'srt')],
            $outcome->cleaned,
        );
        self::assertSame([], $outcome->converted);
        self::assertSame('/media/.tmp/show.abcd1234.mkv', $outcome->embeddedFile);
    }

    public function testAPlanReplacesTheLanguageListOfTheConvertPipeline(): void
    {
        $planned = $this->track($this->subtitleFile(name: 'show.3.vtt'), extension: 'vtt', id: 3, language: 'fre');
        $unplanned = $this->track($this->subtitleFile(name: 'show.5.vtt'), extension: 'vtt', id: 5);
        $this->extractorMkv->expects($this->once())->method('extractSubtitles')
            ->with($this->anything(), $this->callback(static fn(SubtitleTrackCollection $tracks): bool => $tracks->toArray() === [$planned]))
            ->willReturn(Result::commandFailure('stop here'));

        $result = $this->workflow->extractConvertCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$planned, $unplanned]),
            'vtt',
            'srt',
            planned: new PlannedTracks([3 => []]),
        );

        self::assertTrue($result->isFailure());
    }

    // The fix pipeline

    /** Only SRT tracks are fixed, a fixed track's text is written back, and only changed tracks are rewritten. */
    public function testTheFixPipelineWritesTheFixedTextAndRewritesOnlyTheChangedTracks(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $fixedFile = $this->subtitleFile(name: 'show.3.srt');
        $keptFile = $this->subtitleFile(name: 'show.4.srt');
        $fixed = $this->track($fixedFile, id: 3, uid: '33');
        $kept = $this->track($keptFile, id: 4, uid: '44', language: 'spa');
        $ass = $this->track($this->subtitleFile(name: 'show.5.ass'), extension: 'ass', id: 5);
        $this->extractorMkv->expects($this->once())->method('extractSubtitles')
            ->with($this->anything(), $this->callback(static fn(SubtitleTrackCollection $tracks): bool => $tracks->toArray() === [$fixed, $kept]))
            ->willReturn(Result::success());
        $received = null;
        $this->rewriter->expects($this->once())->method('rewrite')
            ->willReturnCallback(static function (TaskRunFile $item, array $rewrites) use (&$received): Result {
                $received = $rewrites;

                return Result::successWithString('/media/.tmp/show.abcd1234.mkv');
            });

        $seen = [];
        $result = $this->workflow->extractFixEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$fixed, $kept, $ass]),
            null,
            static function (SubtitleTrack $track, string $text) use (&$seen): Result {
                $seen[$track->getId()] = $text;

                return $track->getId() === 3 ? Result::successWithString("1\n00:00:01,000 --> 00:00:02,500\nhello\n") : Result::noOp('Nothing to fix.');
            },
            finalize: false,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([3, 4], array_keys($seen));
        self::assertStringContainsString('hello', $seen[3], 'the fix is handed the extracted text');
        self::assertSame("1\n00:00:01,000 --> 00:00:02,500\nhello\n", file_get_contents($fixedFile->getRealPath()));
        self::assertEquals([TrackRewrite::atStreamIndex(3, '33')->withContent($fixedFile->getRealPath())], $received);

        $outcome = $result->getValue();
        self::assertInstanceOf(EmbeddedFixOutcome::class, $outcome);
        self::assertFalse($outcome->isDryRun());
        self::assertEquals([new SubtitleTrackSummary(3, 'eng', 'srt')], $outcome->fixed);
        self::assertEquals([['track' => new SubtitleTrackSummary(4, 'spa', 'srt'), 'reason' => 'Nothing to fix.']], $outcome->unchanged);
    }

    /**
     * A track mkvextract writes with no cue, as an empty English track of a real MKV is, is left
     * with a reason and never handed to the fix, whose clean would report it as an error.
     */
    public function testAnEmptyTrackIsLeftWithAReasonAndNeverReachesTheFix(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $bomOnly = $this->track($this->fileAt($this->makeTempFile("\xEF\xBB\xBF\r\n", 'show.2.srt')), id: 2, uid: '22');
        $noCue = $this->track($this->fileAt($this->makeTempFile("\xEF\xBB\xBF\r\n\r\n\r\n   \r\n", 'show.3.srt')), id: 3, uid: '33');
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->rewriter->expects($this->never())->method('rewrite');

        $handed = [];
        $result = $this->workflow->extractFixEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$bomOnly, $noCue]),
            null,
            static function (SubtitleTrack $track) use (&$handed): Result {
                $handed[] = $track->getId();

                return Result::invalidArgumentFailure('Empty subtitle file');
            },
            finalize: false,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $handed);
        $outcome = $result->getValue();
        self::assertInstanceOf(EmbeddedFixOutcome::class, $outcome);
        self::assertSame([], $outcome->fixed);
        self::assertEquals([
            ['track' => new SubtitleTrackSummary(2, 'eng', 'srt'), 'reason' => SubtitlesWorkflow::TRACK_IS_EMPTY],
            ['track' => new SubtitleTrackSummary(3, 'eng', 'srt'), 'reason' => SubtitlesWorkflow::TRACK_IS_EMPTY],
        ], $outcome->unchanged);
    }

    /**
     * A track the video says holds subtitle frames, from which Tabularr read no cue, was not read,
     * so the video fails with a sentence that says so, and it is never listed as an empty track.
     * A track that says it holds none, or says nothing, is empty and is left with its reason.
     */
    public function testATrackThatHoldsFramesButGaveNoCueIsAReadFailureAndNotAnEmptyTrack(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $unread = $this->track($this->fileAt($this->makeTempFile('', 'show.2.srt')), id: 2, uid: '22', frames: '14');
        $empty = $this->track($this->fileAt($this->makeTempFile('', 'show.3.srt')), id: 3, uid: '33', frames: '0');
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->rewriter->expects($this->never())->method('rewrite');

        $handed = [];
        $result = $this->workflow->extractFixEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$empty, $unread]),
            null,
            static function (SubtitleTrack $track, string $path) use (&$handed): Result {
                $handed[] = $track->getId();

                return Result::successWithString($path);
            },
            finalize: false,
        );

        self::assertTrue($result->isFailure(), 'A track that holds frames and gave no cue is a failure.');
        self::assertStringContainsString('Track 2', $result->getMessage());
        self::assertStringContainsString('14 subtitle frames', $result->getMessage());
        self::assertSame([], $handed);
    }

    /**
     * A pipeline that retimes records the tracks it changed on the file, the same with a plan
     * from Edit Subtitles as without one, so the carry of each track's check knows which old
     * timing no longer holds.
     */
    public function testARetimingPipelineRecordsTheTracksItChangedWithOrWithoutAPlan(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->rewriter->method('rewrite')->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv'));
        $changed = $this->track($this->subtitleFile(name: 'show.3.srt'), id: 3, uid: '33');
        $kept = $this->track($this->subtitleFile(name: 'show.4.srt'), id: 4);
        $fix = static fn(SubtitleTrack $track, string $text): Result => $track->getId() === 3 ? Result::successWithString("1\n00:00:02,000 --> 00:00:03,000\nlater\n") : Result::noOp('Nothing to fix.');

        $free = new TaskRunFile('/media/show.mkv');
        $plan = new TaskRunFile('/media/show.mkv');
        $notRetiming = new TaskRunFile('/media/show.mkv');
        $results = [
            $this->workflow->extractFixEmbed($free, new SubtitleTrackCollection([$changed, $kept]), null, $fix, finalize: false, retimes: true),
            $this->workflow->extractFixEmbed($plan, new SubtitleTrackCollection([$changed, $kept]), new PlannedTracks([3 => [], 4 => []]), $fix, finalize: false, retimes: true),
            $this->workflow->extractFixEmbed($notRetiming, new SubtitleTrackCollection([$changed, $kept]), null, $fix, finalize: false),
        ];

        self::assertSame([true, true, true], array_map(static fn(Result $result): bool => $result->isSuccess(), $results));

        self::assertSame(['uid:33'], EmbeddedTrackFacts::of($free)->retimed);
        self::assertSame(['uid:33'], EmbeddedTrackFacts::of($plan)->retimed);
        self::assertSame([], EmbeddedTrackFacts::of($notRetiming)->retimed);
    }

    public function testADryRunOfARetimingPipelineRecordsNoTrack(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $file = new TaskRunFile('/media/show.mkv');

        $result = $this->workflow->extractFixEmbed(
            $file,
            new SubtitleTrackCollection([$this->track($this->subtitleFile(name: 'show.3.srt'), id: 3, uid: '33')]),
            null,
            static fn(): Result => Result::successWithString("1\n00:00:02,000 --> 00:00:03,000\nlater\n"),
            retimes: true,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], EmbeddedTrackFacts::of($file)->retimed);
    }

    public function testAPlanNarrowsTheFixPipelineToItsTracks(): void
    {
        $planned = $this->track($this->subtitleFile(name: 'show.4.srt'), id: 4);
        $this->extractorMkv->expects($this->once())->method('extractSubtitles')
            ->with($this->anything(), $this->callback(static fn(SubtitleTrackCollection $tracks): bool => $tracks->toArray() === [$planned]))
            ->willReturn(Result::commandFailure('stop here'));

        $result = $this->workflow->extractFixEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile(name: 'show.3.srt'), id: 3), $planned]),
            new PlannedTracks([4 => []]),
            static fn(SubtitleTrack $track, string $text): Result => Result::successWithString($text),
        );

        self::assertTrue($result->isFailure());
    }

    /** A dry run runs every fix and says what would change, and writes no track and no video. */
    public function testADryRunOfTheFixPipelineWritesNothing(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->rewriter->expects($this->never())->method('rewrite');
        $file = $this->subtitleFile(name: 'show.4.srt');
        $before = file_get_contents($file->getRealPath());

        $result = $this->workflow->extractFixEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($file)]),
            null,
            static fn(SubtitleTrack $track, string $text): Result => Result::successWithString('fixed'),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->isDryRun());
        self::assertCount(1, $result->getValue()->fixed);
        self::assertSame($before, file_get_contents($file->getRealPath()));
        self::assertStringContainsString('1 of 1 tracks', $result->getMessage());
    }

    public function testAFixThatChangesNoTrackRewritesNothing(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->rewriter->expects($this->never())->method('rewrite');

        $result = $this->workflow->extractFixEmbed(
            new TaskRunFile('/media/show.mkv'),
            $this->oneTrack(),
            null,
            static fn(SubtitleTrack $track, string $text): Result => Result::noOp('The fix would leave an empty subtitle.'),
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue()->fixed);
        self::assertFalse($result->getValue()->isDryRun());
        self::assertSame('Skipping. Nothing to fix in 1 track.', $result->getMessage());
        self::assertEquals([['track' => new SubtitleTrackSummary(4, 'eng', 'srt'), 'reason' => 'The fix would leave an empty subtitle.']], $result->getValue()->unchanged);
    }

    public function testAFailedFixStopsTheVideo(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->rewriter->expects($this->never())->method('rewrite');

        $result = $this->workflow->extractFixEmbed(
            new TaskRunFile('/media/show.mkv'),
            $this->oneTrack(),
            null,
            static fn(SubtitleTrack $track, string $text): Result => Result::commandFailure('parser exploded'),
        );

        self::assertTrue($result->isFailure());
        self::assertSame("Could not fix the subtitle track\nTrack 4", $result->getMessage());
        self::assertSame('parser exploded', $result->getCause()?->getMessage());
    }

    public function testAVideoWithNoSrtTrackHasNothingToFix(): void
    {
        $this->extractorMkv->expects($this->never())->method('extractSubtitles');

        $result = $this->workflow->extractFixEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile(), extension: 'ass')]),
            null,
            static fn(SubtitleTrack $track, string $text): Result => Result::successWithString($text),
        );

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue()->fixed);
        self::assertFalse($result->getValue()->isDryRun());
        self::assertSame('Skipping. No SRT subtitle track to fix.', $result->getMessage());
        self::assertSame([], $result->getValue()->unchanged);
    }

    public function testARewriteThatLeavesTheVideoCarriesTheFixedTracksAsUnchanged(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->rewriter->method('rewrite')->willReturn(Result::noOp('unchanged container'));

        $result = $this->workflow->extractFixEmbed(
            new TaskRunFile('/media/show.mkv'),
            $this->oneTrack(),
            null,
            static fn(SubtitleTrack $track, string $text): Result => Result::successWithString('fixed'),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue()->fixed);
        self::assertFalse($result->getValue()->isDryRun());
        self::assertEquals([['track' => new SubtitleTrackSummary(4, 'eng', 'srt'), 'reason' => 'The fixed track is the same as in the video']], $result->getValue()->unchanged);
    }

    // Helpers

    /**
     * A file the cleaner REMOVED lines from without editing any that remain: it reports
     * `isModified() === false`, and only the purge list says anything happened.
     */
    private function subtitleFileWithAPurgedLine(): SubtitleFile
    {
        $cleanerData = new SubtitleCleanerFileData();
        $cleanerData->addPurgeBlock(new SubtitleLine(new SubtitleCleanerLineData()));

        $realFile = $this->makeTempFile("1\n00:00:01,000 --> 00:00:02,000\nhello\n");

        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);
        $file->method('getRealPath')->willReturn($realFile);
        $file->method('getExtension')->willReturn('srt');
        $file->method('getBaseName')->willReturn('show.en.srt');
        $file->method('isModified')->willReturn(false);
        $file->method('getCleanerData')->willReturn($cleanerData);

        return $file;
    }

    /** A SubtitleFile double pointed at an existing path, with no cleaner findings. */
    private function fileAt(string $path): SubtitleFile
    {
        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);
        $file->method('getRealPath')->willReturn($path);
        $file->method('getExtension')->willReturn('srt');
        $file->method('getBaseName')->willReturn(basename($path));
        $file->method('isModified')->willReturn(false);
        $file->method('getCleanerData')->willReturn(new SubtitleCleanerFileData());

        return $file;
    }

    /**
     * A real, non-empty .srt on disk that passes cleanSubtitle()'s input guards.
     *
     * `$modified` is what the cleaner would have set on the file had it rewritten it.
     * The workflow reads it back to decide whether anything actually changed.
     */
    private function subtitleFile(bool $modified = false, bool $substantive = false, string $name = 'subwf.tmp'): SubtitleFile
    {
        $realFile = $this->makeTempFile("1
00:00:01,000 --> 00:00:02,000
hello
", $name);

        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);
        // A conversion writes the track under its new ending, which the file then goes by, so the copies
        // before and after it have names of their own, as in a real run.
        $file->method('getRealPath')->willReturnCallback(static function () use (&$realFile): string {
            return $realFile;
        });
        $file->method('updateFilePath')->willReturnCallback(static function (string $path) use (&$realFile): void {
            if (!is_file($path)) {
                copy($realFile, $path);
            }
            $realFile = $path;
        });
        $file->method('getExtension')->willReturn('srt');
        $file->method('getBaseName')->willReturn('show.en.srt');
        $file->method('isModified')->willReturn($modified);
        $file->method('hasSubstantiveChange')->willReturn($substantive);
        $file->method('getCleanerData')->willReturn(new SubtitleCleanerFileData());

        return $file;
    }

    /**
     * An english track, SRT unless told otherwise, pointed at the given extracted file, whose
     * frame count is the one mkvmerge reports, or -1 when the video names none.
     */
    private function track(
        SubtitleFile $file,
        string $extension = 'srt',
        int $id = 4,
        string $title = '',
        string $uid = '',
        string $language = 'eng',
        string $frames = '-1',
    ): SubtitleTrack {
        /** @var SubtitleTrack&MockObject $track */
        $track = self::createStub(SubtitleTrack::class);
        $track->method('getSubtitleFile')->willReturn($file);
        $track->method('getExtension')->willReturn($extension);
        $track->method('getLanguage')->willReturn($language);
        $track->method('getLanguageTag')->willReturn($language);
        $track->method('getId')->willReturn($id);
        $track->method('getStreamOrder')->willReturn($id);
        $track->method('getTitle')->willReturn($title);
        $track->method('getUid')->willReturn($uid);
        $track->method('getNumberOfFrames')->willReturn($frames);

        return $track;
    }

    /** One English SRT track, a candidate for every pipeline's defaults. */
    private function oneTrack(): SubtitleTrackCollection
    {
        return new SubtitleTrackCollection([$this->track($this->subtitleFile())]);
    }

    /** A throwaway directory to stand in for the app's trash dir. */
    private function makeTempDir(): string
    {
        $dir = $this->createTemporaryDirectory('subwf_trash');
        $this->tempDirs[] = $dir;

        return $dir;
    }


    private function makeTempFile(string $contents, string $name = 'subwf.tmp'): string
    {
        $path = $this->createTemporaryFile('subwf', $name);
        file_put_contents($path, $contents);
        return $path;
    }

    /**
     * A workflow whose trash disk has room for the first `$roomyChecks` free space questions and
     * 10 bytes free after them, as a disk that another program fills while the run goes on.
     */
    private function workflowWithRoomFor(int $roomyChecks): SubtitlesWorkflow
    {
        $asked = 0;
        $transfer = FileTransferFactory::sameDeviceWithRoom(static function () use (&$asked, $roomyChecks): float {
            return ++$asked <= $roomyChecks ? 1e12 : 10.0;
        });

        return new SubtitlesWorkflow(
            $this->runOptions,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::createStub(SubtitleHelper::class),
            $this->extractorMkv,
            $this->extractorFfmpeg,
            $this->rewriter,
            self::createStub(AssSubtitleAnalyzer::class),
            $this->converter,
            $this->cleaner,
            $this->trimmer,
            $this->fileInstaller,
            new FlatTrashPathProvider(fn(): string => $this->config->getTrashDir(), $transfer),
            $transfer,
            new LanguageMatcher(new LanguageUtils()),
            $this->unlinkedFileGuard(),
        );
    }

    /**
     * The copy of an extracted track kept in the trash before it is converted asks for its room,
     * and a trash disk without it stops the conversion before anything is written.
     */
    public function testAFullTrashDiskRefusesTheExtractedCopyAndConvertsNothing(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->cleaner->method('languageSkipResult')->willReturn(Result::noOp('not cleaned'));
        $this->rewriter->expects($this->never())->method('rewrite');

        $item = new TaskRunFile('/media/show.mkv');
        $run = $this->workflowWithRoomFor(0)->extractConvertCleanEmbed(
            $item,
            new SubtitleTrackCollection([$this->track($this->subtitleFile(name: 'show.3.vtt'), extension: 'vtt', id: 3)]),
            'vtt',
            'srt',
            finalize: false,
        );

        self::assertTrue($run->isFailure());
        self::assertStringContainsString('the copy of a subtitle track of /media/show.mkv that Tabularr keeps in the trash', $run->getMessage() . ' ' . ($run->getCause()?->getMessage() ?? ''));
        self::assertSame([], array_values(array_diff(scandir($trashDir) ?: [], ['.', '..'])));
        self::assertNull($item->getItemDataValue('__trash_files'));
    }

    /** The copy of a converted track is a courtesy, so a trash disk that filled leaves it out and the run goes on. */
    public function testAFullTrashDiskLeavesTheConvertedCopyOut(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->cleaner->method('languageSkipResult')->willReturn(Result::noOp('not cleaned'));
        $this->rewriter->method('rewrite')->willReturn(Result::successWithString('/media/.tmp/show.abcd1234.mkv'));

        $item = new TaskRunFile('/media/show.mkv');
        $run = $this->workflowWithRoomFor(1)->extractConvertCleanEmbed(
            $item,
            new SubtitleTrackCollection([$this->track($this->subtitleFile(name: 'show.3.vtt'), extension: 'vtt', id: 3)]),
            'vtt',
            'srt',
            finalize: false,
        );

        self::assertTrue($run->isSuccess(), $run->getMessage());
        /** @var list<array{role: string}> $recorded */
        $recorded = $item->getItemDataValue('__trash_files') ?? [];
        self::assertSame(['extracted_subtitle'], array_column($recorded, 'role'));
        self::assertCount(1, array_diff(scandir($trashDir) ?: [], ['.', '..']));
    }

    /** The copy of a cleaned subtitle is a courtesy too, and the clean stands without it. */
    public function testAFullTrashDiskLeavesTheCleanedCopyOut(): void
    {
        $trashDir = $this->makeTempDir();
        $this->config->method('getTrashDir')->willReturn($trashDir);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->cleanerResultAfterWrite(Result::success());

        $item = new TaskRunFile('/media/show.mkv');
        $result = $this->workflowWithRoomFor(1)->cleanSubtitle($item, $this->subtitleFile(modified: true));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, glob($trashDir . '/*.ORIGINAL.*') ?: []);
        self::assertSame([], glob($trashDir . '/*.CLEANED.*') ?: []);
        /** @var list<array{role: string}> $recorded */
        $recorded = $item->getItemDataValue('__trash_files', []);
        self::assertNotContains('cleaned_subtitle', array_column($recorded, 'role'));
    }

    /**
     * A workflow whose ASS analysis finds every track as $styling, styled by default, or whose
     * parser reads no script at all when $parsed is a failure.
     *
     * @param Result<array<string, mixed>>|null $parsed
     */
    private function workflowRefusingStyledAss(AssStyling $styling = AssStyling::NonDefaultStyles, ?Result $parsed = null): SubtitlesWorkflow
    {
        $helper = self::createStub(SubtitleHelper::class);
        $helper->method('parseAssSubtitle')->willReturn($parsed ?? Result::successWithArray(['Events' => []]));
        $analyzer = self::createStub(AssSubtitleAnalyzer::class);
        $analyzer->method('styling')->willReturn(Result::successWithObject($styling));
        $analyzer->method('warnUnconvertible')->willReturn(true);

        return new SubtitlesWorkflow(
            $this->runOptions,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $helper,
            $this->extractorMkv,
            $this->extractorFfmpeg,
            $this->rewriter,
            $analyzer,
            $this->converter,
            $this->cleaner,
            $this->trimmer,
            $this->fileInstaller,
            new FlatTrashPathProvider(fn(): string => $this->config->getTrashDir()),
            FileTransferFactory::sameDevice(),
            new LanguageMatcher(new LanguageUtils()),
            $this->unlinkedFileGuard(),
        );
    }

    public function testTheConvertPipelineConvertsWithoutCleaningWhenCleaningIsOff(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->cleaner->expects($this->never())->method('cleanSubtitle');

        $run = $this->workflow->extractConvertCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([
                $this->track($this->subtitleFile(name: 'show.3.vtt'), extension: 'vtt', id: 3),
                $this->track($this->subtitleFile(substantive: true, name: 'show.4.srt')),
            ]),
            'vtt',
            'srt',
            clean: false,
        );

        self::assertTrue($run->isSuccess(), $run->getMessage());
        $outcome = $run->getValue();
        self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
        self::assertEquals([new SubtitleTrackSummary(3, 'eng', 'vtt')], $outcome->converted);
        self::assertSame([], $outcome->cleaned, 'the SRT track is not touched');
    }

    public function testAStyledAssTrackIsSkippedUnlessTheRunConvertsStyledTracks(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::noOp('already clean'));
        $workflow = $this->workflowRefusingStyledAss();
        $tracks = fn(): SubtitleTrackCollection => new SubtitleTrackCollection([
            $this->track($this->subtitleFile(name: 'show.3.ass'), extension: 'ass', id: 3),
        ]);

        $skipped = $workflow->extractConvertCleanEmbed(new TaskRunFile('/media/show.mkv'), $tracks(), 'ass', 'srt');
        self::assertSame([TrackLeftReason::Styled], $this->leftReasons($skipped), 'a styled track is not eligible by default');

        $converted = $workflow->extractConvertCleanEmbed(new TaskRunFile('/media/show.mkv'), $tracks(), 'ass', 'srt', convertStyledAss: true);
        self::assertTrue($converted->isSuccess(), $converted->getMessage());
        $outcome = $converted->getValue();
        self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
        self::assertCount(1, $outcome->converted);
    }

    /**
     * A script the ASS parser cannot read still goes to ffmpeg's conversion when the run
     * converts styled tracks, because the styling decides nothing then. Without it, the
     * unread styling fails the video as before.
     */
    public function testAnUnreadableAssScriptIsConvertedWhenTheRunConvertsStyledTracks(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->cleaner->method('cleanSubtitle')->willReturn(Result::noOp('already clean'));
        $workflow = $this->workflowRefusingStyledAss(parsed: Result::parsingFailure('Unexpected section'));
        $tracks = fn(): SubtitleTrackCollection => new SubtitleTrackCollection([
            $this->track($this->subtitleFile(name: 'show.3.ass'), extension: 'ass', id: 3),
        ]);

        $converted = $workflow->extractConvertCleanEmbed(new TaskRunFile('/media/show.mkv'), $tracks(), 'ass', 'srt', convertStyledAss: true);
        self::assertTrue($converted->isSuccess(), $converted->getMessage());
        $outcome = $converted->getValue();
        self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
        self::assertCount(1, $outcome->converted);

        $refused = $workflow->extractConvertCleanEmbed(new TaskRunFile('/media/show.mkv'), $tracks(), 'ass', 'srt');
        self::assertTrue($refused->isFailure());
        self::assertSame('Unexpected section', $refused->getMessage());
    }

    /**
     * An ASS track with no dialogue line has nothing to convert. It is left as empty, not as
     * styled, whether or not the run converts styled tracks, and nothing is converted.
     */
    public function testAnAssTrackWithNoDialogueIsLeftAsEmptyNotStyled(): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $workflow = $this->workflowRefusingStyledAss(AssStyling::NoEvents);
        $tracks = fn(): SubtitleTrackCollection => new SubtitleTrackCollection([
            $this->track($this->subtitleFile(name: 'show.3.ass'), extension: 'ass', id: 3),
        ]);

        foreach ([false, true] as $convertStyled) {
            $run = $workflow->extractConvertCleanEmbed(new TaskRunFile('/media/show.mkv'), $tracks(), 'ass', 'srt', convertStyledAss: $convertStyled);
            self::assertSame([TrackLeftReason::Empty], $this->leftReasons($run));
            $outcome = $run->getValue();
            self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
            self::assertSame([], $outcome->converted, 'nothing is converted');
        }
    }

    public function testTheTrimPipelineTrimsOnlyTheFormatsAndLanguagesItIsGiven(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->trimmer->expects($this->never())->method('trimToDuration');

        $result = $this->workflow->extractTrimEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile())]),
            120.0,
            ['ass'],
            ['eng'],
        );

        self::assertTrue($result->isSuccess(), 'an SRT track is out of an ASS-only trim');
        self::assertSame([], $result->getValue()->trimmed);
    }
    /** @return iterable<string, array{string, string, bool, bool}> */
    public static function formatSteps(): iterable
    {
        yield 'MKV SRT' => ['mkv', 'srt', false, true];
        yield 'MP4 SRT' => ['mp4', 'srt', false, true];
        yield 'MKV ASS' => ['mkv', 'ass', true, true];
        yield 'MP4 VTT' => ['mp4', 'vtt', true, true];
        yield 'VTT conversion only' => ['mkv', 'vtt', true, false];
        yield 'image subtitles' => ['mkv', 'sup', false, false];
    }

    /** Input formats select subtitle steps while a dry run leaves the video untouched. */
    #[\PHPUnit\Framework\Attributes\DataProvider('formatSteps')]
    public function testTheInputFormatSelectsTheExtractionConversionAndCleaningSteps(string $container, string $format, bool $convert, bool $clean): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $converter = $this->createMock(SubtitleConverter::class);
        $helper = self::createStub(SubtitleHelper::class);
        $helper->method('parseAssSubtitle')->willReturn(Result::successWithArray(['Events' => ['Dialogue' => [['Text' => 'Hello']]]]));
        $analyzer = self::createStub(AssSubtitleAnalyzer::class);
        $analyzer->method('styling')->willReturn(Result::successWithObject(AssStyling::Plain));
        $workflow = new SubtitlesWorkflow(
            $this->runOptions,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $helper,
            $this->extractorMkv,
            $this->extractorFfmpeg,
            $this->rewriter,
            $analyzer,
            $converter,
            $this->cleaner,
            $this->trimmer,
            $this->fileInstaller,
            new FlatTrashPathProvider(fn(): string => $this->config->getTrashDir()),
            FileTransferFactory::sameDevice(),
            new LanguageMatcher(new LanguageUtils()),
            $this->unlinkedFileGuard(),
        );
        $extract = $format !== 'sup';
        $this->extractorMkv->expects($extract && $container === 'mkv' ? $this->once() : $this->never())
            ->method('extractSubtitles')->willReturn(Result::success());
        $this->extractorFfmpeg->expects($extract && $container === 'mp4' ? $this->once() : $this->never())
            ->method('extractSubtitles')->willReturn(Result::success());
        $converter->expects($convert ? $this->once() : $this->never())->method('convertSubtitle')
            ->with($this->anything(), $format, 'srt')->willReturn(Result::success());
        $this->cleaner->expects($clean ? $this->once() : $this->never())->method('cleanSubtitle')
            ->willReturn(Result::noOp('Already clean.'));
        $this->trimmer->expects($this->never())->method('trimToDuration');
        $this->rewriter->expects($this->never())->method('rewrite');
        $this->fileInstaller->expects($this->never())->method('installNewVersion');
        $tracks = new SubtitleTrackCollection([$this->track($this->subtitleFile(name: 'show.4.' . $format), extension: $format)]);
        $item = new TaskRunFile('/media/show.' . $container);
        $result = $convert
            ? $workflow->extractConvertCleanEmbed($item, $tracks, $format, 'srt', clean: $clean, convertStyledAss: true)
            : $workflow->extractCleanEmbed($item, $tracks);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($convert, $result->getValue()->hasChanges());
    }

    /**
     * The reasons an unchanged conversion gives for each track it left, after asserting
     * the workflow changed nothing.
     *
     * @param Result<mixed> $run
     * @return list<TrackLeftReason>
     */
    private function leftReasons(Result $run): array
    {
        self::assertTrue($run->isSuccess(), $run->getMessage());
        $outcome = $run->getValue();
        self::assertInstanceOf(SubtitleConversionOutcome::class, $outcome);
        self::assertFalse($outcome->hasChanges());

        return array_map(static fn(array $left): TrackLeftReason => $left['reason'], $outcome->left);
    }

    /** No track in the run's languages and formats is an unchanged outcome with nothing left. */
    public function testAVideoWithNoCandidateIsUnchangedWithNoTrackLeft(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->expects($this->never())->method('extractSubtitles');

        $run = $this->workflow->extractConvertCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile(name: 'show.3.ass'), extension: 'ass', id: 3)]),
            'vtt',
            'srt',
            clean: false,
        );

        self::assertSame([], $this->leftReasons($run));
    }
    /** A planned track keeps the cleaner's language refusal in the typed unchanged outcome. */
    public function testAPlannedTrackOutsideCleaningLanguagesKeepsItsReason(): void
    {
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->cleaner->method('languageSkipResult')->willReturn(Result::noOp('French is outside the selection'));
        $this->cleaner->expects(self::never())->method('cleanSubtitle');
        $this->rewriter->expects(self::never())->method('rewrite');
        $track = $this->track($this->subtitleFile(name: 'show_track3_[fra].srt'), id: 3, language: 'fra');

        $result = $this->workflow->extractCleanEmbed(
            new TaskRunFile('/media/show.mkv'),
            new SubtitleTrackCollection([$track]),
            options: new SubtitleCleaningOptions(languages: ['en']),
            planned: new PlannedTracks([3 => []]),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()->hasChanges());
        self::assertSame(TrackLeftReason::OutsideCleaningLanguages, $result->getValue()->left[0]['reason']);
        self::assertSame('fra', $result->getValue()->left[0]['track']->language);
    }

    /** @return iterable<string, array{string, string}> */
    public static function finalizingCalls(): iterable
    {
        foreach (['converted', 'cleaned', 'fixed', 'trimmed'] as $next) {
            foreach (['changed', 'unchanged', 'failed'] as $first) {
                yield $first . ' then ' . $next => [$first, $next];
            }
        }
    }

    /** A non-finalizing trim cannot change whether the next workflow call installs its output. */
    #[DataProvider('finalizingCalls')]
    public function testACallAfterANonFinalizingCallFinalizes(string $first, string $next): void
    {
        $this->config->method('getTrashDir')->willReturn($this->makeTempDir());
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->extractorMkv->method('extractSubtitles')->willReturn(Result::success());
        $this->rewriter->method('rewrite')->willReturn(Result::successWithString('/media/.tmp/rewritten.mkv'));
        $this->trimmer->method('trimToDuration')->willReturnOnConsecutiveCalls(
            match ($first) {
                'unchanged' => Result::noOp('Within duration'),
                'failed' => Result::commandFailure('Cannot trim'),
                default => Result::success(),
            },
            Result::success(),
        );
        $this->fileInstaller->expects(self::once())->method('installNewVersion')
            ->with(self::callback(static fn(TaskRunFile $file): bool => $file->getRealPath() === '/media/next.mkv'), '/media/.tmp/rewritten.mkv')
            ->willReturn(Result::success());
        $firstResult = $this->workflow->extractTrimEmbed(
            new TaskRunFile('/media/first.mkv'),
            new SubtitleTrackCollection([$this->track($this->subtitleFile(name: 'first.srt'))]),
            100.0,
            finalize: false,
        );
        self::assertSame($first === 'failed', $firstResult->isFailure());
        if ($firstResult->isSuccess()) {
            self::assertSame($first === 'changed', $firstResult->getValue()->trimmed !== []);
        }
        $item = new TaskRunFile('/media/next.mkv');
        $file = $this->subtitleFile(name: 'next.srt', modified: true, substantive: true);
        $tracks = new SubtitleTrackCollection([$this->track($file)]);
        $this->converter->method('convertSubtitle')->willReturn(Result::success());
        $this->cleanerResultAfterWrite(Result::success());
        $result = match ($next) {
            'converted' => $this->workflow->extractConvertCleanEmbed($item, new SubtitleTrackCollection([$this->track($file, extension: 'vtt')]), 'vtt', 'srt', clean: false),
            'cleaned' => $this->workflow->extractCleanEmbed($item, $tracks),
            'fixed' => $this->workflow->extractFixEmbed($item, $tracks, null, static fn(): Result => Result::successWithString("1\n00:00:01,000 --> 00:00:02,000\nFixed\n")),
            default => $this->workflow->extractTrimEmbed($item, $tracks, 100.0),
        };
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

}

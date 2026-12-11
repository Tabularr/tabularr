<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Extraction;

use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\WriteProbeResult;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Extraction\ExtractedTrackPathPlanner;
use App\MediaProcessing\Extraction\ExtractionPublisher;
use App\MediaProcessing\Extraction\ExtractionTrack;
use App\MediaProcessing\Extraction\VerifiedTrackExtractor;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Extraction\AbstractTrackExtractionTask;
use App\Tasks\Extraction\ExtractionPlacement;
use App\Tasks\Extraction\ExtractionPlacementService;
use App\Tasks\Extraction\ExtractionRequest;
use App\Tasks\Extraction\ExtractionRunLedger;
use App\Tasks\Extraction\TrackExtractionProcessor;
use App\Tasks\Extraction\TrackExtractionSelection;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

/** Tests extraction effects, dry runs, occupied destinations and source changes through real file moves. */
final class TrackExtractionProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The safety policies of a test that has one, set before the subject is built. */
    private ?\App\Library\TitleTags\TitleTagPolicyService $titleTagPolicies = null;

    private string $trashDir = '';
    private string $root;
    private string $source;
    private ?MediaInfoRecord $record;
    /** @var array{tracks: list<array{id: int, type: string, codec: string, properties: array{uid: string, codec_id: string, language_ietf: string}}> } */
    private array $probe;
    private int $written = 0;
    private int $failOn = 0;
    private bool $changeSource = false;
    private string $mode = '';
    private int $probes = 0;
    /** @var list<string> The folders a write probe was asked about. */
    private array $probedFolders = [];

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('extract-task');
        $this->trashDir = $this->createTemporaryDirectory('extract-task-trash');
        $this->source = $this->root . '/Movie.mkv';
        file_put_contents($this->source, 'source bytes');
        $this->record = new MediaInfoRecord(
            general: new MediaInfoGeneral(format: 'Matroska', duration: 2),
            videoTracks: [new MediaInfoVideo(streamOrder: 0, uniqueId: '100', format: 'HEVC', duration: 2, height: 2160)],
            audioTracks: [
                new MediaInfoAudio(streamOrder: 1, streamKindOrder: 0, uniqueId: '101', format: 'AAC', duration: 2, language: 'en', channels: 2),
                new MediaInfoAudio(streamOrder: 2, streamKindOrder: 1, uniqueId: '102', format: 'E-AC-3', duration: 2, language: 'ja', channels: 6),
                new MediaInfoAudio(streamOrder: 3, streamKindOrder: 2, uniqueId: '103', format: 'AAC', duration: 2, language: 'en', title: 'Commentary'),
            ],
        );
        $this->probe = ['tracks' => [
            ['id' => 0, 'type' => 'video', 'codec' => 'HEVC', 'properties' => ['uid' => '100', 'codec_id' => 'V_MPEGH/ISO/HEVC', 'language_ietf' => 'und']],
            ['id' => 1, 'type' => 'audio', 'codec' => 'AAC', 'properties' => ['uid' => '101', 'codec_id' => 'A_AAC', 'language_ietf' => 'en']],
            ['id' => 2, 'type' => 'audio', 'codec' => 'E-AC-3', 'properties' => ['uid' => '102', 'codec_id' => 'A_EAC3', 'language_ietf' => 'ja']],
            ['id' => 3, 'type' => 'audio', 'codec' => 'AAC', 'properties' => ['uid' => '103', 'codec_id' => 'A_AAC', 'language_ietf' => 'en']],
        ]];
    }

    private function processor(): TrackExtractionProcessor
    {
        $records = self::createStub(MediaInfoRepository::class);
        $records->method('findLiveMediaFileByPath')->willReturn($this->mode === 'identity' ? null : ['id' => 1, 'file_path' => $this->source, 'file_size' => 12, 'file_mtime' => 0, 'original_language' => null]);
        $records->method('findRecordByMediaFileId')->willReturnCallback(fn(): Result => $this->mode === 'record' ? Result::databaseFailure('/database/read failed') : ($this->record === null ? Result::success() : Result::successWithObject($this->record)));
        $handler = self::createStub(ResultHandler::class);
        $languages = new LanguageUtils();
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listPathStrings')->willReturn(Result::successWithArray([]));
        $guard = new LibraryPathGuard($repository, self::createStub(LoggerInterface::class), $handler);
        $placement = new ExtractionPlacementService($guard, FixedWritePolicy::readAndWrite(), $handler, $this->countingProbe());
        $metadata = self::createStub(MkvMergeProvider::class);
        $metadata->method('readFresh')->willReturnCallback(function (): Result {
            $this->probes++;
            return ($this->mode === 'probe' || ($this->mode === 'reread' && $this->probes === 2)) ? Result::commandFailure('/tool/probe failed') : Result::successWithArray($this->probe);
        });
        $extractor = self::createStub(VerifiedTrackExtractor::class);
        $extractor->method('extract')->willReturnCallback($this->writeExtraction(...));
        $extractor->method('release')->willReturnCallback(static function (string $path): void {
            if (is_file($path)) {
                unlink($path);
            }
            @rmdir(dirname($path));
        });
        $publisher = new ExtractionPublisher(FileTransferFactory::sameDevice(), $handler, \Tests\Support\Config\FixedLongNameConfig::policy(), new FlatTrashPathProvider(fn(): string => $this->trashDir));
        if ($this->mode === 'publish') {
            $publisher = self::createStub(ExtractionPublisher::class);
            $publisher->method('publish')->willReturn(Result::fileSystemFailure('/output/publish failed'));
        }
        return new TrackExtractionProcessor($records, new TrackSnapshotService(new TrackLanguageNormalizer($languages)), new TrackExtractionSelection(new LanguageMatcher($languages), $languages, new TrackRoleDetector(), new \App\Tasks\TrackSelection\TrackSelector(new \App\Tasks\TrackEdit\TrackRoleDetector(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils()), new \App\Core\Utils\LanguageUtils())), $placement, new ExtractedTrackPathPlanner(policy: \Tests\Support\Config\FixedLongNameConfig::policy($this->mode === 'plan' ? 'refuse' : 'fit_file_names'), resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class)), $metadata, $extractor, $publisher, $handler, $this->titleTagPolicies ?? TitleTagPolicyFixture::unprotected());
    }

    /**
     * @param list<ExtractionTrack> $tracks
     * @return Result<string>
     */
    private function writeExtraction(string $source, string $final, array $tracks): Result
    {
        $this->written++;
        if ($this->written === $this->failOn) {
            return Result::commandFailure('mkvmerge refused the output.');
        }
        $folder = dirname($final) . '/.tmp';
        if (!is_dir($folder)) {
            mkdir($folder);
        }
        $temp = $folder . '/' . basename($final) . '.temp';
        file_put_contents($temp, 'extracted ' . implode(',', array_map(static fn(ExtractionTrack $track): int => $track->id, $tracks)));
        if ($this->changeSource) {
            file_put_contents($source, 'replaced source bytes');
        }
        return Result::successWithString($temp);
    }

    /**
     * @param list<string> $languages
     * @param list<string> $codecs
     */
    private function request(bool $video = false, bool $hidden = true, bool $overwrite = false, array $languages = [], array $codecs = [], bool $commentary = false, string $destination = '', OutputKind $kind = OutputKind::AddUntracked): ExtractionRequest
    {
        return new ExtractionRequest($video, new ExtractionPlacement($destination, $hidden, $kind), $overwrite, true, $languages, $codecs, $commentary);
    }

    /** Both extraction tasks report every selection, write and rejection path. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(bool $video, string $mode, string $summary): void
    {
        $this->mode = $mode;
        if ($mode === 'plan') {
            $this->source = $this->root . '/' . str_repeat('M', 248) . '.mkv';
            file_put_contents($this->source, 'source bytes');
        }
        if ($mode === 'missing') {
            $this->record = null;
        }
        if ($mode === 'snapshot') {
            $this->record = new MediaInfoRecord();
        }
        if ($mode === 'empty') {
            self::assertNotNull($this->record);
            $this->record = $video
                ? new MediaInfoRecord(audioTracks: $this->record->audioTracks)
                : new MediaInfoRecord(videoTracks: $this->record->videoTracks);
        }
        if ($mode === 'confirm') {
            $this->probe['tracks'][$video ? 0 : 1]['properties']['uid'] = 'changed';
        }
        $paths = $video ? [$this->root . '/.Movie.video.mkv'] : [$this->root . '/.Movie.en.mka', $this->root . '/.Movie.ja.mka'];
        if (in_array($mode, ['existing', 'partial'], true)) {
            foreach ($mode === 'partial' ? array_slice($paths, 0, 1) : $paths as $path) {
                file_put_contents($path, 'previous output');
            }
        }
        $ledger = new ExtractionRunLedger();
        if ($mode === 'taken') {
            foreach ($paths as $path) {
                self::assertTrue($ledger->claim($path, '/other/source.mkv'));
            }
        }
        $this->failOn = $mode === 'write' ? 1 : 0;
        $this->changeSource = $mode === 'changed-source';
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(
            video: $video,
            destination: $mode === 'folder' ? $this->root . '/missing' : '',
        ), $ledger, $mode === 'dry', AbstractTrackExtractionTask::extractionSkip(...));
        if (in_array($mode, ['record', 'probe', 'folder', 'write', 'reread', 'changed-source', 'publish', 'plan'], true)) {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString($this->root, $report->summary);
            if ($mode !== 'changed-source') {
                self::assertNotEmpty($report->details);
            }
            self::assertDirectoryDoesNotExist($this->root . '/.tmp');
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        $skip = in_array($mode, ['identity', 'missing', 'snapshot', 'confirm', 'existing', 'taken'], true);
        self::assertSame(
            [$skip, !$skip, in_array($mode, ['changed', 'partial'], true), $mode === 'dry', false],
            [$outcome->isSkipped(), $outcome->isEvaluated(), $outcome->changed, $outcome->wouldChange, $outcome->matched],
        );
        self::assertSame($summary, $outcome->report?->summary);
        if ($skip) {
            $silent = in_array($mode, ['existing', 'taken'], true);
            self::assertSame(match ($mode) {
                'existing', 'taken' => '',
                'confirm' => TrackExtractionSelection::RESCAN_MESSAGE,
                'snapshot' => 'MediaInfo contains no streams.',
                default => $summary,
            }, $result->getMessage());
            self::assertSame($silent ? \App\Core\Models\LogLevel::Info : \App\Core\Models\LogLevel::Verbose, $result->getLogLevel());
            self::assertNull($result->getCategory());
        }
        $expectedTags = match ($mode) {
            'existing', 'taken' => [['Kept', \App\Tasks\Batch\Results\FileReportTagTone::Kept]],
            'changed' => [['Outputs', \App\Tasks\Batch\Results\FileReportTagTone::Added]],
            'dry' => [['Would extract', \App\Tasks\Batch\Results\FileReportTagTone::Added]],
            'partial' => [['Outputs', \App\Tasks\Batch\Results\FileReportTagTone::Added], ['Kept', \App\Tasks\Batch\Results\FileReportTagTone::Kept]],
            default => [],
        };
        self::assertSame($expectedTags, array_map(static fn($detail): array => [$detail->label, $detail->tone], array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === \App\Tasks\Batch\Results\FileReportDetail::TAGS))));
        if (!$video && in_array($mode, ['existing', 'taken', 'changed', 'dry', 'partial'], true)) {
            $decisions = array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === \App\Tasks\Batch\Results\FileReportDetail::TEXT));
            self::assertCount(3, $decisions);
            self::assertStringStartsWith('Tabularr picked audio 1 (English, AAC), because', $decisions[0]->text);
        }
        self::assertSame($mode === 'changed' ? count($paths) : ($mode === 'partial' ? 1 : 0), count($outcome->outputs));
    }

    /** @return iterable<string, array{bool, string, string}> */
    public static function reportCases(): iterable
    {
        foreach ([false, true] as $video) {
            foreach ([
                'identity' => 'No MediaInfo. Run a scan first', 'plan' => 'Could not plan the extraction paths',
                'missing' => 'No MediaInfo. Run a scan first', 'snapshot' => 'MediaInfo contains no streams',
                'empty' => $video ? 'The file has no video track' : 'The file has no audio track',
                'record' => 'Could not read the MediaInfo', 'probe' => 'Could not read the source tracks',
                'confirm' => rtrim(TrackExtractionSelection::RESCAN_MESSAGE, '.'),
                'folder' => 'Could not write to the extraction folder', 'existing' => 'Already extracted',
                'taken' => TrackExtractionProcessor::TAKEN_IN_RUN,
                'dry' => $video ? 'Would extract video' : 'Would extract 2 audio tracks',
                'changed' => $video ? 'Extracted video' : 'Extracted 2 audio tracks',
                'write' => 'Could not extract the tracks', 'reread' => 'Could not reread the source tracks',
                'changed-source' => 'The source changed during extraction. Rescan the file, then run the task again',
                'publish' => 'Could not publish the extracted tracks',
            ] as $mode => $summary) {
                yield ($video ? 'video ' : 'audio ') . $mode => [$video, $mode, $summary];
            }
        }
        yield 'audio partial' => [false, 'partial', 'Extracted 1 audio track'];
    }

    /** A locked file reads as no container, which is no reason to ask for a rescan. */
    public function testASourceMkvmergeDoesNotRecognizeFailsWithTheReason(): void
    {
        $this->probe = ['container' => ['recognized' => false, 'supported' => false], 'errors' => [], 'tracks' => []];

        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith("Could not read the source tracks\nmkvmerge does not recognize the file", $result->getMessage());
    }


    public function testAudioFiltersLanguageAndCodecAndDeclaresWrittenOutputs(): void
    {
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(languages: ['eng'], codecs: ['aac']), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
        self::assertSame([$this->root . '/.Movie.en.mka'], array_column($result->getValue()->outputs, 'path'));
        self::assertSame(OutputKind::AddUntracked, $result->getValue()->outputs[0]->kind);
        self::assertSame('extracted 1', file_get_contents($this->root . '/.Movie.en.mka'));
        self::assertSame('source bytes', file_get_contents($this->source));
        self::assertDirectoryDoesNotExist($this->root . '/.tmp');
    }

    /**
     * The note of each audio track says in plain words whether Tabularr picked it and why: by its
     * language and codec, or by the commentary it is.
     */
    public function testEachAudioTrackSaysInPlainWordsWhyTabularrPickedItOrNot(): void
    {
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(languages: ['eng'], codecs: ['aac']), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $report = $result->getValue()->report;
        self::assertNotNull($report);
        $notes = array_values(array_map(static fn($detail): string => $detail->text, array_filter($report->details, static fn($detail): bool => $detail->kind === \App\Tasks\Batch\Results\FileReportDetail::TEXT)));

        self::assertSame([
            'Tabularr picked audio 1 (English, AAC), because its language, English, is in Track Languages to Extract and its codec, AAC, is in Audio Codecs to Extract.',
            'Tabularr did not pick audio 2 (Japanese, EAC3), because its language, Japanese, is not in Track Languages to Extract.',
            'Tabularr did not pick audio 3 (English, AAC), because it is a commentary track, and Extract Commentary Tracks is off.',
        ], $notes);
    }

    public function testBlankFiltersExtractAllOrdinaryAudioAndSecondRunSkipsExistingOutputs(): void
    {
        $processor = $this->processor();
        $item = new TaskRunFile($this->source);
        $result = $processor->process($item, $this->request(), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess());
        self::assertCount(2, $result->getValue()->outputs);
        $second = $processor->process($item, $this->request(), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($second->isSuccess());
        self::assertFalse($second->getValue()->changed);
        self::assertSame(2, $this->written);
        self::assertSame('Already extracted', $second->getValue()->report?->summary);
        self::assertFileExists($this->root . '/.Movie.en.mka');
        self::assertFileExists($this->root . '/.Movie.ja.mka');
    }

    public function testCommentaryOptionNumbersDuplicateLanguages(): void
    {
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(commentary: true), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess());
        self::assertSame([$this->root . '/.Movie.track1.en.mka', $this->root . '/.Movie.ja.mka', $this->root . '/.Movie.track3.en.mka'], array_column($result->getValue()->outputs, 'path'));
    }

    public function testOneOccupiedTrackDoesNotPreventOtherTracksAndOverwriteReplacesIt(): void
    {
        file_put_contents($this->root . '/.Movie.en.mka', 'previous');
        $processor = $this->processor();
        $result = $processor->process(new TaskRunFile($this->source), $this->request(), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess());
        self::assertCount(1, $result->getValue()->outputs);
        self::assertSame('previous', file_get_contents($this->root . '/.Movie.en.mka'));
        $overwrite = $processor->process(new TaskRunFile($this->source), $this->request(overwrite: true), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($overwrite->isSuccess());
        self::assertCount(2, $overwrite->getValue()->outputs);
        self::assertSame('extracted 1', file_get_contents($this->root . '/.Movie.en.mka'));
    }

    /** The report says where the replaced file went, and a dry run where it would go. */
    public function testTheReportSaysWhereAReplacedFileGoes(): void
    {
        $output = $this->root . '/.Movie.en.mka';
        file_put_contents($output, 'previous');
        $this->trashDir = $this->createTemporaryDirectory('extract-trash');
        $item = new TaskRunFile($this->source);

        self::assertSame(['Would replace', 'The file that held this name goes to the trash'], $this->replacedRow(new TaskRunFile($this->source), true));
        self::assertSame('previous', file_get_contents($output));
        self::assertSame(['Replaced', 'The file that held this name went to the trash'], $this->replacedRow($item, false));
        self::assertSame(['extracted 1', 'previous'], [file_get_contents($output), file_get_contents($this->trashDir . '/.Movie.en.mka')]);
        self::assertIsArray($item->getItemDataValue('__trash_files'));
    }

    /** A replaced file with no trash to go to fails the video before anything is extracted. */
    public function testAnUnavailableTrashRefusesTheReplacement(): void
    {
        file_put_contents($this->root . '/.Movie.en.mka', 'previous');
        $this->trashDir = '';

        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(overwrite: true), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame("Could not move the replaced file to the trash\nTrash is unavailable.", $result->getMessage());
        self::assertSame(['previous', 0], [file_get_contents($this->root . '/.Movie.en.mka'), $this->written]);
    }

    /** @return array{string|null, string|null} The replaced row's label and its one file's tooltip. */
    private function replacedRow(TaskRunFile $item, bool $dryRun): array
    {
        $result = $this->processor()->process($item, $this->request(overwrite: true), new ExtractionRunLedger(), $dryRun, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $row = $result->getValue()->report->details[1] ?? null;

        return [$row?->label, $row->items[0]['title'] ?? null];
    }


    /** A policy keeps the file an extraction would replace, and the video is skipped with its name. */
    public function testAProtectedOutputIsNeverReplaced(): void
    {
        $output = $this->root . '/.Movie.en.mka';
        file_put_contents($output, 'previous');
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($output);
        $this->titleTagPolicies = $fixture->service;

        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(overwrite: true), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));

        self::assertTrue($result->isSuccess());
        self::assertSame(['Keep it', 'Protected by the safety policy "Keep it"'], [$result->getValue()->protectedBy, $result->getValue()->report?->summary]);
        self::assertSame(['previous', 0], [file_get_contents($output), $this->written]);
    }

    public function testDryRunReportsPlannedPathsAndLeavesDestinationUnchanged(): void
    {
        $destination = $this->root . '/output';
        mkdir($destination);
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(destination: $destination), new ExtractionRunLedger(), true, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertFalse($result->getValue()->changed);
        self::assertSame('Would extract 2 audio tracks', $result->getValue()->report?->summary);
        self::assertNotNull($result->getValue()->report);
        self::assertSame($destination . '/.Movie.en.mka', $result->getValue()->report->details[0]->items[0]['title']);
        self::assertSame([], scandir($destination) === false ? ['failed'] : array_values(array_diff(scandir($destination), ['.', '..'])));
        self::assertSame(0, $this->written);
    }

    /**
     * A dry run with no destination writes nothing into the video's own folder, which sits in a
     * library whose other watchers, a Plex autoscan among them, see every file made there.
     */
    public function testADryRunBesideTheVideoProbesNoFolder(): void
    {
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(), new ExtractionRunLedger(), true, AbstractTrackExtractionTask::extractionSkip(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Would extract 2 audio tracks', $result->getValue()->report?->summary);
        self::assertSame([], $this->probedFolders);
        self::assertSame(['Movie.mkv'], array_values(array_diff(scandir($this->root) ?: [], ['.', '..'])));
    }

    /** A run that writes still asks the video's folder by a write first. */
    public function testARunBesideTheVideoProbesItsFolder(): void
    {
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([PathNormalizer::toUnix($this->root)], array_map(PathNormalizer::toUnix(...), $this->probedFolders));
    }

    private function countingProbe(): DirectoryWriteProbe
    {
        return new class (function (string $folder): void {
            $this->probedFolders[] = $folder;
        }) extends DirectoryWriteProbe {
            /** @param \Closure(string): void $seen */
            public function __construct(private readonly \Closure $seen) {}

            public function probe(string $directory, bool $requireOwnership = false): WriteProbeResult
            {
                ($this->seen)($directory);

                return parent::probe($directory, $requireOwnership);
            }
        };
    }

    public function testMissingMetadataSkipsWithoutWriting(): void
    {
        $this->record = null;
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess());
        self::assertSame('No MediaInfo. Run a scan first', $result->getValue()->report?->summary);
        self::assertSame(0, $this->written);
    }

    public function testChangedUidSkipsWithoutWriting(): void
    {
        $this->probe['tracks'][1]['properties']['uid'] = '999';
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess());
        self::assertNotNull($result->getValue()->report);
        self::assertStringContainsString('Rescan', $result->getValue()->report->summary);
        self::assertSame(0, $this->written);
    }

    public function testExtractionFailureAndSourceReplacementLeaveNoPublishedFilesOrTemps(): void
    {
        foreach ([false, true] as $change) {
            $this->failOn = $change ? 0 : 2;
            $this->changeSource = $change;
            $this->written = 0;
            $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
            self::assertTrue($result->isFailure());
            self::assertFileDoesNotExist($this->root . '/.Movie.en.mka');
            self::assertFileDoesNotExist($this->root . '/.Movie.ja.mka');
            self::assertDirectoryDoesNotExist($this->root . '/.tmp');
        }
    }

    public function testVisibleSidecarsAndIndependentDestinationOutputsDeclareTheirKinds(): void
    {
        foreach ([OutputKind::Add, OutputKind::AddIndependent] as $kind) {
            $folder = $this->root . '/' . $kind->value;
            mkdir($folder);
            $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(hidden: false, destination: $folder, kind: $kind), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
            self::assertTrue($result->isSuccess());
            self::assertSame($kind, $result->getValue()->outputs[0]->kind);
            self::assertFileExists($folder . '/Movie.en.mka');
        }
    }

    public function testNoMatchingAudioIsEvaluatedWithoutWrites(): void
    {
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(languages: ['fr']), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->changed);
        self::assertSame('No audio tracks match the extraction filters', $result->getValue()->report?->summary);
        self::assertSame(0, $this->written);
    }

    public function testVideoWritesOneOutputWithAllSelectedVideoTracks(): void
    {
        $result = $this->processor()->process(new TaskRunFile($this->source), $this->request(video: true), new ExtractionRunLedger(), false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->changed);
        self::assertSame('Extracted video', $result->getValue()->report?->summary);
        self::assertSame('extracted 0', file_get_contents($this->root . '/.Movie.video.mkv'));
        self::assertCount(1, $result->getValue()->outputs);
    }

    public function testASecondSourceWithTheSameStemNeverReplacesAnOutputFromTheSameRun(): void
    {
        $destination = $this->root . '/output';
        mkdir($destination);
        mkdir($this->root . '/Season 2');
        $twin = $this->root . '/Season 2/Movie.mkv';
        file_put_contents($twin, 'twin bytes');
        $ledger = new ExtractionRunLedger();
        $processor = $this->processor();
        $first = $processor->process(new TaskRunFile($this->source), $this->request(video: true, hidden: false, overwrite: true, destination: $destination, kind: OutputKind::AddUntracked), $ledger, false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertTrue($first->getValue()->changed);
        $second = $processor->process(new TaskRunFile($twin), $this->request(video: true, hidden: false, overwrite: true, destination: $destination, kind: OutputKind::AddUntracked), $ledger, false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertTrue($second->getValue()->isSkipped());
        self::assertSame(TrackExtractionProcessor::TAKEN_IN_RUN, $second->getValue()->report?->summary);
        self::assertSame(1, $this->written);
        self::assertSame('extracted 0', file_get_contents($destination . '/Movie.video.mkv'));
        $rerun = $processor->process(new TaskRunFile($this->source), $this->request(video: true, hidden: false, overwrite: true, destination: $destination, kind: OutputKind::AddUntracked), $ledger, false, AbstractTrackExtractionTask::extractionSkip(...));
        self::assertTrue($rerun->getValue()->changed, 'The source that claimed a name may write it again.');
    }
}

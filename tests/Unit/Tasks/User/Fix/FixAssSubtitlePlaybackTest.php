<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaProcessing\Pipeline\Contracts\RemuxProcessorInterface;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayoutReader;
use App\MediaProcessing\Subtitles\Embedding\WrittenSubtitleTrack;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\User\Subtitles\FixAssSubtitlePlayback;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * FixAssSubtitlePlayback remuxes an MKV with an ASS track whose statistics are tagged with a
 * language, then installs the output only when ffprobe reads it back with plain statistics
 * and the same tracks. Every file is checked on disk, including in query mode, because the
 * query knows only the muxer version. A file the library's MediaInfo rules out is never read.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixAssSubtitlePlaybackTest extends TestCase
{
    private const string APP = "mkvmerge v36.0.0 ('Is That Jazz?') 64-bit";

    /** @var FfprobeClient&Stub */
    private FfprobeClient $ffprobe;
    /** @var RemuxProcessorResolver&MockObject */
    private RemuxProcessorResolver $remuxResolver;
    /** @var ContainerLayoutReader&Stub */
    private ContainerLayoutReader $layoutReader;
    /** @var MediaInfoRepository&Stub */
    private MediaInfoRepository $mediaInfo;

    protected function setUp(): void
    {
        $this->ffprobe = self::createStub(FfprobeClient::class);
        $this->remuxResolver = $this->createMock(RemuxProcessorResolver::class);
        $this->layoutReader = self::createStub(ContainerLayoutReader::class);
        $this->layoutReader->method('read')->willReturn(self::sourceLayout());
        $this->mediaInfo = self::createStub(MediaInfoRepository::class);
    }

    /**
     * The library knows the file, with this muxer and these text codec IDs.
     *
     * @param list<string> $textCodecIds
     */
    private function libraryKnows(?string $application, array $textCodecIds = []): void
    {
        $this->mediaInfo->method('findLiveMediaFileByPath')->willReturn(
            ['id' => 7, 'file_path' => '/library/Show/S01E03.mkv', 'file_size' => 1, 'file_mtime' => 1, 'original_language' => null],
        );
        $this->mediaInfo->method('findGeneralRowByMediaFileId')->willReturn(['encoded_application' => $application]);
        $this->mediaInfo->method('findTextTrackRowsByMediaFileId')->willReturn(
            array_map(static fn(string $codecId): array => ['codec_id' => $codecId], $textCodecIds),
        );
    }

    /**
     * A source that stores its subtitle before its video and audio, as some releases do.
     *
     * @return Result<ContainerLayout>
     */
    private static function sourceLayout(): Result
    {
        return ContainerLayout::fromMkvMergeJson([
            'container' => ['type' => 'Matroska'],
            'tracks' => [
                ['id' => 0, 'type' => 'subtitles', 'properties' => ['codec_id' => 'S_TEXT/ASS', 'track_name' => 'Signs']],
                ['id' => 1, 'type' => 'video'],
                ['id' => 2, 'type' => 'audio'],
            ],
        ]);
    }

    /** @return Result<list<array<string, mixed>>> */
    private static function streams(bool $tagged, bool $withAss = true, bool $dropSubtitle = false): Result
    {
        $stats = $tagged
            ? ['DURATION-eng' => '00:23:54.950000000', '_STATISTICS_WRITING_APP-eng' => self::APP]
            : ['DURATION' => '00:23:54.950000000'];
        $streams = [
            ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'hevc', 'tags' => $stats],
            ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'tags' => $stats],
        ];
        if (!$dropSubtitle) {
            $streams[] = ['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => $withAss ? 'ass' : 'subrip', 'tags' => $stats];
        }

        return Result::successWithArray($streams);
    }

    private function task(bool $dryRun = false, bool $ignoreErrors = false, string $searchMode = SearchMode::FILESYSTEM, ?TaskRunFileFactory $factory = null): FixAssSubtitlePlayback
    {
        if ($factory === null) {
            $factory = self::createStub(TaskRunFileFactory::class);
            $factory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/out.tmp.mkv'));
        }

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        // A filesystem run walks the disk, and a query run reads the task's own query.
        $runOptions->method('getFileSource')->willReturn($searchMode === SearchMode::FILESYSTEM ? 'disk' : 'database');
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isIgnoreErrors')->willReturn($ignoreErrors);
        $runOptions->method('getDelaySeconds')->willReturn(0);

        return new FixAssSubtitlePlayback(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->ffprobe,
            $this->remuxResolver,
            $factory,
            $this->layoutReader,
            $this->mediaInfo,
            \Tests\Support\Tasks\LiveFileQueryFactory::create(),
        );
    }

    /** @return Result<mixed> */
    private function process(bool $dryRun = false, string $searchMode = SearchMode::FILESYSTEM, ?TaskRunFileFactory $factory = null): Result
    {
        return $this->task($dryRun, false, $searchMode, $factory)->processItem(new TaskRunFile('/library/Show/S01E03.mkv'));
    }

    private function remuxingProcessor(bool $expectFinalize = true): RemuxProcessorInterface&MockObject
    {
        $processor = $this->createMock(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn(Result::success());
        $processor->expects($expectFinalize ? self::once() : self::never())->method('finalize')->willReturn(Result::success());
        $this->remuxResolver->method('resolvePrimaryProcessor')->willReturn($processor);
        $this->remuxResolver->method('resolveTempFile')->willReturn('/tmp/out.tmp.mkv');

        return $processor;
    }

    private static function outcome(mixed $result): ProcessOutcome
    {
        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    public function testATaggedFileIsRemuxedAndInstalled(): void
    {
        $this->ffprobe->method('streamData')->willReturnOnConsecutiveCalls(self::streams(true), self::streams(false));
        $this->remuxingProcessor();

        $outcome = self::outcome($this->process());

        self::assertSame([ItemResolution::Evaluated, true, true, false], [$outcome->resolution, $outcome->changed, $outcome->needsUpdate, $outcome->wouldChange]);
        self::assertSame('Remuxed to rewrite the statistics of 3 tracks', $outcome->report?->summary);
        $tags = $outcome->report->details[0];
        self::assertSame(FixAssSubtitlePlayback::TAGGED_LABEL, $tags->label);
        self::assertSame(FileReportTagTone::Changed, $tags->tone);
        self::assertSame(['Track 0 HEVC', 'Track 1 AAC', 'Track 2 ASS'], array_column($tags->items, 'text'));
        self::assertSame('Written by ' . self::APP, $outcome->report->details[1]->text);
    }

    /**
     * The remux writes every ASS track again in its place, so the run lists each one with the same
     * track of the video it read as its text before, which View, Compare, and Edit open.
     */
    public function testTheRemuxedAssTracksAreRecordedOnTheVideo(): void
    {
        $this->ffprobe->method('streamData')->willReturnOnConsecutiveCalls(self::streams(true), self::streams(false));
        $this->remuxingProcessor();
        $video = new TaskRunFile('/library/Show/S01E03.mkv');

        self::outcome($this->task()->processItem($video));

        self::assertEquals([new WrittenSubtitleTrack(0, 'Signs', 'ass', 0, 'ass', true)], $video->writtenSubtitleTracks());
    }

    /** The query preselects by muxer version only, so query mode still reads the file. */
    public function testQueryModeStillChecksTheFile(): void
    {
        $this->ffprobe->method('streamData')->willReturn(self::streams(false));
        $this->remuxResolver->expects(self::never())->method('resolvePrimaryProcessor');

        $outcome = self::outcome($this->process(searchMode: SearchMode::QUERY));

        self::assertFalse($outcome->hasEffect());
        self::assertSame(FixAssSubtitlePlayback::STATISTICS_HAVE_NO_LANGUAGE, $outcome->report?->summary);
    }

    public function testAFileWithoutAnAssTrackIsLeftAlone(): void
    {
        $this->ffprobe->method('streamData')->willReturn(self::streams(true, withAss: false));
        $this->remuxResolver->expects(self::never())->method('resolvePrimaryProcessor');

        $result = $this->process();
        $outcome = self::outcome($result);

        self::assertFalse($result->isDryRunNoOp());
        self::assertSame([ItemResolution::Evaluated, false], [$outcome->resolution, $outcome->hasEffect()]);
        self::assertSame(FixAssSubtitlePlayback::NO_ASS_SUBTITLE, $outcome->report?->summary);
    }

    /** The reason says what the writer means for the file, rather than reading as a measurement. */
    public function testAFileAnotherProgramWroteSaysItsSubtitlesShow(): void
    {
        self::assertSame("MKVToolNix's mkvmerge 21 to 55 did not write the file, so its subtitles show", FixAssSubtitlePlayback::OTHER_MUXER);
    }

    /** @return iterable<string, array{0: ?string, 1: list<string>, 2: string}> */
    public static function ruledOutByTheLibrary(): iterable
    {
        yield 'a newer mkvmerge' => ["mkvmerge v61.0.0 ('So') 64-bit", ['S_TEXT/ASS'], FixAssSubtitlePlayback::OTHER_MUXER];
        yield 'an older mkvmerge' => ["mkvmerge v20.0.0 ('I Am The Sun') 64-bit", ['S_TEXT/ASS'], FixAssSubtitlePlayback::OTHER_MUXER];
        yield 'another muxer' => ['Lavf58.29.100', ['S_TEXT/ASS'], FixAssSubtitlePlayback::OTHER_MUXER];
        yield 'no muxer recorded' => [null, ['S_TEXT/ASS'], FixAssSubtitlePlayback::OTHER_MUXER];
        yield 'SRT only' => [self::APP, ['S_TEXT/UTF8'], FixAssSubtitlePlayback::NO_ASS_SUBTITLE];
        yield 'no text track' => [self::APP, [], FixAssSubtitlePlayback::NO_ASS_SUBTITLE];
    }

    /**
     * A folder run reaches every file in the scope, so the library's MediaInfo rules out the
     * files that cannot be affected before ffprobe reads them.
     *
     * @param list<string> $textCodecIds
     */
    #[DataProvider('ruledOutByTheLibrary')]
    public function testAFileTheLibraryRulesOutIsNeverRead(?string $application, array $textCodecIds, string $reason): void
    {
        $this->libraryKnows($application, $textCodecIds);
        $this->ffprobe = $this->createMock(FfprobeClient::class);
        $this->ffprobe->expects(self::never())->method('streamData');
        $this->remuxResolver->expects(self::never())->method('resolvePrimaryProcessor');

        $outcome = self::outcome($this->process());

        self::assertSame([ItemResolution::Evaluated, false], [$outcome->resolution, $outcome->hasEffect()]);
        self::assertSame($reason, $outcome->report?->summary);
    }

    /** @return iterable<string, array{0: string, 1: list<string>}> */
    public static function candidatesInTheLibrary(): iterable
    {
        yield 'mkvmerge 21 with ASS' => ["mkvmerge v21.0.0 ('Tardigrade') 64-bit", ['S_TEXT/UTF8', 'S_TEXT/ASS']];
        yield 'mkvmerge 55 with SSA' => ["mkvmerge v55.0.0 ('Waiting For Space') 64-bit", ['S_TEXT/SSA']];
        yield 'a lowercase codec ID' => [self::APP, ['s_text/ass']];
    }

    /**
     * A file the library cannot rule out is read with ffprobe.
     *
     * @param list<string> $textCodecIds
     */
    #[DataProvider('candidatesInTheLibrary')]
    public function testACandidateInTheLibraryIsStillReadOnDisk(string $application, array $textCodecIds): void
    {
        $this->libraryKnows($application, $textCodecIds);
        $this->ffprobe->method('streamData')->willReturn(self::streams(true));

        self::assertTrue(self::outcome($this->process(dryRun: true))->wouldChange);
    }

    /** A file without a MediaInfo row is read with ffprobe, as one outside the library is. */
    public function testAFileWithoutMediaInfoIsStillReadOnDisk(): void
    {
        $this->mediaInfo->method('findLiveMediaFileByPath')->willReturn(
            ['id' => 7, 'file_path' => '/library/Show/S01E03.mkv', 'file_size' => 1, 'file_mtime' => 1, 'original_language' => null],
        );
        $this->mediaInfo->method('findGeneralRowByMediaFileId')->willReturn(null);
        $this->ffprobe->method('streamData')->willReturn(self::streams(true));

        self::assertTrue(self::outcome($this->process(dryRun: true))->wouldChange);
    }

    public function testDryRunReportsTheTracksWithoutRemuxing(): void
    {
        $this->ffprobe->method('streamData')->willReturn(self::streams(true));
        $this->remuxResolver->expects(self::never())->method('resolvePrimaryProcessor');

        $result = $this->process(dryRun: true);
        $outcome = self::outcome($result);

        self::assertFalse($result->isDryRunNoOp());
        self::assertSame([true, false], [$outcome->wouldChange, $outcome->changed]);
        self::assertSame('Would remux to rewrite the statistics of 3 tracks', $outcome->report?->summary);
        self::assertSame(FileReportTagTone::Found, $outcome->report->details[0]->tone);
    }

    /**
     * The remux processors are container singletons a worker reuses across jobs, so each
     * run hands over its own flags, and the task stages the output before installing it.
     */
    public function testTheRunOptionsAndTheStagingDecisionReachTheProcessor(): void
    {
        $this->ffprobe->method('streamData')->willReturnOnConsecutiveCalls(self::streams(true), self::streams(false));
        $processor = $this->remuxingProcessor();
        $processor->expects(self::once())->method('setIsDryRun')->with(false);
        $processor->expects(self::once())->method('setIsIgnoreErrors')->with(true);
        $processor->expects(self::once())->method('setFinalize')->with(false);

        $result = $this->task(ignoreErrors: true)->processItem(new TaskRunFile('/library/Show/S01E03.mkv'));

        self::assertTrue(self::outcome($result)->changed);
    }

    /**
     * mkvmerge sorts tracks by type unless it is given an order, so the remux passes the
     * source's own order and then clears it from the shared processor.
     */
    public function testTheRemuxKeepsTheSourceTrackOrder(): void
    {
        $this->ffprobe->method('streamData')->willReturnOnConsecutiveCalls(self::streams(true), self::streams(false));
        $processor = $this->createMock(MkvMergeProcessor::class);
        $processor->method('remux')->willReturn(Result::success());
        $processor->expects(self::once())->method('finalize')->willReturn(Result::successWithString('/library/Show/S01E03.mkv'));
        $orders = [];
        $processor->expects(self::exactly(2))->method('setTrackEditArgs')
            ->willReturnCallback(static function (array $preInput, array $order) use (&$orders): void {
                self::assertSame([], $preInput);
                $orders[] = $order;
            });
        $this->remuxResolver->method('resolvePrimaryProcessor')->willReturn($processor);
        $this->remuxResolver->method('resolveTempFile')->willReturn('/tmp/out.tmp.mkv');

        self::assertTrue(self::outcome($this->process())->changed);
        self::assertSame([['0:0', '0:1', '0:2'], []], $orders);
    }

    public function testAnOutputThatIsStillTaggedIsNotInstalled(): void
    {
        $this->ffprobe->method('streamData')->willReturn(self::streams(true));
        $this->remuxingProcessor(expectFinalize: false);

        $result = $this->process();

        self::assertTrue($result->isFailure());
        self::assertSame(FixAssSubtitlePlayback::FAILED_STILL_TAGGED, FileReport::failure($result)->summary);
    }

    public function testAnOutputThatLostATrackIsNotInstalled(): void
    {
        $this->ffprobe->method('streamData')->willReturnOnConsecutiveCalls(self::streams(true), self::streams(false, dropSubtitle: true));
        $this->remuxingProcessor(expectFinalize: false);

        $result = $this->process();

        self::assertTrue($result->isFailure());
        $report = FileReport::failure($result);
        self::assertSame(FixAssSubtitlePlayback::FAILED_TRACKS_DIFFER, $report->summary);
        $output = implode("\n", array_column($report->details, 'text'));
        self::assertStringContainsString('Original: video:hevc, audio:aac, subtitle:ass', $output);
        self::assertStringContainsString('Output: video:hevc, audio:aac', $output);
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureCases(): iterable
    {
        yield 'source' => ['source', FixAssSubtitlePlayback::FAILED_READ];
        yield 'order' => ['order', FixAssSubtitlePlayback::FAILED_ORDER];
        yield 'remux' => ['remux', FixAssSubtitlePlayback::FAILED_REMUX];
        yield 'dependency' => ['dependency', FixAssSubtitlePlayback::FAILED_OUTPUT];
        yield 'output' => ['output', FixAssSubtitlePlayback::FAILED_OUTPUT];
        yield 'install' => ['install', FixAssSubtitlePlayback::FAILED_INSTALL];
    }

    /** Each failure leads with the task's fixed cause and keeps the tool's words as output. */
    #[DataProvider('failureCases')]
    public function testEachFailureCarriesItsCause(string $stage, string $summary): void
    {
        $tool = Result::commandFailure('tool said /library/Show/S01E03.mkv');
        self::assertTrue($tool->isFailure());
        if ($stage === 'order') {
            $this->layoutReader = self::createStub(ContainerLayoutReader::class);
            $this->layoutReader->method('read')->willReturn($tool);
        }
        $this->ffprobe->method('streamData')->willReturnOnConsecutiveCalls(
            $stage === 'source' ? $tool : self::streams(true),
            $stage === 'output' ? $tool : self::streams(false),
        );
        $processor = self::createStub(RemuxProcessorInterface::class);
        $processor->method('remux')->willReturn($stage === 'remux' ? $tool : Result::success());
        $processor->method('finalize')->willReturn($stage === 'install' ? $tool : Result::success());
        $this->remuxResolver->expects(in_array($stage, ['source', 'order'], true) ? self::never() : self::once())->method('resolvePrimaryProcessor')->willReturn($processor);
        $this->remuxResolver->method('resolveTempFile')->willReturn('/tmp/out.tmp.mkv');
        $factory = self::createStub(TaskRunFileFactory::class);
        if ($stage === 'dependency') {
            $factory->method('createTaskRunFile')->willThrowException(new \DI\DependencyException('tool said /library/Show/S01E03.mkv'));
        } else {
            $factory->method('createTaskRunFile')->willReturn(new TaskRunFile('/tmp/out.tmp.mkv'));
        }

        $result = $this->process(factory: $factory);

        self::assertTrue($result->isFailure());
        $report = FileReport::failure($result);
        self::assertSame($summary, $report->summary);
        self::assertStringNotContainsString('/library/', $report->summary);
        self::assertStringContainsString('tool said', implode("\n", array_column($report->details, 'text')));
    }

    /**
     * The query keeps live MKVs with an ASS or SSA track that mkvmerge 21 to 55 wrote. It
     * reads the version from `encoded_application`, because the parsed columns can be empty.
     */
    public function testTheQuerySelectsLiveAssMkvsFromTheTaggingMkvmergeVersions(): void
    {
        $query = $this->task()->getSearchQuery();
        self::assertNotNull($query);

        $database = new \SQLite3(':memory:');
        $database->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT, file_extension TEXT, deleted_at TEXT)');
        $database->exec('CREATE TABLE mediainfo_general_tracks (media_file_id INTEGER, encoded_application TEXT, encoded_application_name TEXT, encoded_application_version TEXT)');
        $database->exec('CREATE TABLE mediainfo_text_tracks (media_file_id INTEGER, codec_id TEXT)');
        $rows = [
            // id, path, extension, deleted, application, subtitle codecs
            [1, 'v21', 'mkv', null, "mkvmerge v21.0.0 ('Tardigrades Will Inherit the Earth') 64-bit", ['S_TEXT/ASS']],
            [2, 'v36', 'mkv', null, "mkvmerge v36.0.0 ('Is That Jazz?') 64-bit", ['S_TEXT/UTF8', 'S_TEXT/ASS']],
            [3, 'v55', 'MKV', null, "mkvmerge v55.0.0 ('Waiting For Space') 64-bit", ['S_TEXT/SSA']],
            [4, 'v20', 'mkv', null, "mkvmerge v20.0.0 ('I Am The Sun') 64-bit", ['S_TEXT/ASS']],
            [5, 'v56', 'mkv', null, "mkvmerge v56.0.0 ('Strangers') 64-bit", ['S_TEXT/ASS']],
            [6, 'v9', 'mkv', null, "mkvmerge v9.2.0 ('Photograph') 64-bit", ['S_TEXT/ASS']],
            [7, 'srt only', 'mkv', null, "mkvmerge v36.0.0 ('Is That Jazz?') 64-bit", ['S_TEXT/UTF8']],
            [8, 'deleted', 'mkv', '2026-10-01', "mkvmerge v36.0.0 ('Is That Jazz?') 64-bit", ['S_TEXT/ASS']],
            [9, 'mp4', 'mp4', null, "mkvmerge v36.0.0 ('Is That Jazz?') 64-bit", ['S_TEXT/ASS']],
            [10, 'lavf', 'mkv', null, 'Lavf58.24.101', ['S_TEXT/ASS']],
        ];
        foreach ($rows as [$id, $path, $extension, $deleted, $application, $codecs]) {
            $file = $database->prepare('INSERT INTO media_files VALUES (:id, :path, :ext, :deleted)');
            self::assertInstanceOf(\SQLite3Stmt::class, $file);
            $file->bindValue(':id', $id, SQLITE3_INTEGER);
            $file->bindValue(':path', $path);
            $file->bindValue(':ext', $extension);
            $file->bindValue(':deleted', $deleted);
            $file->execute();
            // The parsed name and version columns stay empty, as they are on some live rows.
            $general = $database->prepare('INSERT INTO mediainfo_general_tracks VALUES (:id, :app, NULL, NULL)');
            self::assertInstanceOf(\SQLite3Stmt::class, $general);
            $general->bindValue(':id', $id, SQLITE3_INTEGER);
            $general->bindValue(':app', $application);
            $general->execute();
            foreach ($codecs as $codec) {
                $text = $database->prepare('INSERT INTO mediainfo_text_tracks VALUES (:id, :codec)');
                self::assertInstanceOf(\SQLite3Stmt::class, $text);
                $text->bindValue(':id', $id, SQLITE3_INTEGER);
                $text->bindValue(':codec', $codec);
                $text->execute();
            }
        }

        $statement = $database->prepare($query->sql);
        self::assertInstanceOf(\SQLite3Stmt::class, $statement);
        foreach ($query->bindings as $key => [$value, $type]) {
            $statement->bindValue($key, $value, $type);
        }
        $result = $statement->execute();
        self::assertInstanceOf(\SQLite3Result::class, $result);
        $paths = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[] = $row['file_path'];
        }
        $database->close();

        self::assertSame(['v21', 'v36', 'v55'], $paths);
    }

    public function testTheTaskDefaultsToQueryMode(): void
    {
        self::assertSame(SearchMode::QUERY, $this->task()->getDefaultSearchMode());
    }
}

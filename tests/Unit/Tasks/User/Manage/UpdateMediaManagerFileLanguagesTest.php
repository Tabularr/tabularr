<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Services\ServarrTitleRecords;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\MediaManagerFileLanguageEditors;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Manage\UpdateMediaManagerFileLanguages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\CaseSensitiveFolder;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class UpdateMediaManagerFileLanguagesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Part of `GET /api/v3/language` on Sonarr 4.0.20, which names no Zulu and no Bokmål. */
    private const array SONARR_LANGUAGES = [
        -2 => 'Original', 0 => 'Unknown', 1 => 'English', 2 => 'French', 4 => 'German', 8 => 'Japanese',
        15 => 'Norwegian', 18 => 'Portuguese', 33 => 'Portuguese (Brazil)',
    ];

    public function testDoTitleLevelProcessBuildsLanguageUpdatesAndMarksItemsSuccessful(): void
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(false);

        $logger = $this->makeSilentLogger();

        $resultHandler = self::createStub(ResultHandler::class);

        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitlePath')->willReturn('C:/library/Series/Show {tvdb-123}');
        $titlePathResolver->method('getRelativePath')->willReturnCallback(static function (string $path): string {
            return str_replace('C:/library/Series/Show {tvdb-123}/', '', strtr($path, '\\', '/'));
        });

        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(
            new MediaInfoRecord(audioTracks: [
                new MediaInfoAudio(language: 'eng', languageNormalized: 'EN'),
                new MediaInfoAudio(language: 'jpn', languageNormalized: 'JA'),
            ]),
        ));

        $analyzer = new MediaInfoAnalyzer();
        $languageMapper = new ServarrLanguageMapper(new LanguageUtils());

        $servarrProcessor = $this->createMock(ServarrProcessor::class);

        $servarrProcessor->method('languageIds')->willReturn(self::SONARR_LANGUAGES);
        $servarrProcessor->method('getFilesByTitlePath')->willReturn([
            $this->createArrFile(101, 'Season 01/Show - S01E01.mkv', [
                ['id' => 1, 'name' => 'English'],
            ]),
            $this->createArrFile(102, 'Season 01/Show - S01E02.mkv', [
                ['id' => 1, 'name' => 'English'],
            ]),
        ]);
        $servarrProcessor->expects($this->once())
            ->method('editFiles')
            ->with('C:/library/Series/Show {tvdb-123}', [
                [
                    'id'     => 101,
                    'fields' => [
                        'languages' => [
                            ['id' => 1, 'name' => 'English'],
                            ['id' => 8, 'name' => 'Japanese'],
                        ],
                    ],
                ],
                [
                    'id'     => 102,
                    'fields' => [
                        'languages' => [
                            ['id' => 1, 'name' => 'English'],
                            ['id' => 8, 'name' => 'Japanese'],
                        ],
                    ],
                ],
            ])
            ->willReturn([
                [
                    'fileIds' => [101, 102],
                    'fields'  => [
                        'languages' => [
                            ['id' => 1, 'name' => 'English'],
                            ['id' => 8, 'name' => 'Japanese'],
                        ],
                    ],
                    'success' => true,
                ],
            ]);

        $processor = new UpdateMediaManagerFileLanguages(
            $config,
            $logger,
            $resultHandler,
            $titlePathResolver,
            MediaManagerPorts::router($logger),
            new MediaManagerFileLanguageEditors(MediaManagerPorts::keyed(new ServarrTitleRecords($servarrProcessor, $languageMapper))),
            $mediainfoService,
            $analyzer,
            self::createStub(DisplayUtils::class),
            $this->makeBatchLogPresenter($logger),
            new TaskRunOptions(),
            new LanguageUtils(),
        );

        $itemOne = $this->createTaskRunFile('C:/library/Series/Show {tvdb-123}/Season 01/Show - S01E01.mkv');
        $itemTwo = $this->createTaskRunFile('C:/library/Series/Show {tvdb-123}/Season 01/Show - S01E02.mkv');

        $batchContext = new BatchContext([$itemOne, $itemTwo]);
        $processor->processBatch($batchContext);

        // Correcting the Servarr language record IS this task's change, so each
        // updated item reports `changed` carrying a media_manager_field_updated fact. It
        // previously claimed `matched`. Finder vocabulary that, under the old
        // Inspection profile, no surface ever rendered.
        $this->assertNotNull($batchContext->getOutcome($itemOne));
        $this->assertTrue($batchContext->getOutcome($itemOne)->changed);
        $this->assertFalse($batchContext->getOutcome($itemOne)->matched);
        $this->assertSame(
            MetadataChangeKind::MediaManagerFieldUpdated,
            $batchContext->getOutcome($itemOne)->metadataChanges[0]->kind,
        );
        $this->assertFalse($batchContext->getOutcome($itemOne)->isFailed());
        $this->assertNotNull($batchContext->getOutcome($itemTwo));
        $this->assertTrue($batchContext->getOutcome($itemTwo)->changed);
        $this->assertFalse($batchContext->getOutcome($itemTwo)->isFailed());
    }

    public function testDoTitleLevelProcessMarksMatchingLanguagesCompleted(): void
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(false);

        $logger = $this->makeSilentLogger();

        $resultHandler = self::createStub(ResultHandler::class);

        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitlePath')->willReturn('C:/library/Series/Show {tvdb-123}');
        $titlePathResolver->method('getRelativePath')->willReturn('Season 01/Show - S01E01.mkv');

        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(
            new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'eng', languageNormalized: 'EN')]),
        ));

        $analyzer = new MediaInfoAnalyzer();
        $languageMapper = new ServarrLanguageMapper(new LanguageUtils());

        $servarrProcessor = $this->createMock(ServarrProcessor::class);

        $servarrProcessor->method('languageIds')->willReturn(self::SONARR_LANGUAGES);
        $servarrProcessor->method('getFilesByTitlePath')->willReturn([
            $this->createArrFile(101, 'Season 01/Show - S01E01.mkv', [
                ['id' => 1, 'name' => 'English'],
            ]),
        ]);
        $servarrProcessor->expects($this->never())->method('editFiles');

        $processor = new UpdateMediaManagerFileLanguages(
            $config,
            $logger,
            $resultHandler,
            $titlePathResolver,
            MediaManagerPorts::router($logger),
            new MediaManagerFileLanguageEditors(MediaManagerPorts::keyed(new ServarrTitleRecords($servarrProcessor, $languageMapper))),
            $mediainfoService,
            $analyzer,
            self::createStub(DisplayUtils::class),
            $this->makeBatchLogPresenter($logger),
            new TaskRunOptions(),
            new LanguageUtils(),
        );

        $item = $this->createTaskRunFile('C:/library/Series/Show {tvdb-123}/Season 01/Show - S01E01.mkv');

        $batchContext = new BatchContext([$item]);
        $processor->processBatch($batchContext);

        $this->assertNotNull($batchContext->getOutcome($item));
        $this->assertTrue($batchContext->getOutcome($item)->isEvaluated());
        $this->assertFalse($batchContext->getOutcome($item)->matched);
    }

    /**
 * A failed ARR lookup (getFilesByTitlePath returns null) is an error, not a
 * skip: every item is marked failed and no edit command is assembled.
 */
    public function testNullArrRecordsMarksEveryItemFailed(): void
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(false);

        $logger = $this->makeSilentLogger();

        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitlePath')->willReturn('C:/library/Series/Show {tvdb-123}');

        $servarrProcessor = $this->createMock(ServarrProcessor::class);

        $servarrProcessor->method('languageIds')->willReturn(self::SONARR_LANGUAGES);
        $servarrProcessor->method('getFilesByTitlePath')->willReturn(null);
        $servarrProcessor->expects($this->never())->method('editFiles');

        $processor = new UpdateMediaManagerFileLanguages(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            $titlePathResolver,
            MediaManagerPorts::router($logger),
            new MediaManagerFileLanguageEditors(MediaManagerPorts::keyed(new ServarrTitleRecords($servarrProcessor, new ServarrLanguageMapper(new LanguageUtils())))),
            self::createStub(MediaInfoService::class),
            new MediaInfoAnalyzer(),
            self::createStub(DisplayUtils::class),
            $this->makeBatchLogPresenter($logger),
            new TaskRunOptions(),
            new LanguageUtils(),
        );

        $item = $this->createTaskRunFile('C:/library/Series/Show {tvdb-123}/Season 01/Show - S01E01.mkv');
        $batchContext = new BatchContext([$item]);
        $processor->processBatch($batchContext);

        $this->assertNotNull($batchContext->getOutcome($item));
        $this->assertTrue($batchContext->getOutcome($item)->isFailed(), 'a failed ARR lookup is an error, not a skip');
    }

    /**
 * No ARR records for the title (getFilesByTitlePath returns []) is a genuine
 * skip. Every item is marked skipped and no edit command is assembled.
 */
    public function testEmptyArrRecordsMarksEveryItemSkipped(): void
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(false);

        $logger = $this->makeSilentLogger();

        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitlePath')->willReturn('C:/library/Series/Show {tvdb-123}');

        $servarrProcessor = $this->createMock(ServarrProcessor::class);

        $servarrProcessor->method('languageIds')->willReturn(self::SONARR_LANGUAGES);
        $servarrProcessor->method('getFilesByTitlePath')->willReturn([]);
        $servarrProcessor->expects($this->never())->method('editFiles');

        $processor = new UpdateMediaManagerFileLanguages(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            $titlePathResolver,
            MediaManagerPorts::router($logger),
            new MediaManagerFileLanguageEditors(MediaManagerPorts::keyed(new ServarrTitleRecords($servarrProcessor, new ServarrLanguageMapper(new LanguageUtils())))),
            self::createStub(MediaInfoService::class),
            new MediaInfoAnalyzer(),
            self::createStub(DisplayUtils::class),
            $this->makeBatchLogPresenter($logger),
            new TaskRunOptions(),
            new LanguageUtils(),
        );

        $item = $this->createTaskRunFile('C:/library/Series/Show {tvdb-123}/Season 01/Show - S01E01.mkv');
        $batchContext = new BatchContext([$item]);
        $processor->processBatch($batchContext);

        $this->assertNotNull($batchContext->getOutcome($item));
        $this->assertTrue($batchContext->getOutcome($item)->isSkipped(), 'no ARR records means skip, not fail');
    }

    /** Every title-level decision assigns the affected file its own report. */
    #[DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $case): void
    {
        $dry = $case === 'dry';
        $config = self::createStub(Config::class);
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn($dry);
        $config->method('runOptions')->willReturn($options);
        $logger = $this->makeSilentLogger();
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturn('C:/library/Show');
        $paths->method('getRelativePath')->willReturnCallback(static fn(string $path): string => basename($path));
        $info = self::createStub(MediaInfoService::class);
        $code = $case === 'unchanged' ? 'en' : ($case === 'unknown language' ? 'qaa' : 'ja');
        $codes = str_starts_with($case, 'partial') ? ['en', 'qaa'] : [$code];
        $info->method('getMediaInfoWithInMemoryFallback')->willReturn($case === 'probe failure' ? Result::commandFailure('tool message /private/file') : Result::successWithObject(
            new MediaInfoRecord(audioTracks: $case === 'no audio' ? [] : array_map(static fn(string $language): MediaInfoAudio => new MediaInfoAudio(language: $language, languageNormalized: strtoupper($language)), $codes)),
        ));
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('languageIds')->willReturn($case === 'no language list' ? null : self::SONARR_LANGUAGES);
        $servarr->method('getFilesByTitlePath')->willReturn(match ($case) {
            'no response' => null,
            'empty title' => [],
            default => [$this->createArrFile(101, $case === 'missing record' ? 'other.mkv' : 'episode.mkv', in_array($case, ['partial allowed', 'partial blocked'], true) ? [] : [['id' => 1, 'name' => 'English']])],
        });
        $servarr->method('editFiles')->willReturn(match ($case) {
            'update unavailable' => null,
            'omitted response' => [],
            default => [['fileIds' => [101], 'fields' => [], 'success' => $case !== 'rejected']],
        });
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize(['allow_partial_languages' => in_array($case, ['partial allowed', 'partial up to date'], true)]);
        $task = new UpdateMediaManagerFileLanguages(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            $paths,
            MediaManagerPorts::router($logger, $case === 'no manager' ? null : 'sonarr'),
            new MediaManagerFileLanguageEditors(MediaManagerPorts::keyed(MediaManagerPorts::servarrRecords($servarr))),
            $info,
            new MediaInfoAnalyzer(),
            self::createStub(DisplayUtils::class),
            $this->makeBatchLogPresenter($logger),
            $taskOptions,
            new LanguageUtils(),
        );
        $file = $this->createTaskRunFile('C:/library/Show/episode.mkv');
        $batch = new BatchContext([$file]);
        $task->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);
        $failed = in_array($case, ['rejected', 'no response', 'missing record', 'no manager', 'probe failure', 'update unavailable', 'omitted response', 'no language list'], true);
        $skipped = in_array($case, ['empty title', 'no audio', 'unknown language', 'partial blocked'], true);
        self::assertSame($failed ? \App\Tasks\Batch\Results\ItemResolution::Failed : ($skipped ? \App\Tasks\Batch\Results\ItemResolution::Skipped : \App\Tasks\Batch\Results\ItemResolution::Evaluated), $outcome->resolution);
        self::assertSame(in_array($case, ['changed', 'partial allowed'], true), $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertSame(match ($case) {
            'changed' => 'Set the language to Japanese in Main',
            'partial allowed' => 'Set the language to English in Main',
            'partial up to date' => 'Main already has English',
            'partial blocked' => NameMark::fromStars('Main has no name for QAA, so nothing is set while *Allow Partial Language Updates* is off'),
            'partial blocked up to date' => 'Main already has English',
            'dry' => 'Would set the language to Japanese in Main',
            'unchanged' => 'Main already has English',
            'no response' => 'Main returned no files for this title',
            'empty title' => 'Main has no file records for this title',
            'missing record' => 'Main has no record of this file',
            'no manager' => 'No media manager owns this title',
            'probe failure' => 'Could not read the MediaInfo',
            'no audio' => 'The MediaInfo has no audio languages',
            'unknown language' => 'Main has no name for QAA',
            'no language list' => 'Main did not list the languages it names',
            default => 'Could not update the file languages in Main',
        }, $outcome->report?->summary);
        if ($case === 'probe failure') {
            self::assertStringNotContainsString('/private', $outcome->report->summary);
            self::assertSame('tool message /private/file', $outcome->report->details[0]->text);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['changed', 'dry', 'unchanged', 'rejected', 'update unavailable', 'omitted response', 'no response', 'empty title', 'missing record', 'no manager', 'probe failure', 'no audio', 'unknown language', 'partial blocked', 'partial blocked up to date', 'partial allowed', 'partial up to date', 'no language list'] as $case) {
            yield $case => [$case];
        }
    }

    /** @param array<int, array{name: string}> $languages */
    private function createArrFile(int $id, string $relativePath, array $languages): ServarrApiFile
    {
        return ServarrApiFile::fromApiData([
            'id'           => $id,
            'relativePath' => $relativePath,
            'path'         => '',
            'languages'    => $languages,
        ], 'seriesId');
    }

    private function createTaskRunFile(string $realPath): TaskRunFile
    {
        return new TaskRunFile($realPath);
    }

    /**
 * A real, silent Logger. The presenter needs the concrete (now final) class, and
 * a Silent threshold discards every line, so it is an inert collaborator here.
 */
    private function makeSilentLogger(): Logger
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getStringSetting')->willReturnArgument(1);

        return new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );
    }

    private function makeBatchLogPresenter(Logger $logger): BatchLogPresenter
    {
        $state = self::createStub(ProcessState::class);
        $state->method('getCurrentItemNumber')->willReturn(1);
        $state->method('getTotalItems')->willReturn(1);

        return new BatchLogPresenter($logger, $state);
    }

    /**
     * Run one file whose audio is English plus Zulu, a language Sonarr has no ID for, and
     * report what the task sent to Sonarr.
     *
     * @param array<string, mixed> $options
     * @param list<ServarrApiFile>|null $records The media manager's records, or null for one of the file.
     * @param list<string>|null $files The names under Season 01 the run holds, or null for the one file.
     * @return array<mixed>|null The edit payload, or null when nothing was sent.
     */
    private function editSentFor(array $options, ?array $records = null, ?array $files = null, string $titlePath = 'C:/library/Series/Show'): ?array
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(false);
        $logger = $this->makeSilentLogger();

        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitlePath')->willReturn($titlePath);
        $titlePathResolver->method('getRelativePath')->willReturnCallback(
            static fn(string $path): string => str_replace($titlePath . '/', '', strtr($path, '\\', '/')),
        );

        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(
            new MediaInfoRecord(audioTracks: [
                new MediaInfoAudio(language: 'eng', languageNormalized: 'EN'),
                new MediaInfoAudio(language: 'zul', languageNormalized: 'ZU'),
            ]),
        ));

        $sent = null;
        $servarrProcessor = self::createStub(ServarrProcessor::class);
        $servarrProcessor->method('languageIds')->willReturn(self::SONARR_LANGUAGES);
        $servarrProcessor->method('getFilesByTitlePath')->willReturn($records ?? [
            $this->createArrFile(101, 'Season 01/Show - S01E01.mkv', []),
        ]);
        $servarrProcessor->method('editFiles')->willReturnCallback(function (string $path, array $changes) use (&$sent): array {
            $sent = $changes;
            return [['fileIds' => array_column($changes, 'id'), 'fields' => [], 'success' => true]];
        });

        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);
        $processor = new UpdateMediaManagerFileLanguages(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            $titlePathResolver,
            MediaManagerPorts::router($logger),
            new MediaManagerFileLanguageEditors(MediaManagerPorts::keyed(new ServarrTitleRecords($servarrProcessor, new ServarrLanguageMapper(new LanguageUtils())))),
            $mediainfoService,
            new MediaInfoAnalyzer(),
            self::createStub(DisplayUtils::class),
            $this->makeBatchLogPresenter($logger),
            $taskRunOptions,
            new LanguageUtils(),
        );

        $batch = new BatchContext(array_map(
            fn(string $name): TaskRunFile => $this->createTaskRunFile($titlePath . '/Season 01/' . $name),
            $files ?? ['Show - S01E01.mkv'],
        ));
        $processor->processBatch($batch);
        return $sent;
    }

    /** @return iterable<string, array{list<string>, list<string>, list<int>}> */
    public static function recordsByCase(): iterable
    {
        yield 'a record in another case is the file' => [['SHOW - s01e01.mkv'], ['Show - S01E01.mkv'], [101]];
        yield 'two files in two cases have a record each' => [['Show - S01E01.mkv', 'Show - s01e01.mkv'], ['Show - s01e01.mkv', 'Show - S01E01.mkv'], [102, 101]];
        yield 'a file in another case is not the record of the one beside it' => [['Show - S01E01.mkv'], ['Show - s01e01.mkv', 'Show - S01E01.mkv'], [101]];
    }

    /**
     * Each file takes the record of its own spelling.
     *
     * @param list<string> $records
     * @param list<string> $files
     * @param list<int> $sentIds
     */
    #[DataProvider('recordsByCase')]
    public function testEachFileTakesTheRecordSpelledAsItIs(array $records, array $files, array $sentIds): void
    {
        $arrFiles = [];
        foreach ($records as $position => $name) {
            $arrFiles[] = $this->createArrFile(101 + $position, 'Season 01/' . $name, []);
        }

        $sent = $this->editSentFor(['allow_partial_languages' => true], $arrFiles, $files);

        self::assertNotNull($sent);
        self::assertSame($sentIds, array_column($sent, 'id'));
    }

    public function testAFileWithAnUnmappableLanguageIsLeftAloneByDefault(): void
    {
        self::assertNull($this->editSentFor([]));
    }

    public function testSendingMappableLanguagesUpdatesTheFileWithThoseItCanName(): void
    {
        $sent = $this->editSentFor(['allow_partial_languages' => true]);

        self::assertSame([['id' => 101, 'fields' => ['languages' => [['id' => 1, 'name' => 'English']]]]], $sent);
    }

    /** Edit responses distinguish a projection, a metadata change, and a failed update. */
    #[DataProvider('editResponseCases')]
    public function testDryAndRealUpdatesKeepPerFileOutcomes(bool $dryRun, ?bool $success): void
    {
        $config = self::createStub(Config::class);
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn($dryRun);
        $config->method('runOptions')->willReturn($options);
        $logger = $this->makeSilentLogger();
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturn('C:/library/Show');
        $paths->method('getRelativePath')->willReturnCallback(static fn(string $path): string => basename($path));
        $mediainfo = self::createStub(MediaInfoService::class);
        $mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(
            new MediaInfoRecord(audioTracks: [new MediaInfoAudio(language: 'jpn', languageNormalized: 'JA')]),
        ));
        $servarr = $this->createMock(ServarrProcessor::class);
        $servarr->method('languageIds')->willReturn(self::SONARR_LANGUAGES);
        $servarr->method('getFilesByTitlePath')->willReturn([$this->createArrFile(101, 'episode.mkv', [['id' => 1, 'name' => 'English']]), $this->createArrFile(102, 'other.mkv', [['id' => 1, 'name' => 'English']])]);
        $servarr->expects(self::once())->method('editFiles')->with('C:/library/Show', [
            ['id' => 101, 'fields' => ['languages' => [['id' => 8, 'name' => 'Japanese']]]],
            ['id' => 102, 'fields' => ['languages' => [['id' => 8, 'name' => 'Japanese']]]],
        ])->willReturn($success === null ? null : [['fileIds' => [999, 101, 102], 'fields' => [], 'success' => $success]]);
        $task = new UpdateMediaManagerFileLanguages(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            $paths,
            MediaManagerPorts::router($logger),
            new MediaManagerFileLanguageEditors(MediaManagerPorts::keyed(new ServarrTitleRecords($servarr, new ServarrLanguageMapper(new LanguageUtils())))),
            $mediainfo,
            new MediaInfoAnalyzer(),
            self::createStub(DisplayUtils::class),
            $this->makeBatchLogPresenter($logger),
            new TaskRunOptions(),
            new LanguageUtils(),
        );
        $item = $this->createTaskRunFile('C:/library/Show/episode.mkv');
        $other = $this->createTaskRunFile('C:/library/Show/other.mkv');
        $batch = new BatchContext([$item, $other]);

        $task->processBatch($batch);

        (new \ReflectionProperty(\App\Tasks\Batch\Processors\AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, new BatchContext([]));
        $result = $task->processItem($this->createTaskRunFile('C:/library/Show/outside.mkv'));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertSame('Not part of the language update', $result->getValue()->report?->summary);
        self::assertSame('', $result->getMessage());
        self::assertSame(\App\Core\Models\LogLevel::Info, $result->getLogLevel());
        self::assertNull($result->getCategory());

        self::assertEquals($batch->getOutcome($item), $batch->getOutcome($other));
        $outcome = $batch->getOutcome($item);
        self::assertSame(
            [$success !== true, $success === true && $dryRun, $success === true && !$dryRun,
                $success === true && !$dryRun ? [MetadataChangeKind::MediaManagerFieldUpdated] : []],
            [$outcome?->isFailed(), $outcome?->wouldChange, $outcome?->changed,
                array_map(static fn($fact): MetadataChangeKind => $fact->kind, $outcome->metadataChanges ?? [])],
        );
    }

    /** @return array<string, array{bool, bool|null}> */
    public static function editResponseCases(): array
    {
        return ['preview' => [true, true], 'real' => [false, true], 'failed file' => [false, false],
            'failed preview' => [true, false], 'no response' => [false, null]];
    }

    /**
     * Each file is judged by what the media manager would record, the language list is read
     * once for the title, and the edit keeps a regional variant the record holds.
     *
     * @param list<array{string, string}> $tracks Each audio track's tag and normalized code.
     * @param list<array{id: int, name: string}> $record
     * @param list<array{id: int, name: string}>|null $sent
     */
    #[DataProvider('recordedLanguageCases')]
    public function testEachFileIsJudgedByWhatTheMediaManagerRecords(array $tracks, array $record, ?array $sent, string $summary): void
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $logger = $this->makeSilentLogger();
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturn('C:/library/Show');
        $paths->method('getRelativePath')->willReturnCallback(static fn(string $path): string => basename($path));
        $mediainfo = self::createStub(MediaInfoService::class);
        $mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(new MediaInfoRecord(
            audioTracks: array_map(static fn(array $track): MediaInfoAudio => new MediaInfoAudio(language: $track[0], languageNormalized: $track[1]), $tracks),
        )));
        $servarr = $this->createMock(ServarrProcessor::class);
        $servarr->expects(self::once())->method('languageIds')->willReturn(self::SONARR_LANGUAGES);
        $servarr->method('getFilesByTitlePath')->willReturn([$this->createArrFile(101, 'episode.mkv', $record), $this->createArrFile(102, 'other.mkv', $record)]);
        if ($sent === null) {
            $servarr->expects(self::never())->method('editFiles');
        } else {
            $servarr->expects(self::once())->method('editFiles')->with('C:/library/Show', [
                ['id' => 101, 'fields' => ['languages' => $sent]],
                ['id' => 102, 'fields' => ['languages' => $sent]],
            ])->willReturn([['fileIds' => [101, 102], 'fields' => [], 'success' => true]]);
        }
        $task = new UpdateMediaManagerFileLanguages(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            $paths,
            MediaManagerPorts::router($logger),
            new MediaManagerFileLanguageEditors(MediaManagerPorts::keyed(new ServarrTitleRecords($servarr, new ServarrLanguageMapper(new LanguageUtils())))),
            $mediainfo,
            new MediaInfoAnalyzer(),
            self::createStub(DisplayUtils::class),
            $this->makeBatchLogPresenter($logger),
            new TaskRunOptions(),
            new LanguageUtils(),
        );
        $item = $this->createTaskRunFile('C:/library/Show/episode.mkv');
        $other = $this->createTaskRunFile('C:/library/Show/other.mkv');
        $batch = new BatchContext([$item, $other]);

        $task->processBatch($batch);

        foreach ([$item, $other] as $file) {
            $outcome = $batch->getOutcome($file);
            self::assertNotNull($outcome);
            self::assertSame([$summary, $sent !== null, false], [$outcome->report?->summary, $outcome->changed, $outcome->isFailed()]);
        }
    }

    /** @return iterable<string, array{list<array{string, string}>, list<array{id: int, name: string}>, list<array{id: int, name: string}>|null, string}> */
    public static function recordedLanguageCases(): iterable
    {
        yield 'Bokmål that Sonarr records as Norwegian' => [[['nob', 'NB']], [['id' => 15, 'name' => 'Norwegian']], null, 'Main already has Norwegian'];
        yield 'Bokmål on an English record' => [[['nb', 'NB']], [['id' => 1, 'name' => 'English']], [['id' => 15, 'name' => 'Norwegian']], 'Set the language to Norwegian in Main'];
        yield 'Portuguese (Brazil) kept beside a new English' => [
            [['por', 'PT'], ['eng', 'EN']],
            [['id' => 33, 'name' => 'Portuguese (Brazil)']],
            [['id' => 1, 'name' => 'English'], ['id' => 33, 'name' => 'Portuguese (Brazil)']],
            'Set the language to Portuguese, English in Main',
        ];
        yield 'Portuguese where the record has none' => [[['por', 'PT']], [['id' => 1, 'name' => 'English']], [['id' => 18, 'name' => 'Portuguese']], 'Set the language to Portuguese in Main'];
    }

    /**
     * A run can hold the copy alone, such as one that leaves the files of an earlier run out. The
     * record is the tracked file's, which is on the disk all the same, so nothing is sent for it.
     */
    public function testACopyInAnotherCaseTakesNoRecordOfTheFileBesideIt(): void
    {
        $root = $this->createTemporaryDirectory('languages-case');
        mkdir($root . '/Season 01');
        if (!CaseSensitiveFolder::make($root . '/Season 01')) {
            self::markTestSkipped('This host makes no case-sensitive folder.');
        }
        file_put_contents($root . '/Season 01/Show - S01E01.mkv', 'tracked');
        file_put_contents($root . '/Season 01/show - s01e01.mkv', 'copy');
        file_put_contents($root . '/Season 01/show - s01e02.mkv', 'spelled otherwise by Sonarr');

        $sent = $this->editSentFor(
            ['allow_partial_languages' => true],
            [$this->createArrFile(101, 'Season 01/Show - S01E01.mkv', []), $this->createArrFile(102, 'Season 01/Show - S01E02.mkv', [])],
            ['show - s01e01.mkv', 'show - s01e02.mkv'],
            $root,
        );

        self::assertNotNull($sent);
        self::assertSame([102], array_column($sent, 'id'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\User\Find;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V346VideoBitrateFigures;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\LiveFileSnapshotRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Filter\FilterSqlCompiler;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;
use App\MediaProcessing\Subtitles\Embedding\SidecarSubtitleScanner;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\TrackLabels;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Facts\ScopedLiveFiles;
use App\Tasks\Facts\SubtitleFiles;
use App\Tasks\User\Find\FindInterlacedVideos;
use App\Tasks\User\Find\FindLowBitrateForResolution;
use App\Tasks\User\Find\FindTracksLongerThanVideo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\ProvidesBatchLogPresenter;
use Tests\Support\MigrationStates;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Each MediaInfo finder's search query, run on the migrated schema, keeps every file its
 * per-file check matches and leaves out the files the check cannot match.
 *
 * The per-file check reads the rows back through the repository, so both sides read the same
 * stored values, trimming and language normalization included.
 */
final class FinderSearchQueryTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ProvidesBatchLogPresenter;

    private string $directory;
    private MainDatabase $mainDatabase;
    private SqliteConnection $db;
    private MediaInfoRepository $repository;
    private LanguageUtils $languages;

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('finder-search-query');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->directory);
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $this->mainDatabase->getDb();
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached', LogLevel::Debug));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured', LogLevel::Debug));
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $library, self::createStub(LoggerInterface::class), $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        $logger = self::createStub(LoggerInterface::class);
        $this->repository = new MediaInfoRepository($this->mainDatabase, $logger, new ResultHandler($logger), new SqliteRunnerFactory(), self::createStub(ScanExclusionPolicyFactory::class));
        $this->languages = new LanguageUtils();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase->close();
    }

    /**
     * Each finder with the run options it is tried under, and the files its query keeps.
     *
     * @return iterable<string, array{class-string<AbstractBatchProcessor>, array<string, mixed>, list<string>}>
     */
    public static function finders(): iterable
    {
        yield 'tracks longer than video' => [FindTracksLongerThanVideo::class, [], ['long-audio.mkv', 'long-audio.mp4', 'long-both.mkv', 'long-subtitle.mkv']];
        yield 'tracks longer than video, audio and subtitles' => [FindTracksLongerThanVideo::class, ['tracks_to_compare' => 'both'], ['long-audio.mkv', 'long-audio.mp4', 'long-both.mkv', 'long-subtitle.mkv']];
        yield 'tracks longer than video, audio' => [FindTracksLongerThanVideo::class, ['tracks_to_compare' => 'audio'], ['long-audio.mkv', 'long-audio.mp4', 'long-both.mkv']];
        yield 'tracks longer than video, subtitles' => [FindTracksLongerThanVideo::class, ['tracks_to_compare' => 'subtitles'], ['long-both.mkv', 'long-subtitle.mkv']];
        yield 'interlaced videos' => [FindInterlacedVideos::class, [], ['scan-interlaced.ts', 'scan-mbaff.mkv', 'scan-mixed.mpg', 'scan-padded.ts']];
        yield 'interlaced videos without mixed' => [FindInterlacedVideos::class, ['include_mixed' => false], ['scan-interlaced.ts', 'scan-mbaff.mkv', 'scan-padded.ts']];
        yield 'low bitrate for resolution' => [FindLowBitrateForResolution::class, [], ['rate-avc-low.mkv', 'rate-copied-low.mkv', 'rate-estimated-low.mkv', 'rate-far-high.mkv', 'rate-hevc-low.mkv', 'rate-sized-low.mkv', 'rate-small-low.mkv']];
        yield 'low bitrate for resolution, figures moved' => [FindLowBitrateForResolution::class, ['lowest_1080p_mbps' => 3.0, 'hevc_share' => 100], ['rate-copied-low.mkv', 'rate-estimated-low.mkv', 'rate-far-high.mkv', 'rate-sized-low.mkv', 'rate-small-low.mkv']];
    }

    /**
     * @param class-string<AbstractBatchProcessor> $class
     * @param array<string, mixed> $options
     * @param list<string> $kept
     */
    #[DataProvider('finders')]
    public function testTheQueryKeepsEveryFileTheCheckMatches(string $class, array $options, array $kept): void
    {
        $this->seedLibrary();
        $task = $this->task($class, $options, []);

        self::assertSame(SearchMode::QUERY, $task->getDefaultSearchMode());
        $queried = $this->queried($task);
        $matched = $this->matched($task);

        self::assertSame([], array_values(array_diff($matched, $queried)), 'The query keeps every file the per-file check matches.');
        self::assertSame($this->paths($kept), $queried);
        self::assertSame($queried, $matched, 'The per-file check matches every file the query keeps.');
    }

    /** The run's folders, extensions and the deleted rows narrow every finder's query alike. */
    public function testTheRunScopeNarrowsTheQuery(): void
    {
        $this->seedLibrary();

        $everything = $this->queried($this->task(FindTracksLongerThanVideo::class, [], []));
        $mkvOnly = $this->queried($this->task(FindTracksLongerThanVideo::class, [], ['include_extensions' => ['mkv']]));
        $mp4LeftOut = $this->queried($this->task(FindTracksLongerThanVideo::class, [], ['exclude_extensions' => ['mp4']]));
        $libraryFolder = $this->queried($this->task(FindTracksLongerThanVideo::class, [], ['directories' => [$this->directory . '/library']]));
        $otherFolder = $this->queried($this->task(FindTracksLongerThanVideo::class, [], ['directories' => [$this->directory . '/elsewhere']]));

        self::assertContains($this->path('long-audio.mp4'), $everything);
        self::assertNotContains($this->path('long-audio-deleted.mkv'), $everything);
        self::assertSame($this->paths(['long-audio.mkv', 'long-both.mkv', 'long-subtitle.mkv']), $mkvOnly);
        self::assertSame($mkvOnly, $mp4LeftOut);
        self::assertSame($everything, $libraryFolder);
        self::assertSame([], $otherFolder);
    }

    /**
     * A run of Find Interlaced Videos over the library reads only the files its query lists, and
     * MediaInfo gives an HEVC video no scan type, so the query never lists one. The run's closing
     * line says how many HEVC videos with a picture in the run's folders it did not check and why,
     * so a run that found no interlaced video never reads as if every video was checked. A run that
     * read every file, as a walk does, listed each HEVC video under Blocked and adds nothing, and so
     * does a run of named files.
     */
    public function testALibraryRunOfFindInterlacedVideosSaysHowManyHevcVideosItCouldNotCheck(): void
    {
        $this->seedLibrary();
        $this->seedFile('scan-hevc.mp4', videos: [['format' => 'HEVC', 'width' => 3840, 'height' => 2160]]);
        $this->seedFile('scan-hevc-deleted.mkv', videos: [['format' => 'HEVC', 'width' => 1920, 'height' => 1080]], deleted: true);

        $queryRun = $this->task(FindInterlacedVideos::class, [], ['run_all' => true]);
        self::assertInstanceOf(FindInterlacedVideos::class, $queryRun);
        $this->runOn($queryRun, $this->queried($queryRun));
        self::assertSame('3 HEVC videos were not checked, because MediaInfo does not say whether an HEVC video is interlaced.', $queryRun->closingNote());
        self::assertTrue($queryRun->leftScopeUnchecked(), 'A run that left HEVC videos unchecked covered less than it was asked to.');

        $mkvOnly = $this->task(FindInterlacedVideos::class, [], ['run_all' => true, 'include_extensions' => ['mkv']]);
        self::assertInstanceOf(FindInterlacedVideos::class, $mkvOnly);
        $this->runOn($mkvOnly, $this->queried($mkvOnly));
        self::assertSame('2 HEVC videos were not checked, because MediaInfo does not say whether an HEVC video is interlaced.', $mkvOnly->closingNote());

        $walk = $this->task(FindInterlacedVideos::class, [], ['run_all' => true]);
        self::assertInstanceOf(FindInterlacedVideos::class, $walk);
        $this->matched($walk);
        self::assertSame('', $walk->closingNote(), 'A run that read every HEVC video listed each one under Blocked.');
        self::assertFalse($walk->leftScopeUnchecked());

        $elsewhere = $this->task(FindInterlacedVideos::class, [], ['directories' => [$this->directory . '/elsewhere']]);
        self::assertInstanceOf(FindInterlacedVideos::class, $elsewhere);
        self::assertSame('', $elsewhere->closingNote());

        $named = $this->task(FindInterlacedVideos::class, [], ['files' => [$this->path('scan-interlaced.ts')]]);
        self::assertInstanceOf(FindInterlacedVideos::class, $named);
        $this->runOn($named, [$this->path('scan-interlaced.ts')]);
        self::assertSame('', $named->closingNote(), 'A run of named files checks only them.');
    }

    /** @param list<string> $paths */
    private function runOn(AbstractBatchProcessor $task, array $paths): void
    {
        $task->processBatch(new BatchContext(array_map(static fn(string $path): TaskRunFile => new TaskRunFile($path), $paths)));
    }

    private function seedLibrary(): void
    {
        mkdir($this->directory . '/library');

        $this->seedFile('audio-small.mkv', audios: [['format' => 'AAC', 'stream_size' => 300], ['format' => 'AAC', 'stream_size' => 200]]);
        $this->seedFile('two-audio-song.mp3', audios: [['format' => 'MPEG Audio'], ['format' => 'MPEG Audio']]);
        $this->seedFile('two-audio-deleted.mkv', audios: [['format' => 'AAC'], ['format' => 'AAC']], deleted: true);

        $this->seedFile('audio-two.mkv', audios: [['format' => 'AAC', 'language' => 'ja'], ['format' => 'AAC', 'language' => 'en', 'title' => 'Dub']]);
        $this->seedFile('audio-commentary.mkv', audios: [['format' => 'AAC', 'language' => 'en'], ['format' => 'AAC', 'language' => 'en', 'title' => 'Director COMMENTARY']]);

        $this->seedFile('long-audio.mkv', videos: [['format' => 'HEVC', 'duration' => 100.0], ['format' => 'HEVC', 'duration' => 50.0]], audios: [['format' => 'AAC', 'language' => 'en', 'duration' => 115.0]]);
        $this->seedFile('long-subtitle.mkv', videos: [['format' => 'HEVC', 'duration' => 100.0]], audios: [['format' => 'AAC', 'language' => 'en', 'duration' => 100.0]], texts: [['format' => 'UTF-8', 'language' => 'en', 'duration' => 140.0]]);
        $this->seedFile('long-both.mkv', videos: [['format' => 'HEVC', 'duration' => 100.0]], audios: [['format' => 'AAC', 'language' => 'en', 'duration' => 125.0]], texts: [['format' => 'UTF-8', 'language' => 'en', 'duration' => 135.0]]);
        $this->seedFile('long-audio.mp4', videos: [['format' => 'AVC', 'duration' => 100.0]], audios: [['format' => 'AAC', 'language' => 'en', 'duration' => 120.0]]);
        $this->seedFile('long-audio-deleted.mkv', videos: [['format' => 'HEVC', 'duration' => 100.0]], audios: [['format' => 'AAC', 'language' => 'en', 'duration' => 130.0]], deleted: true);
        $this->seedFile('long-within.mkv', videos: [['format' => 'HEVC', 'duration' => 100.0]], audios: [['format' => 'AAC', 'language' => 'en', 'duration' => 110.0]]);
        $this->seedFile('long-no-video-duration.mkv', videos: [['format' => 'HEVC']], audios: [['format' => 'AAC', 'language' => 'en', 'duration' => 500.0]]);

        $this->seedFile('scan-interlaced.ts', videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'scan_type' => 'Interlaced']]);
        $this->seedFile('scan-mbaff.mkv', videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'scan_type' => 'MBAFF']]);
        $this->seedFile('scan-padded.ts', videos: [['format' => 'MPEG Video', 'width' => 720, 'height' => 480, 'scan_type' => ' interlaced ']]);
        $this->seedFile('scan-mixed.mpg', videos: [['format' => 'MPEG Video', 'width' => 720, 'height' => 576, 'scan_type' => 'Mixed']]);
        $this->seedFile('scan-progressive.mkv', videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'scan_type' => 'Progressive']]);
        $this->seedFile('scan-cover.mkv', videos: [
            ['format' => 'JPEG', 'width' => 600, 'height' => 900, 'frame_count' => 1, 'scan_type' => 'Interlaced', 'stream_order' => 0],
            ['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'scan_type' => 'Progressive', 'stream_order' => 1],
        ]);
        $this->seedFile('scan-deleted.ts', videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'scan_type' => 'Interlaced']], deleted: true);

        $this->seedFile('rate-avc-low.mkv', videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'bit_rate' => 5_000_000]]);
        $this->seedFile('rate-avc-enough.mkv', videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'bit_rate' => 6_000_000]]);
        $this->seedFile('rate-hevc-low.mkv', videos: [['format' => 'HEVC', 'width' => 1920, 'height' => 800, 'bit_rate' => 4_000_000]]);
        $this->seedFile('rate-hevc-enough.mkv', videos: [['format' => 'HEVC', 'width' => 1920, 'height' => 1080, 'bit_rate' => 4_600_000]]);
        $this->seedFile('rate-sized-low.mkv', videos: [['format' => 'AVC', 'width' => 1280, 'height' => 720, 'stream_size' => 25_000_000, 'duration' => 100.0]]);
        $this->seedFile('rate-estimated-low.mkv', general: ['overall_bit_rate' => 2_640_000], videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080]], audios: [['format' => 'AC-3', 'bit_rate' => 640_000]]);
        $this->seedFile('rate-estimated-enough.mkv', general: ['overall_bit_rate' => 20_000_000], videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080]], audios: [['format' => 'AC-3', 'bit_rate' => 640_000]]);
        $this->seedFile('rate-unknown.mkv', videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080]]);
        // A track figure far from the file's: the target of a short clip, and a source's statistics tags.
        $this->seedFile('rate-far-low.mkv', general: ['overall_bit_rate' => 16_240_000], videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'bit_rate' => 4_000_000]], audios: [['format' => 'AAC', 'bit_rate' => 128_000]]);
        $this->seedFile('rate-far-high.mkv', general: ['overall_bit_rate' => 3_000_000], videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'bit_rate' => 9_000_000]], audios: [['format' => 'AAC', 'bit_rate' => 128_000]]);
        // The target of a short clip whose audio has no bitrate, which counts as video, and a second
        // picture stream, which keeps the track's own figure.
        $this->seedFile('rate-far-no-audio-rate.mkv', general: ['overall_bit_rate' => 16_240_000], videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'bit_rate' => 4_000_000]], audios: [['format' => 'AAC']]);
        $this->seedFile('rate-two-pictures.mkv', general: ['overall_bit_rate' => 9_000_000], videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'bit_rate' => 7_000_000, 'stream_order' => 0], ['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'stream_order' => 1]], audios: [['format' => 'AC-3', 'bit_rate' => 640_000]]);
        $this->seedFile('rate-small-low.mkv', videos: [['format' => 'AVC', 'width' => 640, 'height' => 360, 'frame_rate' => 25.0, 'bit_rate' => 300_000]]);
        // An ffmpeg encode that kept its mkvmerge source's statistics tags, as MediaInfo 24.01 read it.
        $this->seedFile('rate-copied-low.mkv', general: ['format' => 'Matroska', 'encoded_application' => 'Lavf60.16.100', 'overall_bit_rate' => 2_117_488], videos: [['format' => 'AVC', 'width' => 1920, 'height' => 1080, 'bit_rate' => 9_000_000, 'stream_size' => 23_057_744]], audios: [['format' => 'AAC', 'bit_rate' => 448_000, 'stream_size' => 3_363_584]]);
        $this->seedFile('one-audio.mkv', audios: [['format' => 'AAC', 'language' => 'ja']]);
        $this->seedFile('silent.mkv', videos: [['format' => 'HEVC']]);
        // Each video track's figure, as the step that added it stores it for a library read before it.
        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue((new V346VideoBitrateFigures())->apply($this->db, new SchemaDdlOperations($this->mainDatabase, $logger), $logger)->isSuccess());
    }

    /**
     * One live or deleted file of 1,000 bytes with its MediaInfo rows, each row given by its
     * columns and stored as written, so padding a scan kept stays. A track's normalized
     * language is the parser's.
     *
     * @param array<string, int|float|string> $general
     * @param list<array<string, int|float|string>> $videos
     * @param list<array<string, int|float|string>> $audios
     * @param list<array<string, int|float|string>> $texts
     */
    private function seedFile(string $name, array $general = [], array $videos = [], array $audios = [], array $texts = [], bool $deleted = false): void
    {
        $path = $this->path($name);
        file_put_contents($path, str_repeat('x', 1000));
        $id = $this->insert('media_files', [
            'file_path' => $path,
            'filename' => $name,
            'file_extension' => pathinfo($name, PATHINFO_EXTENSION),
            'file_size' => 1000,
            'file_mtime' => 1,
            'created_at' => '2026-11-01 00:00:00',
            ...($deleted ? ['deleted_at' => '2026-11-01 00:00:00'] : []),
        ]);
        $this->ids[$path] = $id;

        $this->insert('mediainfo_general_tracks', [...$general, 'media_file_id' => $id, 'source_mtime' => 1, 'source_size' => 1000]);
        foreach (['mediainfo_video_tracks' => $videos, 'mediainfo_audio_tracks' => $audios, 'mediainfo_text_tracks' => $texts] as $table => $tracks) {
            foreach ($tracks as $track) {
                $language = $track['language'] ?? null;
                $normalized = $this->languages->normalizeToIso2(is_string($language) ? $language : null);
                $this->insert($table, [...$track, 'media_file_id' => $id, ...($normalized === null ? [] : ['language_normalized' => $normalized])]);
            }
        }
    }

    /** @param array<string, int|float|string> $columns */
    private function insert(string $table, array $columns): int
    {
        $names = array_keys($columns);
        $statement = $this->db->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $names),
            implode(', ', array_map(static fn(string $column): string => ':' . $column, $names)),
        ));
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($columns as $column => $value) {
            $statement->bindValue(':' . $column, $value);
        }
        self::assertNotFalse($statement->execute(), $this->db->lastErrorMsg());

        return $this->db->lastInsertRowID();
    }

    /**
     * The finder with every constructor argument it takes, the stored MediaInfo behind its
     * service and the run's options behind its search query.
     *
     * @param class-string<AbstractBatchProcessor> $class
     * @param array<string, mixed> $options
     * @param array<string, mixed> $run
     */
    private function task(string $class, array $options, array $run): AbstractBatchProcessor
    {
        $runOptions = RunOptionsFactory::with($run);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            function (TaskRunFile $file): Result {
                $record = $this->repository->findRecordByMediaFileId($this->ids[$file->getRealPath()])->getValue();

                return $record === null ? Result::invalidMetadataFailure('No record') : Result::successWithObject($record);
            },
        );
        $logger = self::createStub(LoggerInterface::class);
        $languages = new LanguageUtils();
        $byType = [
            Config::class => $config,
            LoggerInterface::class => $logger,
            ResultHandler::class => new ResultHandler($logger),
            MediaInfoService::class => $service,
            ByteFormatter::class => new ByteFormatter(),
            DisplayUtils::class => self::createStub(DisplayUtils::class),
            \App\Tasks\Logging\BatchLogPresenter::class => $this->silentBatchLogPresenter(),
            TaskRunOptions::class => $taskRunOptions,
            LanguageUtils::class => $languages,
            LanguageMatcher::class => new LanguageMatcher($languages),
            SubtitleFiles::class => new SubtitleFiles(new SidecarSubtitleScanner(), new SubtitleNameParser($languages)),
            TrackLabels::class => new TrackLabels($languages),
            LiveFileQuery::class => new LiveFileQuery($runOptions, new QueryPathFilter()),
            ScopedLiveFiles::class => new ScopedLiveFiles(
                new LiveFileQuery($runOptions, new QueryPathFilter()),
                new LiveFileSnapshotRepository($this->mainDatabase, $logger, new SqliteRunnerFactory()),
                new FilterSqlCompiler(new LanguageMatcher($languages)),
                $runOptions,
            ),
        ];
        $constructor = (new \ReflectionClass($class))->getConstructor();
        self::assertNotNull($constructor);
        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            self::assertArrayHasKey($type->getName(), $byType, $class . ' takes a ' . $type->getName());
            $arguments[] = $byType[$type->getName()];
        }

        return new $class(...$arguments);
    }

    /** @return list<string> */
    private function queried(AbstractBatchProcessor $task): array
    {
        $query = $task->getSearchQuery();
        self::assertNotNull($query);
        $statement = $this->db->prepare($query->sql);
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $paths = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertIsString($row['file_path']);
            $paths[] = $row['file_path'];
        }
        sort($paths);

        return $paths;
    }

    /** @return list<string> The live files the per-file check matches. */
    private function matched(AbstractBatchProcessor $task): array
    {
        $files = [];
        foreach ($this->ids as $path => $id) {
            if ($this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = ' . $id) === null) {
                $files[] = new TaskRunFile($path);
            }
        }
        $batch = new BatchContext($files);
        $task->processBatch($batch);
        $matched = [];
        foreach ($files as $file) {
            if ($batch->getOutcome($file)?->matched === true) {
                $matched[] = $file->getRealPath();
            }
        }
        sort($matched);

        return $matched;
    }

    private function path(string $name): string
    {
        return $this->directory . '/library/' . $name;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private function paths(array $names): array
    {
        $paths = array_map($this->path(...), $names);
        sort($paths);

        return $paths;
    }
}

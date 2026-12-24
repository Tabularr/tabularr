<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\EntryPartStacks;
use App\Library\Identity\FilmPartStacks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\PartsReadAgain;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\MediaPartParser;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\LibraryScanOptions;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Splitting\BlackScreenDetector;
use App\MediaProcessing\Splitting\MediaSplitter;
use App\MediaProcessing\Splitting\SplitEpisodeResolver;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\SeedsAQueryPrefilterLibrary;
use Tests\Support\ToolPaths;

/** The search query keeps every file the identity chain links to two or more episodes. */
final class SplitMultiEpisodeFileSearchQueryTest extends TestCase
{
    use SeedsAQueryPrefilterLibrary;

    private const string SPLIT_RANGE_PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i';

    /** @var array<string, int> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->createPrefilterLibrary();
        $names = ['range' => 'Show - S01E01-E02.mkv', 'single' => 'Show - S01E03.mkv', 'unnumbered' => 'Show - Pilot.mkv'];
        foreach ([0, 1, 2, 3] as $entries) {
            foreach ([1, null] as $season) {
                foreach ($names as $kind => $name) {
                    if ($entries === 0 && $kind === 'range') {
                        continue;
                    }
                    $this->files["{$entries} entries season " . var_export($season, true) . " {$kind}"] = $this->seedEpisodeFile(count($this->files) . '/' . $name, $entries, $season);
                }
            }
        }
    }

    protected function tearDown(): void
    {
        $this->closePrefilterLibrary();
    }

    public function testTheQueryKeepsEveryFileTheCheckActsOn(): void
    {
        $task = $this->task();

        $counts = $this->assertQueryKeepsEveryActedOnFile(
            $task->getSearchQuery(),
            $this->files,
            fn(string $path) => $task->processItem($this->taskRunFile($path)),
            'The file holds',
        );

        self::assertSame([12, 12], [$counts['acted'], $counts['selected']]);
    }

    /** A file the chain links to no entry is split only by a run that names it, which parses its name. */
    public function testAFileTheChainDoesNotKnowIsLeftToTheFileNameParseOfANamedRun(): void
    {
        $id = $this->seedEpisodeFile('unlinked/Show - S01E04-E05.mkv', 0, 1);
        $path = $this->prefilterFilePath($id);
        $outcome = $this->task()->processItem($this->taskRunFile($path));

        self::assertSame([false, false], [
            str_starts_with(self::summaryOf($outcome), 'The file holds'),
            in_array($path, $this->prefilterSelection($this->task()->getSearchQuery()), true),
        ]);
    }

    public function testTheTaskFindsItsFilesWithItsQuery(): void
    {
        self::assertSame(SearchMode::QUERY, $this->task()->getDefaultSearchMode());
    }

    private function seedEpisodeFile(string $name, int $entries, ?int $season): int
    {
        $id = $this->seedPrefilterFile($name, static fn(int $id): MediaInfoRecord => new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, duration: 2640.0),
        ));
        $row = $this->prefilterDb->querySingle("SELECT mi.id AS item, mi.media_title_id AS title FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.id = {$id}", true);
        self::assertIsArray($row);
        $item = RowCast::int($row['item']);
        $title = RowCast::int($row['title']);
        $number = $season === null ? 'NULL' : (string) $season;
        $now = '2026-11-21 10:00:00';
        $this->prefilterDb->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ({$title}, {$number}, '{$now}', '{$now}')");
        $volume = $this->prefilterDb->lastInsertRowID();
        for ($position = 1; $position <= $entries; $position++) {
            $this->prefilterDb->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES ({$volume}, {$title}, {$position}, 'Part {$position}', '{$now}', '{$now}')");
            $entry = $this->prefilterDb->lastInsertRowID();
            $this->prefilterDb->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entry}, {$item}, {$title}, {$position}, '{$now}')");
        }

        return $id;
    }

    /** A file with the identity the run resolves for it, read from the seeded chain. */
    private function taskRunFile(string $path): TaskRunFile
    {
        $logger = self::createStub(LoggerInterface::class);
        $files = new MediaFileRepository($this->prefilterDatabase, $logger, new SqliteRunnerFactory());
        $file = new TaskRunFile($path);
        $file->setDbIdentityResolver(static function () use ($files, $path): ?array {
            $row = $files->findLiveFileByPath($path)->getValue();

            return $row === null ? null : TaskRunFile::identityFromRow($row)->getValue();
        });

        return $file;
    }

    private function task(): SplitMultiEpisodeFile
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $commands = self::createStub(CommandRunner::class);
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize([]);

        return new SplitMultiEpisodeFile(
            $config,
            $logger,
            $resultHandler,
            $this->prefilterMediaInfoService(),
            new MediaSplitter(
                new SplitSegmentNamer(),
                $commands,
                $resultHandler,
                $logger,
                ToolPaths::offPath(),
                FileTransferFactory::sameDevice(),
                OutputTempPaths::alwaysReturning('/unused/.tmp/source.mkv'),
                namePolicy: FixedLongNameConfig::policy(),
                partWriter: \Tests\Support\SplitPartWriterFactory::plain(),
                exactCutter: \Tests\Support\ExactCutterFactory::unread(),
                trackProperties: \Tests\Support\TrackPropertiesFactory::none(),
                partLines: \Tests\Support\KeyframePartLinesFactory::none(),
                leadingPictures: \Tests\Support\LeadingPicturesFactory::none(),
            ),
            \Tests\Support\SplitCutFinderFactory::with(new BlackScreenDetector($commands, $resultHandler, $logger, ToolPaths::offPath())),
            $this->resolver($logger),
            new SplitSegmentNamer(),
            self::createStub(TrashPathProvider::class),
            $taskOptions,
            self::createStub(StagedOutputInstaller::class),
            LiveFileQueryFactory::create(),
            \Tests\Support\SplitSubtitleCutters::under(sys_get_temp_dir()),
            self::createStub(\App\MediaProcessing\Splitting\SplitSidecarRows::class),
            self::createStub(\App\Tasks\Staging\StagedOutputHolder::class),
            \Tests\Support\SidecarFilesFactory::findingNothing(),
            new \App\Tasks\Plans\TaskPlanRegistry(),
            \Tests\Support\SeriesEpisodeLengths::unknown(),
            \Tests\Support\ExactCutterFactory::unread(),
        );
    }

    /** The production resolver over the seeded chain, parsing a file name the chain does not know. */
    private function resolver(LoggerInterface $logger): SplitEpisodeResolver
    {
        $identity = new MediaIdentityRepository($this->prefilterDatabase, $logger, new SqliteRunnerFactory());
        $kinds = self::createStub(MediaTypeClassifier::class);
        $kinds->method('getMediaKind')->willReturn(MediaKind::fromPathType('series'));
        $options = self::createStub(LibraryOptionsFactory::class);
        $options->method('create')->willReturn(new LibraryScanOptions(self::SPLIT_RANGE_PATTERN));

        return new SplitEpisodeResolver(
            $identity,
            new MediaItemIdentityResolver(
                $identity,
                $kinds,
                new MediaKindEntryParsers(new SeriesEntryParser(new EpisodeParserFactory($logger), $options, self::createStub(LibraryRegistry::class), self::createStub(TitlePathResolver::class), $logger)),
                new FilmFileRoleParser(),
                new FilmPartStacks($identity, new FilmFileRoleParser(), new MediaPartParser(), new PartsReadAgain($identity, new MediaPartParser(), $logger), $logger),
                new EntryPartStacks($identity, new MediaPartParser(), new PartsReadAgain($identity, new MediaPartParser(), $logger), $logger),
                $logger,
            ),
            $logger,
        );
    }
}

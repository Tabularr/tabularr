<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Files\MediaFileRepository;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\MediaManagerFiles;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Find\FindUntrackedEpisodeFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\CaseSensitiveFolder;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsTaskFacts;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * FindUntrackedEpisodeFiles compares every video file under a series title path
 * against the RelativePaths Sonarr knows about. The decision is
 * `if (!isset($knownLookup[$relativePath]))` in beforeBatch(): a video whose
 * relative path is absent from Sonarr's set is flagged as a match; a known one is
 * left untouched; a non-video is never considered; and a non-series title path is
 * skipped wholesale (this finder is Sonarr-specific). An untracked video whose episode
 * also has a tracked file names that file in its report and its Tracked File value.
 */
final class FindUntrackedEpisodeFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    use \Tests\Support\Logging\AssertsNormalLogs;

    use AssertsResults;
    use BuildsTaskFacts;
    private \Tests\Support\Logging\SpyLogger $logger;

    /** @var list<array{int, ?int, array<string, mixed>}> The file id, group and values of each recorded result. */
    private array $recorded = [];
    private function silentPresenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );

        return new BatchLogPresenter($logger, self::createStub(ProcessState::class));
    }

    /** @param array<string, mixed> $options */
    private function runOptions(array $options): TaskRunOptions
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        return $runOptions;
    }

    /** The built-in extension groups, so `@video` expands as it does on a fresh install. */
    private function extensionGroups(): ExtensionGroupService
    {
        $groups = self::createStub(ExtensionGroupService::class);
        $groups->method('getMergedGroups')->willReturn(ExtensionGroupDefaults::merge([]));
        return $groups;
    }

    /**
     * Runs one title batch through processBatch(), with the index rows `$index` describes.
     *
     * @param list<string> $paths
     * @param array<string, string> $relativePathByRealPath
     * @param list<string> $knownRelativePaths
     * @param array<string, mixed> $options
     * @param array<string, array{id: int, item: int, entries: string}> $index The live row of each indexed path.
     * @param Result<list<string>>|null $known The media manager's answer, or null for `$knownRelativePaths`.
     */
    private function runBatch(
        array $paths,
        array $relativePathByRealPath,
        array $knownRelativePaths,
        ?MediaKind $mediaKind = MediaKind::Series,
        array $options = [],
        ?MediaManagerPathContexts $contexts = null,
        array $index = [],
        ?Result $known = null,
        string $titlePath = '/library/Show',
    ): BatchContext {
        $contexts ??= MediaManagerPorts::pathContexts();
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('getFileTimeLimitSeconds')->willReturn(0);
        $masterOptions->method('isRemoveTempTracks')->willReturn(false);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitlePath')->willReturn($titlePath);
        $titlePathResolver->method('getRelativePath')->willReturnCallback(
            static fn(string $p): string => $relativePathByRealPath[$p] ?? $p,
        );

        $classifier = self::createStub(MediaTypeClassifier::class);
        $classifier->method('getMediaKind')->willReturn($mediaKind);

        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getKnownFilePathsByTitlePath')->willReturn($known ?? Result::successWithArray($knownRelativePaths));

        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveFileByPath')->willReturnCallback(FileRowLookup::answering(static fn(string $p): ?array => isset($index[$p])
            ? ['media_file_id' => $index[$p]['id'], 'media_item_id' => $index[$p]['item'], 'media_entry_ids' => $index[$p]['entries']]
            : null));
        $files->method('findLiveFilesOfIdentity')->willReturnCallback(static function (int $item) use ($index): Result {
            $own = [];
            foreach ($index as $row) {
                $own = $row['item'] === $item ? self::ids($row['entries']) : $own;
            }
            $rows = [];
            foreach ($index as $path => $row) {
                $shared = array_values(array_intersect($own, self::ids($row['entries'])));
                if ($shared !== []) {
                    $rows[] = ['id' => $row['id'], 'file_path' => $path, 'entry_ids' => $shared];
                }
            }
            return Result::successWithArray($rows);
        });

        $logger = $this->logger = new \Tests\Support\Logging\SpyLogger();
        $task = new FindUntrackedEpisodeFiles(
            $config,
            $logger,
            new ResultHandler($logger),
            new MediaManagerFiles(
                new MediaManagerPathRouter($contexts, self::createStub(LoggerInterface::class)),
                new MediaManagerFileReaders(MediaManagerPorts::keyed(MediaManagerPorts::servarrRecords($servarr))),
                $contexts,
            ),
            self::libraryLookups($titlePathResolver, $classifier, $files, extensionGroupService: $this->extensionGroups()),
            self::createStub(DisplayUtils::class),
            $this->silentPresenter(),
            $this->runOptions($options),
        );

        $items = [];
        foreach ($paths as $path) {
            $item = new TaskRunFile($path);
            $id = $index[$path]['id'] ?? null;
            $item->setDbIdentityResolver(static fn(): ?array => $id === null ? null : ['media_file_id' => $id]);
            $items[] = $item;
        }
        $batch = new BatchContext($items);
        $results = self::createStub(TaskResultRepository::class);
        $results->method('linkFile')->willReturnCallback($this->captureFile(...));
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('updateResultColumns')->willReturn(Result::successWithInt(1));
        $batch->setResultRecorder(new TaskResultRecorder($results, $jobs, self::createStub(LoggerInterface::class), 82));
        $task->processBatch($batch);
        return $batch;
    }

    /** @return list<int> */
    private static function ids(string $json): array
    {
        return array_values(array_map(Cast::toInt(...), Json::decodeArrayOrEmpty($json)));
    }

    /**
     * Retains one recorded file result.
     *
     * @param array<string, mixed> $values
     * @return Result<int>
     */
    private function captureFile(int $job, int $file, ?int $group, array $values): Result
    {
        $this->recorded[] = [$file, $group, $values];
        return Result::successWithInt(1);
    }

    private function itemAt(BatchContext $batch, string $path): TaskRunFile
    {
        foreach ($batch->getTaskRunFiles() as $item) {
            if ($item->getRealPath() === $path) {
                return $item;
            }
        }
        self::fail("item $path not in batch");
    }

    private const string KNOWN = '/library/Show/Season 01/Show S01E01.mkv';
    private const string ORPHAN = '/library/Show/Season 01/Show S01E99.mkv';

    public function testANonVideoDoesNotHideALaterOrphan(): void
    {
        $subtitle = '/library/Show/Season 01/Show S01E99.srt';
        $batch = $this->runBatch(
            [$subtitle, self::ORPHAN],
            [self::ORPHAN => 'Season 01/Show S01E99.mkv'],
            ['Season 01/Show S01E01.mkv'],
        );

        self::assertSame(ItemResolution::Skipped, $batch->getOutcome($this->itemAt($batch, $subtitle))?->resolution);
        self::assertTrue($batch->getOutcome($this->itemAt($batch, self::ORPHAN))?->matched);
    }

    public function testOrphanedVideoIsFlaggedAndKnownVideoIsNot(): void
    {
        $batch = $this->runBatch(
            [self::KNOWN, self::ORPHAN],
            [self::KNOWN => 'Season 01/Show S01E01.mkv', self::ORPHAN => 'Season 01/Show S01E99.mkv'],
            ['Season 01/Show S01E01.mkv'],
        );

        self::assertSame(ItemResolution::Evaluated, $batch->getOutcome($this->itemAt($batch, self::KNOWN))?->resolution, 'a known file is not an orphan');
        $orphanOutcome = $batch->getOutcome($this->itemAt($batch, self::ORPHAN));
        self::assertNotNull($orphanOutcome, 'an unknown file must be flagged');
        self::assertTrue($orphanOutcome->matched);
    }

    /**
 * Sonarr's known set is matched case-insensitively (both sides are lowercased),
 * so a case difference in the relative path must NOT read as an orphan.
 */
    public function testKnownPathMatchesRegardlessOfCase(): void
    {
        $batch = $this->runBatch(
            [self::KNOWN],
            [self::KNOWN => 'Season 01/Show S01E01.mkv'],
            ['SEASON 01/SHOW S01E01.MKV'],
        );

        self::assertSame(ItemResolution::Evaluated, $batch->getOutcome($this->itemAt($batch, self::KNOWN))?->resolution, 'case must not turn a known file into an orphan');
    }

    /** Two files whose names differ only in case are two files, and the one Sonarr does not name is untracked. */
    public function testAFileThatDiffersOnlyInCaseFromATrackedOneBesideItIsUntracked(): void
    {
        $other = '/library/Show/Season 01/Show s01e01.mkv';
        $batch = $this->runBatch(
            [self::KNOWN, $other],
            [self::KNOWN => 'Season 01/Show S01E01.mkv', $other => 'Season 01/Show s01e01.mkv'],
            ['Season 01/Show S01E01.mkv'],
        );

        self::assertSame(ItemResolution::Evaluated, $batch->getOutcome($this->itemAt($batch, self::KNOWN))?->resolution);
        self::assertTrue($batch->getOutcome($this->itemAt($batch, $other))?->matched);
    }

    public function testNonVideoFileIsNeverFlagged(): void
    {
        // A subtitle sidecar absent from Sonarr's set must still not be reported, because the
        // finder only judges video files.
        $srt = '/library/Show/Season 01/Show S01E01.srt';
        $batch = $this->runBatch(
            [$srt],
            [$srt => 'Season 01/Show S01E01.srt'],
            ['Season 01/Show S01E01.mkv'],
        );

        self::assertSame(ItemResolution::Skipped, $batch->getOutcome($this->itemAt($batch, $srt))?->resolution, 'a non-video file is out of scope');
    }

    public function testNonSeriesTitlePathIsSkippedEntirely(): void
    {
        // A movie path: this finder is Sonarr-specific, so nothing is judged even
        // though the file is absent from the (empty) known set.
        $batch = $this->runBatch(
            [self::ORPHAN],
            [self::ORPHAN => 'Season 01/Show S01E99.mkv'],
            [],
            mediaKind: MediaKind::Movie,
        );

        self::assertSame(ItemResolution::Skipped, $batch->getOutcome($this->itemAt($batch, self::ORPHAN))?->resolution, 'a non-series path is not this finder’s job');
    }

    public function testTheVideoExtensionsDefaultToTheVideoGroup(): void
    {
        self::assertSame(['@video'], FindUntrackedEpisodeFiles::DEFAULT_VIDEO_EXTENSIONS);
    }

    public function testTheVideoExtensionsOptionDecidesWhichFilesAreCompared(): void
    {
        // An orphaned MKV is out of scope once the list names only MP4, and an SRT absent
        // from Sonarr is reported once the list names it.
        $srt = '/library/Show/Season 01/Show S01E01.srt';
        $paths = [self::ORPHAN, $srt];
        $relative = [self::ORPHAN => 'Season 01/Show S01E99.mkv', $srt => 'Season 01/Show S01E01.srt'];

        $mp4Only = $this->runBatch($paths, $relative, [], options: ['video_extensions' => ['mp4']]);
        self::assertSame(ItemResolution::Skipped, $mp4Only->getOutcome($this->itemAt($mp4Only, self::ORPHAN))?->resolution, 'mkv is not in the list');

        $withSrt = $this->runBatch($paths, $relative, [], options: ['video_extensions' => ['@video', 'srt']]);
        self::assertTrue($withSrt->getOutcome($this->itemAt($withSrt, $srt))->matched ?? false, 'srt is in the list');
        self::assertTrue($withSrt->getOutcome($this->itemAt($withSrt, self::ORPHAN))->matched ?? false, '@video still expands');
    }

    /** @return iterable<string, array{string, bool, ItemResolution, string}> */
    public static function reportPaths(): iterable
    {
        yield 'tracked' => ['Season 01/Show S01E01.mkv', true, ItemResolution::Evaluated, 'Main tracks this file'];
        yield 'untracked' => ['Season 01/Show S01E99.mkv', true, ItemResolution::Evaluated, 'Main does not track this file'];
        yield 'outside extensions' => ['Show.srt', true, ItemResolution::Skipped, NameMark::fromStars('The file is outside *Extensions to Compare*')];
        yield 'outside series' => ['Movie.mkv', false, ItemResolution::Skipped, 'This task checks episode files only'];
    }

    #[DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $relative, bool $series, ItemResolution $resolution, string $summary): void
    {
        $path = '/library/Show/' . $relative;
        $batch = $this->runBatch([$path], [$path => $relative], ['Season 01/Show S01E01.mkv'], $series ? MediaKind::Series : MediaKind::Movie);
        $outcome = $batch->getOutcome($this->itemAt($batch, $path));

        self::assertNotNull($outcome);
        self::assertSame($resolution, $outcome->resolution);
        self::assertSame([false, $relative === 'Season 01/Show S01E99.mkv', false], [$outcome->changed, $outcome->matched, $outcome->wouldChange]);
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame([], $outcome->report->details);
    }


    private const string TRACKED = '/library/Show/Season 01/Show S01E05 [WEBDL-1080p] -Kitsune.mkv';
    private const string LEFTOVER = '/library/Show/Season 01/Show S01E05 [Bluray-1080p] -SUSPECT.mkv';

    /** @var array<string, string> */
    private const array TWIN_RELATIVE = [
        self::TRACKED => 'Season 01/Show S01E05 [WEBDL-1080p] -Kitsune.mkv',
        self::LEFTOVER => 'Season 01/Show S01E05 [Bluray-1080p] -SUSPECT.mkv',
    ];

    /**
     * The index rows of the two files, which share one episode unless `$entries` says the item
     * names none.
     *
     * @return array<string, array{id: int, item: int, entries: string}>
     */
    private static function twinIndex(string $entries = '[5]'): array
    {
        return [
            self::TRACKED => ['id' => 8, 'item' => 50, 'entries' => $entries],
            self::LEFTOVER => ['id' => 7, 'item' => 50, 'entries' => $entries],
        ];
    }

    public function testAnUntrackedFileBesideTheTrackedFileOfItsEpisodeNamesThatFile(): void
    {
        $batch = $this->runBatch(
            [self::TRACKED, self::LEFTOVER],
            self::TWIN_RELATIVE,
            [self::TWIN_RELATIVE[self::TRACKED]],
            index: self::twinIndex(),
        );

        $outcome = $batch->getOutcome($this->itemAt($batch, self::LEFTOVER));
        self::assertNotNull($outcome);
        self::assertTrue($outcome->matched, 'a superseded copy is still untracked');
        self::assertSame('Main tracks another file for this episode', $outcome->report?->summary);
        self::assertSame(['Tracked file: Show S01E05 [WEBDL-1080p] -Kitsune.mkv'], array_map(
            static fn($detail): string => (string) ($detail->toArray()['text'] ?? ''),
            $outcome->report->details,
        ));
        self::assertSame([[7, null, [FindUntrackedEpisodeFiles::RESULT_TRACKED_FILE => 'Show S01E05 [WEBDL-1080p] -Kitsune.mkv']]], $this->recorded);
        self::assertSame(ItemResolution::Evaluated, $batch->getOutcome($this->itemAt($batch, self::TRACKED))?->resolution);
    }

    public function testTheTrackedFileIsFoundWhenTheRunCoversOnlyTheLeftover(): void
    {
        $batch = $this->runBatch([self::LEFTOVER], self::TWIN_RELATIVE, [self::TWIN_RELATIVE[self::TRACKED]], index: self::twinIndex());

        self::assertSame('Main tracks another file for this episode', $batch->getOutcome($this->itemAt($batch, self::LEFTOVER))?->report?->summary);
        self::assertCount(1, $this->recorded);
    }

    /**
     * A file of several episodes names tracked files only where Sonarr tracks one for each of them,
     * because a person who deletes it would lose the other episode.
     *
     * @param array<string, string> $tracked The episodes of each tracked file, by its name.
     */
    #[DataProvider('filesOfSeveralEpisodes')]
    public function testAnUntrackedFileOfSeveralEpisodesNamesTheTrackedFilesOfAllOfThem(string $entries, array $tracked, string $summary, ?string $column): void
    {
        $leftover = '/library/Show/Season 01/leftover.mkv';
        $relative = [$leftover => 'Season 01/leftover.mkv'];
        $index = [$leftover => ['id' => 7, 'item' => 50, 'entries' => $entries]];
        foreach (array_keys($tracked) as $number => $name) {
            $relative['/library/Show/Season 01/' . $name] = 'Season 01/' . $name;
            $index['/library/Show/Season 01/' . $name] = ['id' => 20 + $number, 'item' => 60 + $number, 'entries' => $tracked[$name]];
        }
        $batch = $this->runBatch([$leftover], $relative, array_map(static fn(string $name): string => 'Season 01/' . $name, array_keys($tracked)), index: $index);

        self::assertSame($summary, $batch->getOutcome($this->itemAt($batch, $leftover))?->report?->summary);
        self::assertSame($column === null ? [] : [[7, null, [FindUntrackedEpisodeFiles::RESULT_TRACKED_FILE => $column]]], $this->recorded);
    }

    /** @return iterable<string, array{string, array<string, string>, string, ?string}> */
    public static function filesOfSeveralEpisodes(): iterable
    {
        yield 'a double, and Sonarr tracks one of its episodes' => ['[5,6]', ['E5.mkv' => '[5]'], 'Main does not track this file', null];
        yield 'a double, and Sonarr tracks a file of each' => ['[5,6]', ['E5.mkv' => '[5]', 'E6.mkv' => '[6]'], 'Main tracks other files for these episodes', 'E5.mkv, E6.mkv'];
        yield 'one episode, and Sonarr tracks a double that holds it' => ['[5]', ['E5-E6.mkv' => '[5,6]'], 'Main tracks another file for this episode', 'E5-E6.mkv'];
        yield 'a double, and Sonarr tracks a double and a single' => ['[5,6]', ['E5.mkv' => '[5]', 'E5-E6.mkv' => '[5,6]'], 'Main tracks another file for this episode', 'E5-E6.mkv'];
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function filesWithoutATrackedTwin(): iterable
    {
        yield 'both copies untracked' => ['[5]', ['Season 01/Show S01E01.mkv']];
        yield 'the item names no episode' => ['[]', ['Season 01/Show S01E05 [WEBDL-1080p] -Kitsune.mkv']];
        yield 'the media manager tracks nothing' => ['[5]', []];
    }

    /** @param list<string> $known */
    #[DataProvider('filesWithoutATrackedTwin')]
    public function testAnUntrackedFileWithoutATrackedTwinRecordsNoTrackedFile(string $entries, array $known): void
    {
        $batch = $this->runBatch([self::LEFTOVER], self::TWIN_RELATIVE, $known, index: self::twinIndex($entries));

        self::assertSame('Main does not track this file', $batch->getOutcome($this->itemAt($batch, self::LEFTOVER))?->report?->summary);
        self::assertSame([], $this->recorded);
    }

    /** @return iterable<string, array{Result<never>, string, string}> */
    public static function unresolvedSeries(): iterable
    {
        yield 'Sonarr holds no such series' => [
            Result::noOp('Main holds no series with tvdb id 468399.'),
            'Sonarr has no series for this folder',
            'Main holds no series with tvdb id 468399.',
        ];
        yield 'Sonarr did not answer' => [
            Result::runtimeFailure('Main did not answer the lookup of tvdb id 468399.'),
            'Sonarr could not be asked about this series',
            'Main did not answer the lookup of tvdb id 468399.',
        ];
    }

    /**
     * A series the lookup cannot resolve is no evidence that its files are untracked, so each
     * video file fails with the lookup's reason and none is reported as a match.
     *
     * @param Result<never> $known
     */
    #[DataProvider('unresolvedSeries')]
    public function testAnUnresolvedSeriesFailsItsVideoFilesInsteadOfReportingThemUntracked(Result $known, string $summary, string $output): void
    {
        $subtitle = '/library/Show/Season 01/Show S01E99.srt';
        $batch = $this->runBatch(
            [self::KNOWN, self::ORPHAN, $subtitle],
            [self::KNOWN => 'Season 01/Show S01E01.mkv', self::ORPHAN => 'Season 01/Show S01E99.mkv'],
            [],
            index: [self::ORPHAN => ['id' => 7, 'item' => 50, 'entries' => '[5]']],
            known: $known,
        );

        foreach ([self::KNOWN, self::ORPHAN] as $path) {
            $outcome = $batch->getOutcome($this->itemAt($batch, $path));
            self::assertNotNull($outcome);
            self::assertSame(ItemResolution::Failed, $outcome->resolution);
            self::assertFalse($outcome->matched);
            self::assertSame($summary, $outcome->report?->summary);
            self::assertSame([$output], array_map(
                static fn($detail): string => (string) ($detail->toArray()['text'] ?? ''),
                $outcome->report->details,
            ));
        }
        self::assertSame(ItemResolution::Skipped, $batch->getOutcome($this->itemAt($batch, $subtitle))?->resolution);
        self::assertSame([], $this->recorded);
        if ($known->isNoOp()) {
            $this->assertNormalLog($this->logger, $summary . ' | cause: ' . $output);
        } else {
            self::assertContains($summary . ' | cause: ' . $output, $this->logger->messagesAt(\App\Core\Models\LogLevel::Warning));
        }
    }

    /**
     * A copy in a second root folder tracks none of its files, because Sonarr tracks them at
     * the folder it holds the series at. Each file is skipped quietly, with Sonarr's answer.
     */
    public function testACopyOfASeriesSonarrHoldsElsewhereSkipsEveryFile(): void
    {
        $message = 'Sonarr holds series 47 at "/tv/ANIME/Ranma", which is another folder than "/library/Show".';
        $batch = $this->runBatch(
            [self::KNOWN, self::ORPHAN],
            [self::KNOWN => 'Season 01/Show S01E01.mkv', self::ORPHAN => 'Season 01/Show S01E99.mkv'],
            [],
            known: Result::noOp($message)->withFailureReason(MediaManagerNoItemReason::HeldAtAnotherFolder),
        );

        foreach ([self::KNOWN, self::ORPHAN] as $path) {
            $outcome = $batch->getOutcome($this->itemAt($batch, $path));
            self::assertNotNull($outcome);
            self::assertSame(ItemResolution::Skipped, $outcome->resolution);
            self::assertFalse($outcome->matched);
            self::assertNotNull($outcome->report);
            self::assertStringEndsWith('holds this title at another folder', $outcome->report->summary);
            self::assertSame([$message], array_map(
                static fn($detail): string => (string) ($detail->toArray()['text'] ?? ''),
                $outcome->report->details,
            ));
        }
        self::assertSame([], $this->recorded);
        self::assertSame([], $this->logger->messagesAt(\App\Core\Models\LogLevel::Warning));
    }

    public function testTheTrackedFileIsAResultColumnOfTheLayout(): void
    {
        $attribute = (new \ReflectionClass(FindUntrackedEpisodeFiles::class))->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance();

        self::assertSame([['key' => 'tracked_file', 'label' => 'Tracked File', 'type' => 'text', 'scope' => 'file']], $attribute->resultColumns);
        self::assertContains(['result' => 'tracked_file'], $attribute->resultLayout);
    }

    /** @return iterable<string, array{?string, string}> */
    public static function connectionNames(): iterable
    {
        yield 'named connection' => ['Archive TV', 'Archive TV'];
        yield 'unnamed connection' => ['', 'Sonarr'];
    }

    #[DataProvider('connectionNames')]
    public function testTheReportNamesTheOwningConnection(?string $name, string $expected): void
    {
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('contextFor')->willReturn($name === null ? null : new MediaManagerPathContext('sonarr', $name, true));
        $path = '/library/Show/Season 01/Show S01E99.mkv';

        $batch = $this->runBatch([$path], [$path => 'Season 01/Show S01E99.mkv'], [], contexts: $contexts);
        self::assertSame($expected . ' does not track this file', $batch->getOutcome($this->itemAt($batch, $path))?->report?->summary);
    }

    /** A library with no media manager has nothing that tracks its files, so none is untracked. */
    public function testALibraryWithNoMediaManagerIsNotCompared(): void
    {
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('contextFor')->willReturn(null);
        $path = '/library/Show/Season 01/Show S01E99.mkv';

        $batch = $this->runBatch([$path], [], [], contexts: $contexts);
        $outcome = $batch->getOutcome($this->itemAt($batch, $path));

        self::assertSame(ItemResolution::Skipped, $outcome?->resolution);
        self::assertFalse($outcome->matched);
        self::assertSame(FindUntrackedEpisodeFiles::NO_MEDIA_MANAGER, $outcome->report?->summary);
    }

    /**
     * A run can hold the copy alone, such as one that leaves the files of an earlier run out. The
     * file the record names is on the disk all the same, so the copy is untracked.
     */
    public function testACopyInAnotherCaseIsUntrackedWhenTheRunLeavesTheTrackedFileOut(): void
    {
        $root = $this->createTemporaryDirectory('untracked-case');
        if (!CaseSensitiveFolder::make($root)) {
            self::markTestSkipped('This host makes no case-sensitive folder.');
        }
        file_put_contents($root . '/Show S01E01.mkv', 'tracked');
        file_put_contents($root . '/show s01e01.mkv', 'copy');
        file_put_contents($root . '/show s01e02.mkv', 'spelled otherwise by Sonarr');
        $copy = $root . '/show s01e01.mkv';
        $renamed = $root . '/show s01e02.mkv';

        $batch = $this->runBatch(
            [$copy, $renamed],
            [$copy => 'show s01e01.mkv', $renamed => 'show s01e02.mkv'],
            ['Show S01E01.mkv', 'Show S01E02.mkv'],
            titlePath: $root,
        );

        self::assertTrue($batch->getOutcome($this->itemAt($batch, $copy))?->matched);
        self::assertFalse($batch->getOutcome($this->itemAt($batch, $renamed))?->matched);
    }
}

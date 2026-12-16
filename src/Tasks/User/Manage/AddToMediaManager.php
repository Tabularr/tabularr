<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\SonarrSeriesType;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\History\HistoryFile;
use App\Library\History\HistoryScope;
use App\Library\History\HistoryTitleIdentity;
use App\Library\History\LibraryHistoryRepository;
use App\MediaManager\MediaManagerTitleAdders;
use App\MediaManager\Models\MediaManagerAddDestination;
use App\MediaManager\Models\MediaManagerTitleAddFacts;
use App\MediaManager\Models\MediaManagerTitleAddition;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\SettlesLibraryFilesInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SettledFile;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Adds the titles of the chosen files back to the media manager that last held them, with
 * the root folder, quality profile and monitoring it held them with.
 *
 * The run reads the titles from the library's history, so a file that has left the disk
 * still names its title. Each title is added once, on its first file, and its other files
 * share the outcome. Music adds the artist once, monitoring the chosen albums it monitored.
 */
#[Task(
    resultProfile: TaskResultProfile::Metadata,
    changeVerb   : 'added',
    key          : '3fc27da9',
    label        : 'Add Titles Back to Media Manager',
    writesFiles  : false,
    schedulable  : Schedulable::UndoesAChoice,
    triggerable  : Triggerable::UndoesAChoice,
    changesConnectedApps: true,
    description  : 'Adds the titles of the chosen files back to the Sonarr, Radarr, or Lidarr that last held them, with the same root folder and quality profile. A monitored series comes back with every season monitored. The titles of removed files count too, so the task takes the files that List Library File History lists.',
    icon         : 'fa-square-plus',
    category     : 'connections',
    defaults     : [
        self::OPTION_SEARCH         => false,
        self::OPTION_SKIP_UNMONITORED => false,
        self::OPTION_SKIP_WITHOUT_FILES   => false,
    ],
    optionsSchema: [
        [
            'key'         => self::OPTION_SEARCH,
            'type'        => 'checkbox',
            'label'       => 'Search for Added Titles',
            'description' => 'The media manager searches for each title as it is added. When this is off, the media manager waits for new releases, so adding thousands of titles never floods the indexers.',
        ],
        [
            'key'         => self::OPTION_SKIP_UNMONITORED,
            'type'        => 'checkbox',
            'label'       => 'Skip Unmonitored Titles',
            'description' => 'A title the media manager held unmonitored is skipped, so only the titles it monitored when it last held them come back.',
        ],
        [
            'key'         => self::OPTION_SKIP_WITHOUT_FILES,
            'type'        => 'checkbox',
            'label'       => 'Skip Titles Without Files',
            'description' => 'A title whose files were all removed from the library is skipped, so only the titles with at least one file still in the library come back.',
        ],
    ],
    resultColumns: [
        ['key' => self::RESULT_MEDIA_MANAGER, 'label' => 'Media Manager', 'type' => 'text', 'scope' => 'file'],
    ],
    mutatesFiles : false,
    sharedOptions: false,
    // The run's files come from the library's history, so the shared filters mean nothing here,
    // but a dry run does: it asks the media manager about each title and adds none.
    acceptedSharedOptions: ['dry_run'],
    requiredConnections: [ConnectionRole::MediaManager],
    resultListsRemovedFiles: true,
    // A removed library's files sit outside every library root, and they are the titles this
    // task exists to add back. The task opens no file and reads only the history rows a path
    // names, so a path outside the library reaches nothing on the host.
    acceptsOutsideLibraryPaths: true,
)]
class AddToMediaManager extends AbstractBatchProcessor implements SettlesLibraryFilesInterface
{
    public const string OPTION_SEARCH = 'search';

    public const string OPTION_SKIP_UNMONITORED = 'skip_unmonitored';

    public const string OPTION_SKIP_WITHOUT_FILES = 'skip_without_files';

    public const string RESULT_MEDIA_MANAGER = 'media_manager';

    #[SkipReason(when: 'Tabularr has no record of what Sonarr, Radarr, or Lidarr held the title with, because none of them ever held it, or it was removed there before Tabularr kept that record. Add it by hand.', blocked: true)]
    private const string NEVER_HELD = 'Tabularr does not know the quality profile of this title, so it has to be added in {manager} by hand';

    #[SkipReason(when: 'The media manager held the title with no quality profile Tabularr recorded.', blocked: true)]
    private const string NO_PROFILE = 'Tabularr has no quality profile for this title';

    #[SkipReason(when: 'The title has no ID the media manager adds by: TVDB for a series, TMDB for a movie, a MusicBrainz artist for music.', blocked: true)]
    private const string NO_ID = 'The title has no {id} id';

    #[SkipReason(when: 'The media manager that held the title is of a kind that cannot add one.', blocked: true)]
    private const string CANNOT_ADD = '{manager} cannot add titles';

    #[SkipReason(when: 'The media manager holds the title already. Nothing about it changes.')]
    private const string ALREADY_HELD = '{manager} holds this title already';

    #[SkipReason(when: 'Lidarr holds the artist of the album already. Nothing about the artist or the album changes.')]
    private const string ARTIST_HELD = '{manager} holds this artist already';

    #[SkipReason(when: '*Skip Unmonitored Titles* is on, and the media manager held the title unmonitored, or for music held none of the artist\'s chosen albums monitored.')]
    private const string NOT_MONITORED = 'The title was not monitored when its media manager last held it';

    #[SkipReason(when: '*Skip Titles Without Files* is on, and every file of the title, or for music of the artist\'s chosen albums, was removed from the library.')]
    private const string NOT_ON_DISK = 'No file of this title is in the library now';

    /** @var array<string, int> The media_files id each path settles as. */
    private array $fileIds = [];

    /** @var array<string, string> The group each path belongs to. */
    private array $pathGroups = [];

    /** @var array<string, list<int>> The title ids of each group, a group being one title or one artist. */
    private array $groups = [];

    /** @var array<int, HistoryTitleIdentity> */
    private array $titles = [];

    /** @var array<int, bool> Titles with a file below their own folder, in a season folder. */
    private array $nestedFiles = [];

    /** @var array<int, bool> Titles with at least one file in the library now. */
    private array $onDisk = [];

    /** @var array<int, MediaManagerTitleAddFacts> */
    private array $facts = [];

    /** @var array<string, array{outcome: ProcessOutcome, manager: string}> Each settled group's outcome. */
    private array $outcomes = [];

    /** @var array<int, Result<MediaManagerAddDestination>> Each connection's destination, read once a run. */
    private array $destinations = [];

    public function __construct(
        Config                                           $config,
        LoggerInterface                                  $logger,
        ResultHandler                                    $resultHandler,
        private readonly LibraryHistoryRepository        $history,
        private readonly MediaManagerSatelliteRepository $satelliteRepository,
        private readonly MediaManagerTitleAdders         $adders,
        private readonly TaskRunOptions                  $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        $this->fileIds = [];
        $this->pathGroups = [];
        $this->groups = [];
        $this->titles = [];
        $this->nestedFiles = [];
        $this->onDisk = [];
        $this->facts = [];
        $this->outcomes = [];
        $this->destinations = [];

        $titleOfPath = [];
        $collect = function (HistoryFile $file) use (&$titleOfPath): bool {
            if (isset($this->fileIds[$file->path])) {
                return true;
            }
            $this->fileIds[$file->path] = $file->listedFileId();
            $titleOfPath[$file->path] = $file->title->id;
            $this->titles[$file->title->id] ??= $file->title;
            if (dirname($file->path) !== rtrim($file->title->titlePath, '/')) {
                $this->nestedFiles[$file->title->id] = true;
            }

            return true;
        };

        $scope = $this->scope();
        // The first read lists the files in the library now and the second the removed ones, so a
        // title the first read names has a file on disk.
        $collectOnDisk = function (HistoryFile $file) use ($collect): bool {
            $this->onDisk[$file->title->id] = true;

            return $collect($file);
        };
        foreach ([fn(): Result => $this->history->streamFilesAt(time(), $scope, false, $collectOnDisk), fn(): Result => $this->history->streamRemovedAfter(null, $scope, $collect)] as $read) {
            if ($read()->isFailure()) {
                $this->logger->error('The library history could not be read, so no title is added.', LogCategory::forClass(self::class));
                $this->fileIds = [];
                return [];
            }
        }

        $facts = $this->satelliteRepository->findAddFacts(array_keys($this->titles))->log($this->resultHandler, __METHOD__);
        if ($facts->isFailure()) {
            $this->logger->error('The media manager records could not be read, so no title is added.', LogCategory::forClass(self::class));
            $this->fileIds = [];
            return [];
        }
        $this->facts = $facts->getValue();

        foreach ($titleOfPath as $path => $titleId) {
            $group = $this->groupOf($titleId);
            $this->pathGroups[$path] = $group;
            if (!in_array($titleId, $this->groups[$group] ?? [], true)) {
                $this->groups[$group][] = $titleId;
            }
        }

        $paths = array_keys($this->fileIds);
        sort($paths, SORT_STRING);
        $this->logger->info(sprintf(
            'Found %s of %s to add.',
            CountFormatter::withNoun(count($paths), 'file', 'files'),
            CountFormatter::withNoun(count($this->groups), 'title', 'titles'),
        ), LogCategory::forClass(self::class));

        return $paths;
    }

    /** Each path settles with its title's outcome, and the title is added on its first path. */
    #[\Override]
    public function settledOutcome(string $path): ?ProcessOutcome
    {
        $group = $this->pathGroups[$path] ?? null;
        if ($group === null) {
            return null;
        }
        $this->outcomes[$group] ??= $this->addGroup($group);

        return $this->outcomes[$group]['outcome'];
    }

    #[\Override]
    public function settledFile(string $path): ?SettledFile
    {
        $group = $this->pathGroups[$path] ?? null;
        if ($group === null || !isset($this->fileIds[$path])) {
            return null;
        }
        $manager = $this->outcomes[$group]['manager'] ?? '';

        return new SettledFile($this->fileIds[$path], $manager === '' ? [] : [self::RESULT_MEDIA_MANAGER => $manager]);
    }

    /**
     * Every path the run processes was settled, so a path reaching here is one the history did
     * not list.
     *
     * @return Result<ProcessOutcome|null>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return Result::invalidArgumentFailure('The library history does not list this file.', LogLevel::Warning)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** The history the run reads. */
    private function scope(): HistoryScope
    {
        return HistoryScope::forTargets(
            $this->runOptions->isRunAll(),
            array_values($this->runOptions->getDirectories()),
            array_values($this->runOptions->getFiles()),
        );
    }

    /** One group per title, except that a media manager's albums of one artist share a group. */
    private function groupOf(int $titleId): string
    {
        $facts = $this->facts[$titleId] ?? null;
        $artist = $facts->musicbrainzArtistId ?? $this->titles[$titleId]->musicbrainzArtistId;
        if ($this->titles[$titleId]->kind === MediaKind::Music && $facts !== null && $artist !== null && $artist !== '') {
            return 'artist:' . $facts->connectionId . ':' . strtolower($artist);
        }

        return 'title:' . $titleId;
    }

    /** @return array{outcome: ProcessOutcome, manager: string} */
    private function addGroup(string $group): array
    {
        $titleIds = $this->groups[$group];
        $first = $this->titles[$titleIds[0]];
        $facts = $this->facts[$titleIds[0]] ?? null;
        if ($facts === null) {
            return self::skip(TaskSkip::of(self::NEVER_HELD, manager: match ($first->kind) {
                MediaKind::Series => 'Sonarr',
                MediaKind::Music => 'Lidarr',
                default => 'Radarr',
            }));
        }
        if ($facts->qualityProfile === '') {
            return self::skip(TaskSkip::of(self::NO_PROFILE));
        }
        $filtered = $this->filteredOut($titleIds);
        if ($filtered !== null) {
            return self::skip($filtered);
        }
        $adder = $this->adders->forType($facts->service);
        if ($adder === null) {
            return self::skip(TaskSkip::of(self::CANNOT_ADD, manager: ucfirst($facts->service)));
        }
        $destination = $this->destinations[$facts->connectionId] ??= $adder->destination($facts->connectionId)->log($this->resultHandler, __METHOD__);
        if ($destination->isFailure()) {
            return self::fail($destination, '');
        }
        $manager = $destination->getValue()->connectionName();

        $addition = $this->additionFor($first, $facts, $titleIds);
        if ($addition === null) {
            return self::skip(TaskSkip::of(self::NO_ID, id: match ($first->kind) {
                MediaKind::Series => 'TVDB',
                MediaKind::Movie => 'TMDB',
                default => 'MusicBrainz artist',
            }));
        }

        $added = $adder->add($destination->getValue(), $addition, $this->runOptions->isDryRun())->log($this->resultHandler, __METHOD__);
        if ($added->getStatus() === ResultStatus::NoOp) {
            $held = $first->kind === MediaKind::Music
                ? TaskSkip::of(self::ARTIST_HELD, manager: $manager)
                : TaskSkip::of(self::ALREADY_HELD, manager: $manager);

            return self::skip($held, $manager);
        }
        if ($added->isFailure()) {
            return self::fail($added, $manager);
        }

        $builder = (new ProcessOutcomeBuilder())->disableRunHistory()->report(FileReport::summary($added->getMessage()));
        if ($this->runOptions->isDryRun()) {
            $builder->markWouldChange();
        } else {
            $builder->recordMetadataChange(MetadataChangeFact::mediaManagerTitleAdded($manager));
        }

        return ['outcome' => $builder->build(), 'manager' => $manager];
    }

    /**
     * Why the run's filters leave the group out, or null when they let it through. A group passes a
     * filter when any of its titles does, so an artist comes back for one monitored album. The
     * filters are read before any request, so a title they leave out costs no lookup.
     *
     * @param list<int> $titleIds
     */
    private function filteredOut(array $titleIds): ?TaskSkip
    {
        if ($this->option(self::OPTION_SKIP_UNMONITORED)
            && array_filter($titleIds, fn(int $id): bool => $this->facts[$id]->monitored ?? false) === []) {
            return TaskSkip::of(self::NOT_MONITORED);
        }
        if ($this->option(self::OPTION_SKIP_WITHOUT_FILES)
            && array_filter($titleIds, fn(int $id): bool => $this->onDisk[$id] ?? false) === []) {
            return TaskSkip::of(self::NOT_ON_DISK);
        }

        return null;
    }

    private function option(string $key): bool
    {
        return Cast::toBool($this->taskRunOptions->get($key, false));
    }

    /**
     * What the media manager is asked to add, or null when the title has no id it adds by.
     *
     * @param list<int> $titleIds
     */
    private function additionFor(HistoryTitleIdentity $title, MediaManagerTitleAddFacts $facts, array $titleIds): ?MediaManagerTitleAddition
    {
        $search = Cast::toBool($this->taskRunOptions->get(self::OPTION_SEARCH, false));
        if ($title->kind === MediaKind::Music) {
            $artist = $facts->musicbrainzArtistId ?? $title->musicbrainzArtistId;
            if ($artist === null || $artist === '') {
                return null;
            }
            $albums = [];
            foreach ($titleIds as $titleId) {
                $albumFacts = $this->facts[$titleId] ?? null;
                $album = $albumFacts->musicbrainzReleaseGroupId ?? $this->titles[$titleId]->musicbrainzReleaseGroupId;
                if ($albumFacts !== null && $albumFacts->monitored && $album !== null && $album !== '') {
                    $albums[] = strtolower($album);
                }
            }

            return new MediaManagerTitleAddition(
                MediaKind::Music,
                $facts->artistName !== '' ? $facts->artistName : $title->title,
                dirname(rtrim($title->titlePath, '/')),
                $facts->qualityProfile,
                $albums !== [],
                $search,
                musicbrainzArtistId: $artist,
                albumsToMonitor: array_values(array_unique($albums)),
            );
        }

        $tvdbId = $title->tvdbId ?? $facts->tvdbId;
        $tmdbId = $title->tmdbId ?? $facts->tmdbId;
        if (($title->kind === MediaKind::Series && $tvdbId === null) || ($title->kind !== MediaKind::Series && $tmdbId === null)) {
            return null;
        }

        return new MediaManagerTitleAddition(
            $title->kind ?? MediaKind::Movie,
            $title->title,
            rtrim($title->titlePath, '/'),
            $facts->qualityProfile,
            $facts->monitored,
            $search,
            tvdbId: $tvdbId,
            tmdbId: $tmdbId,
            seriesType: $title->kind === MediaKind::Series ? self::seriesTypeOf($facts) : null,
            seasonFolders: $this->nestedFiles[$title->id] ?? false,
        );
    }

    /**
     * The type Sonarr gave the series when it last held it. A series whose type Tabularr never read
     * comes back as Anime when its genres say so, and otherwise as Sonarr adds one by itself.
     */
    private static function seriesTypeOf(MediaManagerTitleAddFacts $facts): ?SonarrSeriesType
    {
        return $facts->seriesType
            ?? (in_array('anime', array_map(strtolower(...), $facts->genres), true) ? SonarrSeriesType::Anime : null);
    }

    /** @return array{outcome: ProcessOutcome, manager: string} */
    private static function skip(TaskSkip $skip, string $manager = ''): array
    {
        return ['outcome' => ProcessOutcome::skipped()->withReport($skip), 'manager' => $manager];
    }

    /**
     * @param Result<mixed> $failure
     * @return array{outcome: ProcessOutcome, manager: string}
     */
    private static function fail(Result $failure, string $manager): array
    {
        return ['outcome' => ProcessOutcome::failed()->withReport(FileReport::failure($failure)), 'manager' => $manager];
    }
}

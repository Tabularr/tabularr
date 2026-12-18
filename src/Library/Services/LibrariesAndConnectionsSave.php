<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Files\AppFileBoundary;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteProbeResult;
use App\Core\Files\WriteProbeStatus;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\LibraryPathDeletionCleaner;
use App\Library\Exclusions\AppFolderPlaces;
use App\Library\Files\DeleteReason;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\MediaServer\MediaServerIdentityRefresh;
use App\Realtime\Mercure\Events\ConnectionsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * Saves the libraries and the connections, whose one store is the database.
 *
 * Every save writes the tables in one transaction, then has every worker read them again, and
 * then writes the copy of them, {@see LibrariesAndConnectionsCopy}, which a new database imports
 * and the Windows installer reads. Nothing reads config.json for them, so a save never waits for
 * a file or puts the tables back after one.
 */
class LibrariesAndConnectionsSave
{
    /** The library paths' metadata choices the last save saw, as {@see choicesHash()} gives them. */
    private const string KEY_PATH_CHOICES = 'config_sync.path_choices_hash';

    /**
     * The library paths whose files a save left to its caller to point at their libraries, as
     * a JSON list, until {@see settleDeferredAffinity()} has done it. A start settles what a
     * process that stopped in between left, see {@see settleOwedAffinity()}.
     */
    public const string KEY_AFFINITY_OWED = 'libraries.affinity_owed_paths';

    public function __construct(
        private readonly Config                     $config,
        private readonly AppSettingsRepository      $appSettingsRepository,
        private readonly LibraryRepository          $libraryRepository,
        private readonly ConnectionRepository       $connectionRepository,
        private readonly LibraryPathDeletionCleaner $libraryPathDeletionCleaner,
        private readonly ResultHandler              $resultHandler,
        private readonly LoggerInterface            $logger,
        private readonly ConfigNormalizer           $configNormalizer,
        private readonly ConnectionRegistry         $connectionRegistry,
        private readonly LibraryRegistry            $libraryRegistry,
        private readonly VersionedCache             $versionedCache,
        private readonly MountMapResolver           $mountMapResolver,
        private readonly BackgroundSupervisor       $backgroundSupervisor,
        private readonly MediaServerIdentityRefresh $mediaServerIdentityRefresher,
        private readonly EventRecorder              $eventRecorder,
        private readonly DirectoryWriteProbe        $directoryWriteProbe,
        private readonly UnreachableRootGuard       $unreachableRootGuard,
        private readonly WritePolicy                $writePolicy,
        private readonly ScanOwedMergeRepository    $scanOwedMerges,
        private readonly AppFolderPlaces            $appFolderPlaces,
        private readonly MercurePublisher           $publisher,
        private readonly LibrariesAndConnectionsCopy $copy,
    ) {}

    /**
     * Saves the connections.
     *
     * `$connections` is the list a person sees, in its order. A connection that is gone from it
     * keeps its row and its data, unless `$deletedKeys` names it, because a connection leaves
     * only by Delete Connection, which tells the person what goes.
     *
     * @param array<int|string, mixed> $connections
     * @param list<string> $deletedKeys the connections someone chose to delete, with their data
     * @return Result<mixed>
     */
    public function saveConnections(array $connections, array $deletedKeys = []): Result
    {
        // Snapshot before the write, so the event can name what was added or removed
        // rather than announcing that a form was submitted.
        $before = [];
        foreach ($this->connectionRegistry->getConnections() as $existing) {
            $before[$existing->id] = $existing;
        }
        if (array_intersect($deletedKeys, $this->namedConnectionIds()) !== []) {
            return Result::invalidArgumentFailure('This connection is still assigned to one or more library paths. Remove those assignments first.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Normalizing first rejects bad input before anything is written.
        $connectionsResult = $this->configNormalizer->normalizeConnections($connections);
        if ($connectionsResult->isFailure()) {
            return $connectionsResult;
        }
        $connectionModels = $connectionsResult->getValue();

        $saved = $this->connectionRepository->syncFromConfig(array_values($connectionModels), $deletedKeys);
        if ($saved->isFailure()) {
            return $saved;
        }
        $missing = $saved->getValue()['missing'];
        if ($missing !== []) {
            $this->logger->warning(sprintf(
                'The connection ID of %s now names another service, so Tabularr stopped using %s and kept its data. Adding a connection of that service again with the same ID brings it back.',
                implode(', ', $missing),
                count($missing) === 1 ? 'it' : 'them',
            ), LogCategory::forClass(self::class));
        }

        // What a library path may name depends on the connections, so the libraries are read
        // again too, and so is the map from library path to connection, which
        // {@see \App\MediaManager\Repositories\MediaManagerSatelliteRepository::getLibraryPathConnections()}
        // joins on the `connections` table. The bumps follow the save and never precede it,
        // because a worker that read the table between a bump and the write would cache the old
        // rows under the new version.
        $this->afterChange(CacheNamespace::CONFIG_CONNECTIONS, CacheNamespace::CONFIG_LIBRARIES, CacheNamespace::LIBRARY_PATHS);

        // Capture each media server's own identity now that the rows exist, such as the id
        // Emby's web client needs to resolve a deep link. It runs last and is best effort,
        // because the save is committed and an unreachable server must not turn it into an error.
        $this->mediaServerIdentityRefresher->refreshAll();

        $this->recordConnectionChanges($before, $connectionModels);
        // Each open page that says what a piece of work needs, such as a schedule's row that waits
        // for a media manager, reads it again. A publish that fails is logged, and the next page
        // load catches up.
        $this->publisher->publishEvent(MercureTopics::tasks(), new ConnectionsChangedEvent())->log($this->resultHandler, __METHOD__);

        return Result::successWithArray(['connections' => count($connectionModels)], 'Connections saved.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Saves the libraries and their paths, and points the files under a path that moved at the
     * library that owns them now.
     *
     * Every work folder the caller did not submit is kept unless the caller asks otherwise.
     * See {@see withUnsubmittedWorkFolders()}.
     *
     * @param array<int|string, mixed> $libraries
     * @param bool $requirePathsExist Every path must resolve on disk. True for the
     *        Settings UI, where the user is looking at the machine they are configuring
     *        and a typo should be caught at the point of entry. False for a settings
     *        bundle, which routinely lands on a host whose media is not mounted yet. See
     *        {@see \App\Backup\SettingsBundle\ConfigBundleSection::importLibraries()}, which reports the unresolvable
     *        paths instead of refusing the import.
     *
     *        Even when true, the check applies only to paths this save introduces. Every
     *        path already saved is exempt. See {@see alreadyConfiguredPaths()}.
     * @param list<string> $acknowledgedPaths Paths the user has chosen to save even though
     *        this machine cannot open them, such as a sleeping NAS or a drive only their
     *        own login session can see. This differs from `$requirePathsExist: false`,
     *        which disables the check wholesale for a bundle or a restore, because it
     *        exempts the named paths and leaves every other path in the same save
     *        checked.
     * @param bool $keepUnsubmittedWorkFolders False for a backup restore, which returns the
     *        work folders the backup had and no others. The restored database holds no rows
     *        for a work folder created after the backup.
     * @param array<string, string> $previousKeys new library id => the id it had before this
     *        save, for a library whose id the user changed. That library keeps its row and its
     *        files. See {@see LibraryRepository::syncFromConfig()}.
     * @param bool $keepBlankPaths True for a backup restore, whose database holds the files of a
     *        library whose path names no folder. The path is refused and its library kept.
     * @param bool $deferAffinity True when the caller points the files at their new libraries
     *        itself, after it answers, by passing the value's `affinity_paths` to
     *        {@see LibraryRepository::recomputeMediaFileLibraryAffinityUnder()}. A path moved to
     *        another library rewrites the library of every file under it, which took 2.7 s for
     *        317,117 files, so the person who moved it is answered first. The save records the
     *        paths as owed, and the caller passes them to {@see settleDeferredAffinity()}, which
     *        takes them off. A start settles what a process that stopped in between left owed.
     * @return Result<mixed>
     */
    public function saveLibraries(
        array $libraries,
        bool  $requirePathsExist = true,
        array $acknowledgedPaths = [],
        bool  $keepUnsubmittedWorkFolders = true,
        array $previousKeys = [],
        bool  $keepBlankPaths = false,
        bool  $deferAffinity = false,
    ): Result {
        $previousKeys = self::sanitizedPreviousKeys($previousKeys);
        $savedResult = $this->persistLibraries($libraries, $requirePathsExist, $acknowledgedPaths, $keepUnsubmittedWorkFolders, $previousKeys, $keepBlankPaths, $deferAffinity);
        if ($savedResult->isFailure()) {
            return $savedResult;
        }
        ['before' => $before, 'after' => $libraryModels, 'affinity_paths' => $affinityPaths] = $savedResult->getValue();

        // The request supervisor runs before the route handler, so it cannot see a
        // newly-enabled path during this request. Force one post-save check so a
        // background runner exists immediately instead of waiting for a later request.
        //
        // This guarantees the process only. The watch duty inside it notices the new path
        // on its own next pass, because it re-reads the watched-path set through
        // VersionedCache every time. When a runner is already alive, which is the usual
        // case, this call does nothing.
        $this->backgroundSupervisor->ensureRunning(true)->log($this->resultHandler, __METHOD__);

        $this->recordLibraryChanges($before, $libraryModels, $previousKeys);

        return Result::successWithArray([
            'affinity_paths' => $affinityPaths,
        ], 'Libraries saved.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds libraries in one save, for the guided setup's
     * Libraries step.
     *
     * It is {@see saveLibraries()} with every configured library and work folder kept and
     * `$entries` added, so the same rules refuse the whole call: a path that is not a folder
     * here, an unknown connection, a media type its media manager does not hold, or a path
     * that overlaps another.
     *
     * @param list<array<string, mixed>> $entries entries of kind `library`
     * @return Result<list<Library>> the libraries this call created
     */
    public function addLibraries(array $entries): Result
    {
        $savedResult = $this->persistLibraries([...$this->configuredEntries(), ...$entries], requirePathsExist: true);
        if ($savedResult->isFailure()) {
            return $savedResult;
        }
        ['before' => $before, 'after' => $libraryModels] = $savedResult->getValue();

        // The runner watches a new path once it exists, as saveLibraries() explains.
        $this->backgroundSupervisor->ensureRunning(true)->log($this->resultHandler, __METHOD__);
        $this->recordLibraryChanges($before, $libraryModels);

        $created = array_values(array_filter(
            $libraryModels,
            static fn(Library $library): bool => !$library->isWorkFolder() && !isset($before[$library->id]),
        ));

        return Result::successWithArray($created, 'Added ' . count($created) . ' librar(ies).', count($created) === 0 ? LogLevel::Debug : LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds work folders, for a task launched on a folder
     * outside every library.
     *
     * It saves as {@see saveLibraries()} does, and starts no
     * background runner. A work folder is never watched, and from a CLI run the runner would
     * inherit the run's stdout.
     *
     * @param list<array<string, mixed>> $entries entries of kind `work_folder`
     * @return Result<list<Library>> the work folders this call created
     */
    public function addWorkFolders(array $entries): Result
    {
        $savedResult = $this->persistLibraries(
            [...$this->configuredEntries(), ...$entries],
            requirePathsExist: true,
            keepUnsubmittedWorkFolders: false,
        );
        if ($savedResult->isFailure()) {
            return $savedResult;
        }
        ['before' => $before, 'after' => $libraryModels] = $savedResult->getValue();

        $this->recordLibraryChanges($before, $libraryModels);

        $created = array_values(array_filter(
            $libraryModels,
            static fn(Library $library): bool => $library->isWorkFolder() && !isset($before[$library->id]),
        ));

        return Result::successWithArray($created, 'Added ' . count($created) . ' work folder(s).', count($created) === 0 ? LogLevel::Debug : LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes the work folder $id.
     *
     * It purges nothing. {@see \App\Library\Services\WorkFolderService::remove()}
     * purges the work folder's rows first, which is the removal a user confirms.
     *
     * @return Result<null>
     */
    public function removeWorkFolder(string $id): Result
    {
        $remaining = [];
        $found = false;
        $removedName = '';
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            if ($library->isWorkFolder() && $library->id === $id) {
                $found = true;
                $removedName = $library->name;
                continue;
            }
            $remaining[] = $library->toConfigArray();
        }
        if (!$found) {
            return Result::invalidArgumentFailure('No work folder has the ID ' . $id . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $savedResult = $this->persistLibraries($remaining, requirePathsExist: true, keepUnsubmittedWorkFolders: false);
        if ($savedResult->isFailure()) {
            return $savedResult;
        }
        ['before' => $before, 'after' => $libraryModels] = $savedResult->getValue();

        $this->recordLibraryChanges($before, $libraryModels);

        return Result::success('Removed the work folder "' . LogText::name($removedName) . '".')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds the media server `$connectionId` to each library path in `$paths`, for the step the
     * connection dialog shows after a new media server is saved.
     *
     * It is one save of the libraries, and every other path
     * keeps its list. A path is named as {@see LibraryPath::$path} spells it, and a path that is
     * no longer configured refuses the whole call.
     *
     * @param list<string> $paths
     * @return Result<array{added: int}> how many paths did not name the server before
     */
    public function addMediaServerToPaths(string $connectionId, array $paths): Result
    {
        $connection = $this->connectionRegistry->getConnection($connectionId);
        if ($connection === null || ConnectionRole::forType($connection->type) !== ConnectionRole::MediaServer) {
            return Result::invalidArgumentFailure('No media server has the ID ' . $connectionId . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $wanted = [];
        foreach ($paths as $path) {
            $wanted[PathNormalizer::normalize($path)] = false;
        }
        if ($wanted === []) {
            return Result::invalidArgumentFailure('Check at least one library path.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $entries = [];
        $added = 0;
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            $entry = $library->toConfigArray();
            if (!$library->isWorkFolder()) {
                foreach ($library->paths as $index => $path) {
                    if (!array_key_exists($path->path, $wanted)) {
                        continue;
                    }
                    $wanted[$path->path] = true;
                    if (in_array($connection->id, $path->mediaServers, true)) {
                        continue;
                    }
                    $servers = [...$path->mediaServers, $connection->id];
                    sort($servers);
                    $entry['paths'][$index]['media_servers'] = $servers;
                    $added++;
                }
            }
            $entries[] = $entry;
        }

        $missing = array_keys(array_filter($wanted, static fn(bool $found): bool => !$found));
        if ($missing !== []) {
            return Result::invalidArgumentFailure('This library path is no longer configured: ' . $missing[0] . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($added === 0) {
            return Result::successWithArray(['added' => 0], 'Every checked path already names this media server.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $savedResult = $this->persistLibraries($entries, requirePathsExist: true, keepUnsubmittedWorkFolders: false);
        if ($savedResult->isFailure()) {
            return $savedResult;
        }
        ['before' => $before, 'after' => $libraryModels] = $savedResult->getValue();

        $this->recordLibraryChanges($before, $libraryModels);

        return Result::successWithArray(['added' => $added], 'Added ' . LogText::name($connection->name) . ' to ' . $added . ' library path(s).')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every entry saved now, libraries and work folders, in the shape a save takes.
     *
     * @return list<array<string, mixed>>
     */
    private function configuredEntries(): array
    {
        return array_map(
            static fn(Library $library): array => $library->toConfigArray(),
            $this->libraryRegistry->getLibrariesAndWorkFolders(),
        );
    }

    /**
     * The id map with each side spelled as {@see ConfigNormalizer} spells a library id, and
     * every entry that names no change left out.
     *
     * @param array<string, string> $previousKeys
     * @return array<string, string>
     */
    private static function sanitizedPreviousKeys(array $previousKeys): array
    {
        $sanitized = [];
        foreach ($previousKeys as $configKey => $previousKey) {
            $configKey = ConfigNormalizer::sanitizeKey((string) $configKey);
            $previousKey = ConfigNormalizer::sanitizeKey($previousKey);
            if ($configKey !== '' && $previousKey !== '' && $configKey !== $previousKey) {
                $sanitized[$configKey] = $previousKey;
            }
        }

        return $sanitized;
    }

    /**
     * Writes imported entries over the libraries and the work folders, for
     * {@see LibrariesAndConnectionsImport}. An imported path need not exist on this machine, a
     * path that names no folder stays as the library's refused path, and no background runner is
     * started, because an import runs at a start or in a restore. A path may name a connection the
     * tables do not hold, which a document from before can, and it then names none.
     *
     * @param list<array<string, mixed>> $entries every library and work folder the tables keep
     * @return Result<mixed>
     */
    public function importLibraries(array $entries): Result
    {
        $saved = $this->persistLibraries($entries, requirePathsExist: false, keepUnsubmittedWorkFolders: false, keepBlankPaths: true, imported: true);
        if ($saved->isSuccess()) {
            $this->recordLibraryChanges($saved->getValue()['before'], $saved->getValue()['after']);
        }

        return $saved;
    }

    /**
     * Every connection a library path names now.
     *
     * @return list<string>
     */
    private function namedConnectionIds(): array
    {
        $ids = [];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            array_push($ids, ...$library->connectionIds());
        }

        return array_values(array_unique($ids));
    }

    /**
     * Writes $libraries to the tables, recomputes the file affinity when the save moved a path,
     * and writes the copy.
     *
     * @param array<int|string, mixed> $libraries
     * @param list<string> $acknowledgedPaths
     * @param array<string, string> $previousKeys new library id => previous id
     * @return Result<array{before: array<string, Library>, after: list<Library>, affinity_paths: list<string>}>
     */
    private function persistLibraries(
        array $libraries,
        bool  $requirePathsExist,
        array $acknowledgedPaths = [],
        bool  $keepUnsubmittedWorkFolders = true,
        array $previousKeys = [],
        bool  $keepBlankPaths = false,
        bool  $deferAffinity = false,
        bool  $imported = false,
    ): Result {
        $databaseBeforeResult = $this->libraryRepository->snapshotConfig()->log($this->resultHandler, __METHOD__);
        if ($databaseBeforeResult->isFailure()) {
            return $databaseBeforeResult;
        }
        $databaseBefore = $databaseBeforeResult->getValue();

        $affinityBeforeResult = $this->libraryRepository->affinityInputs()->log($this->resultHandler, __METHOD__);
        if ($affinityBeforeResult->isFailure()) {
            return $affinityBeforeResult;
        }

        $before = [];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $existing) {
            $before[$existing->id] = $existing;
        }

        if ($keepUnsubmittedWorkFolders) {
            $mergedResult = $this->withUnsubmittedWorkFolders($libraries);
            if ($mergedResult->isFailure()) {
                return $mergedResult;
            }
            $libraries = $mergedResult->getValue();
        }

        if ($requirePathsExist) {
            $acknowledgedPaths = array_values(array_unique(
                array_merge($acknowledgedPaths, $this->alreadyConfiguredPaths()),
            ));
        }

        $keptBlankPaths = $keepBlankPaths ? null : [];
        if ($keptBlankPaths !== null) {
            $libraries = self::withRefusedPaths($libraries, $before, $databaseBefore, $previousKeys, $keptBlankPaths);
        }

        // The connections are needed to validate each library path's connection reference.
        $connections = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $connections[$connection->id] = $connection;
        }
        $librariesResult = $this->configNormalizer->normalizeLibraries($libraries, $connections, requirePathsExist: $requirePathsExist, mountMap: $this->config->getMountMap(), acknowledgedPaths: $acknowledgedPaths, missingConnections: $imported ? null : [], keptBlankPaths: $keptBlankPaths);
        if ($librariesResult->isFailure()) {
            return $librariesResult;
        }
        $libraryModels = $librariesResult->getValue();
        $configuredKeys = [];
        foreach ($before as $library) {
            foreach ($library->paths as $libraryPath) {
                $configuredKeys[PathNormalizer::onDiskKey($libraryPath->path)] = true;
            }
        }
        foreach ($libraryModels as $library) {
            foreach ($library->paths as $libraryPath) {
                $refusal = AppFileBoundary::folderRefusal($libraryPath->path, $this->config);
                // A path a person adds is asked. One already configured keeps running, and Settings, Status warns of it.
                if ($refusal === null && $requirePathsExist && !isset($configuredKeys[PathNormalizer::onDiskKey($libraryPath->path)])) {
                    $refusal = $this->appFolderPlaces->pathRefusal($libraryPath->path);
                }
                if ($refusal !== null) {
                    return Result::invalidArgumentFailure($refusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
                }
            }
        }

        // One transaction, so a failure changes nothing.
        $syncResult = $this->libraryRepository->syncFromConfig($libraryModels, $previousKeys);
        if ($syncResult->isFailure()) {
            return $syncResult;
        }
        $this->afterChange(CacheNamespace::CONFIG_LIBRARIES);

        $this->purgeRemovedPaths($syncResult);

        $affinityResult = $this->recomputeAffinityIfPathsMoved($affinityBeforeResult->getValue(), $deferAffinity);
        if ($affinityResult->isFailure()) {
            return $affinityResult;
        }

        return Result::successWithArray(
            ['before' => $before, 'after' => $libraryModels, 'affinity_paths' => $affinityResult->getValue()],
            'Libraries written to the database.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Has every worker read the namespaces again, and writes the copy of the libraries and the
     * connections, after a change the database has committed. A copy that fails to write is
     * logged by {@see LibrariesAndConnectionsCopy::write()}, and the next change writes it again.
     */
    private function afterChange(string ...$namespaces): void
    {
        foreach ($namespaces as $namespace) {
            $this->versionedCache->bump($namespace)->log($this->resultHandler, __METHOD__);
        }
        $this->copy->write()->log($this->resultHandler, __METHOD__);
    }

    /**
     * Points the files under the paths a save left to its caller at the libraries that own them
     * now, see `$deferAffinity` of {@see saveLibraries()}, and takes the paths off the list the
     * save owed.
     *
     * @param list<string> $paths The save's `affinity_paths`.
     * @return Result<mixed>
     */
    public function settleDeferredAffinity(array $paths): Result
    {
        $recompute = $this->libraryRepository->recomputeMediaFileLibraryAffinityUnder($paths)->log($this->resultHandler, __METHOD__);
        if ($recompute->isFailure()) {
            return $recompute;
        }

        return $this->writeOwedAffinity(array_values(array_diff($this->owedAffinity(), $paths)));
    }

    /**
     * Points the files under every path a save left owed at their libraries, for a start after a
     * process that stopped between a save and {@see settleDeferredAffinity()}. A start with
     * nothing owed reads one setting.
     *
     * @return Result<mixed>
     */
    public function settleOwedAffinity(): Result
    {
        $owed = $this->owedAffinity();

        return $owed === []
            ? Result::noOp('No library path owes its files a new library.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : $this->settleDeferredAffinity($owed);
    }

    /** @return list<string> */
    private function owedAffinity(): array
    {
        $owed = Json::decodeValue(Cast::toString($this->getSettingValue(self::KEY_AFFINITY_OWED, '[]')), $problem);

        return is_array($owed) ? array_values(array_filter(array_map(Cast::toString(...), $owed), static fn(string $path): bool => $path !== '')) : [];
    }

    /**
     * @param list<string> $paths
     * @return Result<mixed>
     */
    private function writeOwedAffinity(array $paths): Result
    {
        return $paths === []
            ? $this->appSettingsRepository->softDeleteKeys([self::KEY_AFFINITY_OWED])
            : $this->appSettingsRepository->upsertRaw(self::KEY_AFFINITY_OWED, Json::encodeValue(array_values(array_unique($paths))) ?? '[]');
    }

    /**
     * Points the files under each library path the save added, removed, or gave another
     * library at the library that owns them now, and answers the paths it left for the caller.
     *
     * The affinity reads the active library paths and their libraries and nothing else a save
     * writes, so a save that changes only media servers, access, watch, type, depth or a
     * manager moves no file, and a path that kept its library moves none of its files. Only
     * the files under the changed paths are read, see
     * {@see LibraryRepository::recomputeMediaFileLibraryAffinityUnder()}.
     *
     * @param list<array{library_id: int, path: string}> $before
     * @return Result<list<string>> the changed paths when `$defer` leaves them to the caller,
     *         otherwise an empty list
     */
    private function recomputeAffinityIfPathsMoved(array $before, bool $defer): Result
    {
        $afterResult = $this->libraryRepository->affinityInputs()->log($this->resultHandler, __METHOD__);
        if ($afterResult->isFailure()) {
            return $afterResult;
        }
        $changed = self::changedAffinityPaths($before, $afterResult->getValue());
        if ($changed === []) {
            return Result::successWithArray([], 'No library path moved, so the file library affinity stands.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if ($defer) {
            $owed = $this->writeOwedAffinity([...$this->owedAffinity(), ...$changed]);
            if ($owed->isFailure()) {
                return $owed;
            }

            return Result::successWithArray($changed, 'The files under the changed library paths are pointed at their libraries after the answer.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $recompute = $this->libraryRepository->recomputeMediaFileLibraryAffinityUnder($changed)->log($this->resultHandler, __METHOD__);

        return $recompute->isFailure()
            ? $recompute
            : Result::successWithArray([], $recompute->getMessage(), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The paths one list of active library paths holds with a library the other does not give
     * it, from either side, so an added, a removed, and a moved path are each named once.
     *
     * @param list<array{library_id: int, path: string}> $before
     * @param list<array{library_id: int, path: string}> $after
     * @return list<string>
     */
    private static function changedAffinityPaths(array $before, array $after): array
    {
        $changed = [];
        foreach ([[$before, $after], [$after, $before]] as [$side, $other]) {
            $otherKeys = [];
            foreach ($other as $input) {
                $otherKeys[$input['library_id'] . "\t" . $input['path']] = true;
            }
            foreach ($side as $input) {
                if (!isset($otherKeys[$input['library_id'] . "\t" . $input['path']])) {
                    $changed[$input['path']] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($changed));
    }

    /**
     * The submitted entries with the saved paths that name no folder. A caller reads
     * its entries without them, and leaving one out would remove the files it stands for. One whose
     * library is submitted with every path the database holds of it is left out, because nothing
     * is removed by that.
     *
     * @param array<int|string, mixed> $libraries
     * @param array<string, Library> $before
     * @param list<Library> $databaseBefore
     * @param array<string, string> $previousKeys new library id => previous id
     * @param array<string, list<string>> $kept filled with what was added, by library id
     * @return array<int|string, mixed>
     */
    private static function withRefusedPaths(array $libraries, array $before, array $databaseBefore, array $previousKeys, array &$kept): array
    {
        $stored = [];
        foreach ($databaseBefore as $library) {
            $stored[$library->id] = array_map(static fn(LibraryPath $path): string => PathNormalizer::onDiskKey($path->path), $library->paths);
        }
        foreach ($libraries as $index => $definition) {
            if (!is_array($definition)) {
                continue;
            }
            $id = ConfigNormalizer::sanitizeKey(Cast::toString($definition['config_key'] ?? $definition['id'] ?? $definition['name'] ?? ''));
            $previous = $previousKeys[$id] ?? $id;
            $refused = isset($before[$previous]) ? $before[$previous]->refusedPaths : [];
            if ($refused === []) {
                continue;
            }
            $submitted = is_array($definition['paths'] ?? null) ? $definition['paths'] : [];
            $keys = [];
            foreach ($submitted as $path) {
                $keys[] = PathNormalizer::onDiskKey(Cast::toString(is_array($path) ? $path['path'] ?? '' : ''));
            }
            $held = $stored[$previous] ?? [];
            if ($held !== [] && array_diff($held, $keys) === []) {
                continue;
            }
            $definition['paths'] = [...$submitted, ...$refused];
            $libraries[$index] = $definition;
            foreach ($refused as $path) {
                $kept[$id][] = Cast::toString($path['path'] ?? '');
            }
        }

        return $libraries;
    }

    /**
     * The submitted entries plus every work folder the caller did not submit.
     *
     * The settings page and a settings bundle submit libraries alone, and a save replaces
     * the whole list. A work folder they never showed would otherwise read as removed and have
     * its files soft-deleted. A submitted entry that takes a kept work folder's id or name is
     * refused, naming the work folder, because the `libraries` table keeps both unique.
     *
     * @param array<int|string, mixed> $libraries
     * @return Result<list<mixed>>
     */
    private function withUnsubmittedWorkFolders(array $libraries): Result
    {
        $submittedKinds = [];
        $submittedNames = [];
        foreach ($libraries as $definition) {
            if (!is_array($definition)) {
                continue;
            }
            $name = trim(Cast::toString($definition['name'] ?? ''));
            $id = ConfigNormalizer::sanitizeKey(Cast::toString($definition['config_key'] ?? $definition['id'] ?? $name));
            $submittedKinds[$id] = strtolower(trim(Cast::toString($definition['kind'] ?? '')));
            $submittedNames[$name !== '' ? $name : $id] = $id;
        }

        $merged = array_values($libraries);
        foreach ($this->libraryRegistry->getWorkFolders() as $workFolder) {
            $submittedKind = $submittedKinds[$workFolder->id] ?? null;
            if ($submittedKind === LibraryKind::WorkFolder->value) {
                continue;
            }

            $takenBy = $submittedKind !== null ? $workFolder->id : ($submittedNames[$workFolder->name] ?? null);
            if ($takenBy !== null) {
                return Result::invalidArgumentFailure(sprintf(
                    'The library %s uses the ID or name of the work folder "%s" at "%s". Choose another ID and name for the library.',
                    $takenBy,
                    LogText::name($workFolder->name),
                    implode(', ', array_map(static fn(LibraryPath $path): string => $path->path, $workFolder->paths)),
                ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }

            $merged[] = $workFolder->toConfigArray();
        }

        return Result::successWithArray($merged, '', LogLevel::Debug);
    }

    /**
     * Name the connections this save added or removed; failing that, say the settings
     * changed. A save that rewrote the same values records nothing.
     *
     * @param array<string, Connection> $before keyed by connection id
     * @param array<int|string, Connection> $after
     */
    private function recordConnectionChanges(array $before, array $after): void
    {
        $now = [];
        foreach ($after as $connection) {
            $now[$connection->id] = $connection;
        }

        $named = false;
        foreach ($now as $id => $connection) {
            if (!isset($before[$id])) {
                $this->eventRecorder->record(EventType::ConnectionChanged, sprintf(
                    'Added the %s connection "%s".',
                    $this->connectionTypeLabel($connection),
                    $connection->name !== '' ? $connection->name : $connection->id,
                ));
                $named = true;
            }
        }
        foreach ($before as $id => $connection) {
            if (!isset($now[$id])) {
                $this->eventRecorder->record(EventType::ConnectionChanged, sprintf(
                    'Removed the %s connection "%s".',
                    $this->connectionTypeLabel($connection),
                    $connection->name !== '' ? $connection->name : $connection->id,
                ));
                $named = true;
            }
        }

        if ($named) {
            return;
        }
        if ($this->connectionsToConfigArray($before) !== $this->connectionsToConfigArray($now)) {
            $this->eventRecorder->record(EventType::ConnectionChanged, 'Connection settings were updated.');
        }
    }

    /**
     * The same, for libraries. A library whose id changed is compared under its new id, so
     * the change reads as an update rather than an addition and a removal.
     *
     * @param array<string, Library> $before keyed by library id
     * @param array<int|string, Library> $after
     * @param array<string, string> $previousKeys new library id => previous id
     */
    private function recordLibraryChanges(array $before, array $after, array $previousKeys = []): void
    {
        $now = [];
        foreach ($after as $library) {
            $now[$library->id] = $library;
        }
        foreach ($previousKeys as $configKey => $previousKey) {
            if (isset($before[$previousKey]) && !isset($before[(string) $configKey])) {
                $before[(string) $configKey] = $before[$previousKey];
                unset($before[$previousKey]);
            }
        }

        $this->oweMergeOfMovedChoices($now);

        $named = false;
        foreach ($now as $id => $library) {
            if (!isset($before[$id])) {
                $this->eventRecorder->record(EventType::LibraryChanged, sprintf(
                    'Added the %s "%s".',
                    $library->kind->label(),
                    $library->name !== '' ? $library->name : $library->id,
                ));
                $named = true;
            }
        }
        foreach ($before as $id => $library) {
            if (!isset($now[$id])) {
                $this->eventRecorder->record(EventType::LibraryChanged, sprintf(
                    'Removed the %s "%s".',
                    $library->kind->label(),
                    $library->name !== '' ? $library->name : $library->id,
                ));
                $named = true;
            }
        }

        if ($named) {
            return;
        }

        if ($this->librariesToConfigArray($before) !== $this->librariesToConfigArray($now)) {
            $this->eventRecorder->record(EventType::LibraryChanged, 'Library settings were updated.');
        }
    }

    /**
     * Owes a merge where the library paths' metadata choices are not those the last save saw,
     * because they rank the sources of the paths' titles. The next scan or Rebuild Title Metadata
     * pays it, whether the dialog or an import moved them. The hash is
     * kept only once the merge is owed.
     *
     * @param array<array-key, Library> $libraries
     */
    private function oweMergeOfMovedChoices(array $libraries): void
    {
        $hash = self::choicesHash($libraries);
        if ($hash === Cast::toString($this->getSettingValue(self::KEY_PATH_CHOICES))) {
            return;
        }
        $owed = $this->scanOwedMerges->record(0)->log($this->resultHandler, __METHOD__);
        if ($owed->isSuccess()) {
            $this->appSettingsRepository->upsertRaw(self::KEY_PATH_CHOICES, $hash)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * A hash of the metadata choices of every library path that has any, or '' where none has.
     *
     * @param array<array-key, Library> $libraries
     */
    private static function choicesHash(array $libraries): string
    {
        $choices = [];
        foreach ($libraries as $library) {
            foreach ($library->isWorkFolder() ? [] : $library->paths as $path) {
                $chosen = LibraryPathChoices::of($path);
                if (!$chosen->isEmpty()) {
                    $choices[$path->path] = $chosen->key();
                }
            }
        }
        ksort($choices);

        return $choices === [] ? '' : hash('sha256', serialize($choices));
    }

    /**
     * The comparable shape of a library set, for "did anything actually change?".
     *
     * @param array<string, Library> $libraries
     * @return list<array<string, mixed>>
     */
    private function librariesToConfigArray(array $libraries): array
    {
        $out = [];
        foreach ($libraries as $library) {
            $out[] = $library->toConfigArray();
        }

        return $out;
    }

    /** The service name a user recognizes, such as `Sonarr` or `Plex`, not the stored key. */
    private function connectionTypeLabel(Connection $connection): string
    {
        $type = trim($connection->type);

        return $type === '' ? 'external' : ucfirst(strtolower($type));
    }

    /**
     * Every library path already saved.
     *
     * These are exempt from the check that the folder exists. That check is a typo guard
     * for what is being entered now rather than a standing health requirement. A path is
     * validated when it is typed, and after that the machine around it is free to change. A
     * NAS goes to sleep, a share is unmounted, and a drive letter is mapped only inside
     * somebody's login session. None of that stops the user renaming a different library or
     * adding a path somewhere else.
     *
     * Without this, one unreachable path froze the entire page: every save round-trips the
     * whole library set, so ConfigNormalizer met the stale path again on each attempt and
     * refused the save with a line about the missing folder of a library the user never
     * touched. The only escape was to delete the path,
     * throwing away the configuration at the moment the storage behind it was away.
     *
     * It is read from the registry, which answers whether a path was already saved. A path the submission introduces is absent from it and is still
     * checked. A work folder's path counts, because the save keeps it.
     *
     * @return list<string>
     */
    private function alreadyConfiguredPaths(): array
    {
        $paths = [];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            foreach ($library->paths as $path) {
                if ($path->path !== '') {
                    $paths[] = $path->path;
                }
            }
        }

        return $paths;
    }

    /**
     * Whether this machine can reach a candidate library path, and whether the app can write
     * into it.
     *
     * The write answer is a probe rather than a permission bit, for the reason
     * {@see \App\Core\Files\DirectoryWriteProbe} states, and it is asked here because a person
     * naming a path is a deliberate action the app may be slow inside. It goes through
     * {@see \App\Core\Files\UnreachableRootGuard}, so a share that has already answered too
     * slowly costs no timeout, and a skipped probe reports `writable` as null, meaning not
     * checked rather than refused. No probe runs while Library Access is read only or inside
     * a library marked read only, so `writable` is null there too.
     *
     * An import and a restore never call this. They ask {@see \App\Library\Access\LibraryPathPresence},
     * which writes nothing.
     *
     * Nothing is recorded. The row belongs to a configured library path, and a path being
     * typed or inspected is neither, so the verdict is reported and thrown away. A saved path
     * is recorded by {@see \App\Web\Controllers\LibraryController::upsertPath()}.
     *
     * @return Result<array{path: string, exists: bool, writable: bool|null, detail: string}>
     */
    public function verifyLibraryPath(string $path): Result
    {
        $normalizedPath = $this->mountMapResolver->resolveForMatch($path);
        if ($normalizedPath === '') {
            return Result::invalidArgumentFailure('Path is required.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // A share is asked from a child, so a silent one reads as absent at once and the write
        // probe runs only on storage that has just answered.
        $exists = $this->unreachableRootGuard->directoryExists($normalizedPath) === true;
        $probe = $exists && $this->mayProbeWrite($normalizedPath) ? $this->probeWrite($normalizedPath) : null;

        return Result::successWithArray([
            'path'     => $normalizedPath,
            'exists'   => $exists,
            // Null covers both "there was nothing to probe" and "the probe was skipped",
            // which read the same way to a caller: this says nothing about writing.
            'writable' => $probe === null || $probe->status === WriteProbeStatus::Unknown
                ? null
                : $probe->isWritable(),
            'detail'   => $probe === null ? '' : $probe->detail,
        ], 'Path verification completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a test file may be written into $path. Not while Library Access is read only,
     * and not inside a library marked read only, because the app writes nothing there and a
     * write answer would report a fault the user chose.
     */
    private function mayProbeWrite(string $path): bool
    {
        return !$this->writePolicy->isReadOnly()
            && $this->libraryRegistry->findLibraryPathForPath($path)?->readOnly !== true;
    }

    /** What a write into $path found, or null when the guard asked for it to be skipped. */
    private function probeWrite(string $path): ?WriteProbeResult
    {
        if (!$this->unreachableRootGuard->shouldProbe($path)) {
            return null;
        }

        $result = $this->directoryWriteProbe->probe($path);
        $this->unreachableRootGuard->recordProbe($path, $result->durationMs);

        return $result;
    }

    /**
     * Serialize normalized {@see Connection} models into the `connections`
     * object shape (keyed by id, id-less values).
     *
     * @param array<string, Connection> $connections
     * @return array<string, array<string, mixed>>
     */
    private function connectionsToConfigArray(array $connections): array
    {
        $out = [];
        foreach ($connections as $id => $connection) {
            $out[$id] = $connection->toConfigArray();
        }

        return $out;
    }

    private function getSettingValue(string $key, mixed $default = ''): mixed
    {
        $result = $this->appSettingsRepository->getByKey($key);
        if ($result->isFailure()) {
            $this->logger->debug('Failed loading the setting ' . $key . ', using default.', LogCategory::forClass(self::class));
            return $default;
        }

        $row = $result->getValue();
        if ($row === []) {
            return $default;
        }

        return $row['value'] ?? $default;
    }

    /**
     * Runs LibraryPathDeletionCleaner for every path the save removed. It runs before the
     * affinity is worked out again, so the cleaner sets deleted_at and the recompute touches only
     * live rows.
     *
     * Files under a path some library still configures stay live, and the recompute moves
     * them to that library.
     *
     * @param Result $syncResult the save's result, whose value may contain 'removed_paths'.
     * @phpstan-param Result<mixed> $syncResult
     */
    private function purgeRemovedPaths(Result $syncResult): void
    {
        /** @var array{removed_paths?: array{library_path_deleted?: list<string>, library_deleted?: list<string>}} $data */
        $data = $syncResult->isSuccess() ? $syncResult->getValue() : [];
        $removedPaths = $data['removed_paths'] ?? [];
        if (!is_array($removedPaths)) {
            return;
        }

        // media_files.deleted_at must be the canonical DB timestamp format, not
        // DATE_ATOM (which stored a non-sortable "…+00:00" string in the column).
        $now = DbClock::now();
        $allPaths = [];

        foreach ($removedPaths['library_path_deleted'] ?? [] as $path) {
            if (is_string($path) && $path !== '') {
                $allPaths[$path] = DeleteReason::LIBRARY_PATH_DELETED;
            }
        }
        foreach ($removedPaths['library_deleted'] ?? [] as $path) {
            if (is_string($path) && $path !== '') {
                $allPaths[$path] = DeleteReason::LIBRARY_DELETED;
            }
        }

        if ($allPaths === []) {
            return;
        }

        // A removed path can still be configured, under another library or in a folder above
        // or below it. Its files stay, because they still belong to a library. Without the
        // live paths there is no telling, so nothing is soft-deleted.
        $liveResult = $this->libraryRepository->affinityInputs()->log($this->resultHandler, __METHOD__);
        if ($liveResult->isFailure()) {
            $this->logger->warning('Library path deletion cleanup skipped, because the configured paths could not be read: ' . $liveResult->getMessage(), LogCategory::forClass(self::class));
            return;
        }
        $livePaths = array_map(static fn(array $input): string => $input['path'], $liveResult->getValue());

        foreach ($allPaths as $path => $reason) {
            $path = (string) $path;
            $keptPaths = [];
            foreach ($livePaths as $livePath) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($livePath, $path)) {
                    $this->logger->debug(sprintf('Kept the files under "%s", because "%s" is still a library path.', LogText::path($path), LogText::path($livePath)), LogCategory::forClass(self::class));
                    continue 2;
                }
                if (PathNormalizer::isAncestorOrEqualOnDisk($path, $livePath)) {
                    $keptPaths[] = $livePath;
                }
            }

            $cleanupResult = $this->libraryPathDeletionCleaner->softDeleteFilesForRemovedPath($path, $now, $reason, $keptPaths);
            $this->resultHandler->log($cleanupResult, __METHOD__);
            if ($cleanupResult->isFailure()) {
                $this->logger->warning(sprintf(
                    'Library path deletion cleanup failed for "%s": %s',
                    LogText::path($path),
                    $cleanupResult->getMessage(),
                ), LogCategory::forClass(self::class));
            }
        }
    }
}

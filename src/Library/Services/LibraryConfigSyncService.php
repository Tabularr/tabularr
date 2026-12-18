<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\LibraryProjection;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\MissingConnections;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\Migration\SharedCopyHold;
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
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\BulkDeletionAssessment;
use App\Library\Cleanup\BulkDeletionGuard;
use App\Library\Cleanup\HeldAnswer;
use App\Library\Cleanup\HeldConfigRemoval;
use App\Library\Cleanup\HeldLibraries;
use App\Library\Cleanup\HeldRemoval;
use App\Library\Cleanup\LibraryPathDeletionCleaner;
use App\Library\Exclusions\AppFolderPlaces;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Libraries\Location\MediaLocationMoveJournal;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\MediaServer\MediaServerIdentityRefresh;
use App\Realtime\Mercure\Events\ConnectionsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

class LibraryConfigSyncService implements LibraryProjection
{
    private const string KEY_LAST_SYNCED_AT = 'config_sync.last_synced_at';
    private const string KEY_LAST_SYNC_DIRECTION = 'config_sync.last_sync_direction';
    private const string KEY_FILE_MTIME = 'config_sync.config_json_mtime';
    private const string KEY_FILE_HASH = 'config_sync.config_json_hash';
    private const string KEY_SCHEMA_VERSION = 'config_sync.schema_version';

    /** The library paths' metadata choices the last save or sync saw, as {@see choicesHash()} gives them. */
    private const string KEY_PATH_CHOICES = 'config_sync.path_choices_hash';

    /** Key holding the deadline of the worker currently running the sync. */
    private const string KEY_SYNC_CLAIM = 'config_sync.claimed_until';
    /**
     * When the unattended sync of a config.json that failed on the database is tried again,
     * stored as `<unix time>:<sha1 of that config.json>`.
     */
    private const string KEY_FAILED_HOLD = 'config_sync.failed_hold';

    /** How many of the folders Keep left read only its answer names. */
    private const int KEPT_FOLDERS_NAMED = 5;

    /**
     * The refusal of a save of the connections or the libraries on a data root that names another
     * root's shared database copy, as {@see SharedCopyHold::refusesSaves()} decides it.
     */
    public const string SHARED_COPY_SAVE_REFUSAL = 'Nothing was saved, because this data root uses the shared database copy of another data root. '
        . 'To change the connections or the libraries, use a private data root that holds its own copy of the database.';

    public function __construct(
        private readonly Config                     $config,
        private readonly AppSettingsRepository      $appSettingsRepository,
        private readonly LibraryRepository          $libraryRepository,
        private readonly ConnectionRepository       $connectionRepository,
        private readonly LibraryPathDeletionCleaner $libraryPathDeletionCleaner,
        private readonly ResultHandler              $resultHandler,
        private readonly LoggerInterface            $logger,
        private readonly ConfigNormalizer           $configNormalizer,
        private readonly ConfigJsonStore            $configJsonStore,
        private readonly ConnectionRegistry         $connectionRegistry,
        private readonly LibraryRegistry            $libraryRegistry,
        private readonly VersionedCache             $versionedCache,
        private readonly MountMapResolver           $mountMapResolver,
        private readonly BackgroundSupervisor       $backgroundSupervisor,
        private readonly MediaServerIdentityRefresh $mediaServerIdentityRefresher,
        private readonly EventRecorder              $eventRecorder,
        private readonly MediaFileScopeRepository   $mediaFileScopeRepository,
        private readonly BulkDeletionGuard          $bulkDeletionGuard,
        private readonly DirectoryWriteProbe        $directoryWriteProbe,
        private readonly UnreachableRootGuard       $unreachableRootGuard,
        private readonly MediaLocationMoveJournal   $mediaLocationMoveJournal,
        private readonly WritePolicy                $writePolicy,
        private readonly MissingConnections         $missingConnections,
        private readonly HeldLibraries              $heldLibraries,
        private readonly ScanOwedMergeRepository $scanOwedMerges,
        private readonly AppFolderPlaces            $appFolderPlaces,
        private readonly MercurePublisher           $publisher,
        private readonly SharedCopyHold             $sharedCopyHold,
    ) {}

    /**
     * Sync config.json into the database when its signature says it changed.
     *
     * The work is claimed rather than merely guarded. The mtime and hash guard below is a
     * read followed by an act, and every FrankenPHP worker in the pool runs it at the same
     * instant, because the boot pass in
     * {@see \App\Web\WebKernel::warmRuntimeBootstrap()} makes them near-simultaneous. So
     * after any config.json change every worker reads "not synced", passes the guard
     * together, and they all run the sync at once. That is not a duplicated no-op, because
     * it includes
     * {@see \App\Library\Libraries\LibraryRepository::recomputeMediaFileLibraryAffinity()},
     * a whole-table UPDATE measured at 5.8 s on the reference library, so N workers pile N of
     * them onto one SQLite writer at the worst moment.
     *
     * {@see AppSettingsRepository::claimUntil()} settles it in the one place they share.
     * One worker wins and does the work, and the rest return a no-op and read the result
     * the winner committed.
     *
     * A forced sync skips the claim. `$force` means a person saved settings and is waiting
     * for the outcome, and answering that someone else is doing it reports success for a
     * write that never happened.
     *
     * A sync that failed on the database holds the unattended syncs of the same config.json
     * for {@see SettingsRegistry::CONFIG_SYNC_FAILED_RETRY_SECONDS}. A damaged tabularr.db
     * fails the sync the same way each time, and the built-in server boots on every request,
     * so without the hold each request spent about two seconds on a library affinity update
     * that failed again, and the page that says to restore a backup answered that late. A
     * changed config.json and a forced sync are never held.
     *
     * Code held on the shared database copy, as {@see SharedCopyHold} says, never syncs, forced or
     * not, because its data root's config.json is not the one the copy's libraries and connections
     * come from. Another data root that names the copy's folder in `db_dir` would otherwise write
     * its own connections over the main checkout's.
     *
     * @return Result<mixed>
     */
    public function syncFromConfigIfNeeded(bool $force = false, string $direction = 'file_to_db'): Result
    {
        if ($this->sharedCopyHold->holdsThisCode()) {
            return Result::noOp(sprintf(
                'This config.json is not synced into the shared database copy %s, because this worktree\'s code is held on that copy, '
                . 'and the copy takes its libraries and connections only from the main checkout\'s data root.',
                LogText::path($this->sharedCopyHold->databasePath()),
            ), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // A media location move rewrites config.json before its commit, so config.json is
        // read only once no move is in flight and none was left half done.
        $moveResult = $this->mediaLocationMoveJournal
            ->settleInterrupted(fn(array $original): Result => $this->settleInterruptedMove($original))
            ->log($this->resultHandler, __METHOD__);
        if ($moveResult->isFailure()) {
            return $moveResult;
        }
        if ($moveResult->getValue()) {
            return Result::noOp('A media location move is running, so config.json is synced after it.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $signatureResult = $this->getFileSignature($this->config->getConfigJsonPath());
        if ($signatureResult->isFailure()) {
            return $signatureResult;
        }

        $signature = $signatureResult->getValue();
        /** @var array{config_json_mtime: int, config_json_hash: string} $status */
        $status = $this->getSyncStatus();

        /** @var array{mtime: int, hash: string} $signature */
        if (!$force && self::isStamped($status, $signature)) {
            $this->retireStaleHold();

            return Result::noOp('Config file and database sync metadata already match.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if (!$force) {
            $held = $this->failedSyncHold((string) $signature['hash']);
            if ($held !== null) {
                return $held;
            }
            $claim = $this->appSettingsRepository->claimUntil(
                self::KEY_SYNC_CLAIM,
                SettingsRegistry::CONFIG_SYNC_CLAIM_TTL_SECONDS,
            )->log($this->resultHandler, __METHOD__);
            if ($claim->isFailure()) {
                return $claim;
            }
            if (!$claim->getValue()) {
                return Result::noOp('Another worker is syncing config.json.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }

        try {
            // Another worker may have synced this same config.json between the read above and
            // this claim, because the claim is free again once that sync ends. Two web workers
            // that start after a hand edit do that about 9 ms apart, and the second then ran
            // the whole sync again: the library affinity update, every cache bump, and the
            // connections.changed event a second time. The stamp is read again under the claim.
            if (!$force && self::isStamped($this->getSyncStatus(), $signature)) {
                return Result::noOp('Another worker has synced this config.json.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            // A forced sync is a person acting, having saved settings or answered the
            // guard's own confirmation. Either way the intent the guard exists to ask for
            // is given, so only the unattended pass is guarded.
            $synced = $this->runSync($signature, $direction, guarded: !$force);
            if ($synced->isDatabaseFailure()) {
                $this->holdFailedSync((string) $signature['hash']);
            }

            return $synced;
        } finally {
            // The claim is released whatever happened, so a failed sync is retried by the
            // next caller rather than after the claim's crash-guard deadline. Only a
            // process that dies mid-sync leaves the deadline to do that job.
            if (!$force) {
                $this->appSettingsRepository->releaseClaim(self::KEY_SYNC_CLAIM)
                    ->log($this->resultHandler, __METHOD__);
            }
        }
    }

    /**
     * Whether the sync status names this signature of config.json, so its contents are already in
     * the database.
     *
     * @param array<string, mixed> $status
     * @param array{mtime: int, hash: string} $signature
     */
    private static function isStamped(array $status, array $signature): bool
    {
        return Cast::toInt($status['config_json_mtime'] ?? 0) === (int) $signature['mtime']
            && Cast::toString($status['config_json_hash'] ?? '') === (string) $signature['hash'];
    }

    /**
     * The no-op that answers an unattended sync while the hold of a sync that failed on the
     * database for this config.json lasts, or null when there is no such hold.
     *
     * @return Result<mixed>|null
     */
    private function failedSyncHold(string $hash): ?Result
    {
        $stored = Cast::toString($this->getSettingValue(self::KEY_FAILED_HOLD, ''));
        [$until, $heldHash] = array_pad(explode(':', $stored, 2), 2, '');
        $until = (int) $until;
        // An end farther away than a hold lasts was written by a clock that ran ahead and was
        // set right since, so it holds nothing, or the sync would wait until the clock got there.
        if ($heldHash !== $hash || $until <= time() || $until > time() + SettingsRegistry::CONFIG_SYNC_FAILED_RETRY_SECONDS) {
            return null;
        }

        return Result::noOp(sprintf(
            'The last sync of this config.json failed on the database, so Tabularr tries it again in %d seconds.',
            $until - time(),
        ), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Holds the unattended syncs of this config.json after a sync of it failed on the database. */
    private function holdFailedSync(string $hash): void
    {
        $until = time() + SettingsRegistry::CONFIG_SYNC_FAILED_RETRY_SECONDS;
        $this->appSettingsRepository->upsertRaw(self::KEY_FAILED_HOLD, $until . ':' . $hash)
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Makes config.json agree with the database after a media location move that stopped
     * before it finished. The move stamps the signature of the config.json it wrote inside its
     * transaction, so a stored hash that matches the file means the move committed. Any other
     * hash means the database still names the old location, and config.json goes back to
     * `$original`.
     *
     * @param array<string, mixed> $original
     * @return Result<mixed>
     */
    private function settleInterruptedMove(array $original): Result
    {
        $configPath = $this->config->getConfigJsonPath();
        $signatureResult = $this->getFileSignature($configPath);
        if ($signatureResult->isFailure()) {
            return $signatureResult;
        }
        $storedHash = Cast::toString($this->getSyncStatus()['config_json_hash'] ?? '');
        if ($storedHash === Cast::toString($signatureResult->getValue()['hash'] ?? '')) {
            return Result::noOp('The interrupted media location move had committed.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $restored = $this->configJsonStore->mutate($configPath, static fn(array $document): array => $original)
            ->log($this->resultHandler, __METHOD__);
        if ($restored->isFailure()) {
            return $restored;
        }
        $this->logger->warning(
            'A media location move stopped before its database changes were saved, so config.json was put back as it was before the move.',
            LogCategory::forClass(self::class),
        );

        return Result::success('config.json restored after an interrupted media location move.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The unattended sync, so the bulk removal guard still decides a config.json that would
     * retire paths.
     *
     * @return Result<mixed>
     */
    public function projectLibrariesFromConfig(): Result
    {
        return $this->syncFromConfigIfNeeded();
    }

    /**
     * The sync itself, once this caller has established it is the one to do it.
     *
     * @param array{mtime: int, hash: string} $signature
     * @param list<Library>|null $libraries the entries of config.json, or null to read them
     * @return Result<mixed>
     */
    private function runSync(array $signature, string $direction, bool $guarded = false, ?array $libraries = null): Result
    {
        // config.json changed since the last sync, or a person asked for one, so every cache built
        // from the file is read again, as a save in the app has it read again. A hand edit synced
        // by bin/run.php then reaches the web workers and the runner on their next request or pass
        // rather than at their next restart. The bump comes before the libraries are read, so a
        // long-lived worker that cached the file before the edit syncs what the file holds now.
        foreach ([CacheNamespace::CONFIG_GLOBAL, CacheNamespace::CONFIG_CONNECTIONS, CacheNamespace::CONFIG_LIBRARIES] as $namespace) {
            $this->versionedCache->bump($namespace)->log($this->resultHandler, __METHOD__);
        }

        // Work folders are config.json entries too, and an entry left out here is soft-deleted.
        $libraries ??= $this->libraryRegistry->getLibrariesAndWorkFolders();

        // The connections come before the guard, because nothing of them is lost: one that is
        // missing from config.json stops being used and keeps its data. A config.json that lost
        // everything is refused below, and Settings must name the missing connections then too.
        // A block that cannot be read names no connection, so it is refused rather than synced.
        $connections = $this->fileConnections();
        if ($connections->isFailure()) {
            return $connections;
        }
        $connectionSyncResult = $this->syncConnections(array_values($connections->getValue()));
        if ($connectionSyncResult->isFailure()) {
            return $connectionSyncResult;
        }
        // The map from library path to connection joins the table just written, so it is read
        // again only now, as after a save of the connections. Each open page that says what a
        // piece of work needs reads it again too.
        $this->versionedCache->bump(CacheNamespace::LIBRARY_PATHS)->log($this->resultHandler, __METHOD__);
        $this->publisher->publishEvent(MercureTopics::tasks(), new ConnectionsChangedEvent())->log($this->resultHandler, __METHOD__);
        $this->reportLostReferences($libraries, $connections->getValue());

        // This runs before any library is written. The reconciliation reads config.json and
        // nothing else, never the filesystem, so a config.json that does not know about
        // this database looks the same as a config.json that means it. On a 138,000-row
        // copy the first shape soft-deleted 136,000 rows in about 7 seconds with nothing logged
        // above INFO, and the paths it removed did not exist on that machine. No signal in
        // the input separates the two, which is why the size of the removal is the
        // signal.
        if ($guarded) {
            $assessmentResult = $this->assessConfiguredRemoval($libraries);
            if ($assessmentResult->isFailure()) {
                return $this->refuseUnmeasuredRemoval($assessmentResult->getMessage());
            }

            $assessment = $assessmentResult->getValue();
            if ($assessment !== null && $assessment->trips()) {
                return $this->refuseBulkRemoval($assessment);
            }
        }

        $syncResult = $this->libraryRepository->syncFromConfig($libraries);
        if ($syncResult->isFailure()) {
            return $syncResult;
        }

        $this->purgeRemovedPaths($syncResult);

        $affinityResult = $this->libraryRepository->recomputeMediaFileLibraryAffinity()
            ->log($this->resultHandler, __METHOD__);
        if ($affinityResult->isFailure()) {
            return $affinityResult;
        }

        $metaResult = $this->persistSyncMetadata($signature, $direction);
        if ($metaResult->isFailure()) {
            return $metaResult;
        }
        $this->oweMergeOfMovedChoices($libraries);

        // The sync completed, so whatever the guard refused earlier is settled: either the
        // config was fixed or the user confirmed it. Clearing here rather than in the
        // health check keeps that check a pure reader.
        $this->clearBlockedRemoval();

        return Result::successWithArray([
            'signature' => $signature,
            'direction' => $direction,
        ], 'Config synced to database.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Syncs the connections table, says which connections went missing, and counts what each of
     * those holds. Only the keys in `$deletedKeys` owe a clear of their data.
     *
     * @param list<Connection> $connections
     * @param list<string> $deletedKeys
     * @return Result<array{synced_count: int, missing: list<string>, retyped_keys: list<string>}>
     */
    private function syncConnections(array $connections, array $deletedKeys = [], bool $undoesDeletion = false): Result
    {
        $synced = $this->connectionRepository->syncFromConfig($connections, $deletedKeys, $undoesDeletion);
        if ($synced->isFailure()) {
            return $synced;
        }
        ['missing' => $missing, 'retyped_keys' => $retypedKeys] = $synced->getValue();
        // The sync is committed, and the next one counts what this one could not.
        $this->missingConnections->settle($retypedKeys)->log($this->resultHandler, __METHOD__);
        if ($missing !== [] && !$undoesDeletion) {
            $this->logger->warning(sprintf(
                'Missing from config.json: %s. Tabularr stopped using %s and cleared nothing. ' . SettingsPath::Connections->value . ' can clear the data or add the connection again.',
                ListWords::joined($missing),
                count($missing) === 1 ? 'the connection' : 'these connections',
            ), LogCategory::forClass(self::class));
        }

        return $synced;
    }

    /**
     * The connections config.json has now, read from the file. The registry answers with none when
     * one entry cannot be read, and with what an earlier read found until its cache is bumped.
     *
     * @return Result<array<string, Connection>>
     */
    private function fileConnections(): Result
    {
        $document = $this->configJsonStore->read($this->config->getConfigJsonPath());

        return $document->isFailure() ? $document : $this->configNormalizer->normalizeConnections((array) ($document->getValue()['connections'] ?? []));
    }

    /**
     * Names the connections a library path names and config.json does not have, which serve no
     * path until they are added again.
     *
     * @param list<Library> $libraries
     * @param array<string, Connection> $connections
     */
    private function reportLostReferences(array $libraries, array $connections): void
    {
        $lost = [];
        foreach ($libraries as $library) {
            foreach ($library->connectionIds() as $id) {
                if (!isset($connections[$id])) {
                    $lost[$id] = true;
                }
            }
        }
        if ($lost !== []) {
            $this->logger->info('Library paths name connections config.json does not have: ' . implode(', ', array_keys($lost)) . '.', LogCategory::forClass(self::class));
        }
    }

    /** Whether config.json holds an edit no sync has applied, which a save must leave for the next sync. */
    private function hasUnsyncedEdit(string $configPath): bool
    {
        $signature = $this->getFileSignature($configPath);
        $stored = Cast::toString($this->getSyncStatus()['config_json_hash'] ?? '');

        return $stored !== '' && $signature->isSuccess() && $stored !== Cast::toString($signature->getValue()['hash'] ?? '');
    }

    /**
     * Save connections to config.json and sync them to the connections table only. It does
     * not touch libraries or paths, and it does not recompute media file affinity.
     *
     * A connection that is gone from `$connections` keeps its data and is reported as missing,
     * unless `$deletedKeys` names it: an import, a restored backup, or a config.json that lost it
     * never asked anyone.
     *
     * @param array<int|string, mixed> $connections
     * @param list<string> $deletedKeys the connections someone chose to delete, with their data
     * @return Result<mixed>
     */
    public function saveConnections(array $connections, array $deletedKeys = []): Result
    {
        $sharedCopy = $this->sharedCopySaveRefusal();
        if ($sharedCopy !== null) {
            return $sharedCopy;
        }

        $configPath = $this->config->getConfigJsonPath();
        $documentResult = $this->configJsonStore->read($configPath)->log($this->resultHandler, __METHOD__);
        if ($documentResult->isFailure()) {
            return $documentResult;
        }

        $databaseBeforeResult = $this->connectionRepository->snapshotConfig()->log($this->resultHandler, __METHOD__);
        if ($databaseBeforeResult->isFailure()) {
            return $databaseBeforeResult;
        }
        $databaseBefore = $databaseBeforeResult->getValue();

        // Snapshot before the write, so the event can name what was added or removed
        // rather than announcing that a form was submitted.
        $before = [];
        foreach ($this->connectionRegistry->getConnections() as $existing) {
            $before[$existing->id] = $existing;
        }
        $named = $this->storedConnectionIds();
        if (array_intersect($deletedKeys, $named) !== []) {
            return Result::invalidArgumentFailure('This connection is still assigned to one or more library paths. Remove those assignments first.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Normalize the incoming payload first. That rejects bad input early and produces
        // the typed models to serialize into the document and sync to the database.
        $connectionsResult = $this->configNormalizer->normalizeConnections($connections);
        if ($connectionsResult->isFailure()) {
            return $connectionsResult;
        }
        $connectionModels = $connectionsResult->getValue();

        // The database half runs first, and config.json only if it succeeded. See
        // {@see restoreDatabaseAfterFailedConfigWrite()} for why this order. syncFromConfig()
        // is one transaction, so a failure here changes nothing anywhere and config.json is
        // still the file the user had.
        $unsynced = $this->hasUnsyncedEdit($configPath);
        $connectionSyncResult = $this->syncConnections(array_values($connectionModels), $deletedKeys);
        if ($connectionSyncResult->isFailure()) {
            return $connectionSyncResult;
        }
        // A connection that takes an id a library path already names serves that path only once
        // the next sync projects it.
        $taken = [...array_keys(array_diff_key($connectionModels, $before)), ...$connectionSyncResult->getValue()['retyped_keys']];
        $unsynced = $unsynced || array_intersect($taken, $named) !== [];

        // The store owns the read, edit, validate and write cycle. Libraries are
        // untouched.
        $mutateResult = $this->configJsonStore->mutate(
            $configPath,
            function (array $document) use ($connectionModels): array {
                $document['connections'] = $this->connectionsToConfigArray($connectionModels);
                return $document;
            },
        );
        if ($mutateResult->isFailure()) {
            $this->restoreDatabaseAfterFailedConfigWrite(
                'connections',
                fn(): Result => $this->syncConnections($databaseBefore, undoesDeletion: true),
            );

            return $mutateResult;
        }

        // The on-disk connections changed, so the cross-worker registry cache is
        // invalidated. That is safe here, because the cache is built from config.json and
        // the mutate above wrote it.
        $this->versionedCache->bump(CacheNamespace::CONFIG_CONNECTIONS)->log($this->resultHandler, __METHOD__);
        // What a library path may name depends on the connections, so the libraries load again.
        $this->versionedCache->bump(CacheNamespace::CONFIG_LIBRARIES)->log($this->resultHandler, __METHOD__);

        // Only now the map from library path to connection, derived from the `connections`
        // table by
        // {@see \App\MediaManager\Repositories\MediaManagerSatelliteRepository::getLibraryPathConnections()},
        // which decides which Servarr a scanned path syncs against. It caches under
        // LIBRARY_PATHS, and this path changes the connection half of that join without
        // touching a library path, so nothing else invalidates it.
        //
        // The bump follows syncFromConfig() and never precedes it. A bump only tells other
        // workers to rebuild, and rebuilding reads the table this call is about to rewrite.
        // Bumping first opens a window where a concurrent worker re-caches the old rows
        // under the new version, and since nothing bumps again that staleness outlives the
        // save, which is the failure moving this map into VersionedCache set out to end.
        $this->versionedCache->bump(CacheNamespace::LIBRARY_PATHS)->log($this->resultHandler, __METHOD__);

        // This save synced the connections alone, so an edit of config.json that no sync has
        // applied, or a library path this save serves again, stays for the next sync to find.
        $metaResult = $unsynced ? Result::noOp() : $this->updateSyncMetadata($configPath, 'ui_to_file_to_db');
        if ($metaResult->isFailure()) {
            return $metaResult;
        }

        // Capture each media server's own identity now that the rows exist, such as the id
        // Emby's web client needs to resolve a deep link. The id is static, so making a link
        // wait for the next library walk to learn it costs far more than it saves.
        // This runs last and is best effort, because the save is already committed and an
        // unreachable server must not turn a successful settings save into an error.
        $this->mediaServerIdentityRefresher->refreshAll();

        $this->recordConnectionChanges($before, $connectionModels);
        // Each open page that says what a piece of work needs, such as a schedule's row that waits
        // for a media manager, reads it again. A publish that fails is logged, and the next page
        // load catches up.
        $this->publisher->publishEvent(MercureTopics::tasks(), new ConnectionsChangedEvent())->log($this->resultHandler, __METHOD__);

        return Result::successWithArray([
            'config_path'    => $configPath,
            'schema_version' => ConfigJsonStore::SCHEMA_VERSION,
        ], 'Connections saved and database synchronized.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Save libraries (and their paths) to config.json, sync to DB, and recompute
     * media file library affinity.
     *
     * It reads connections from the on-disk JSON for path validation and does not modify
     * the connections in the file.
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
     *        path already in config.json is exempt. See {@see alreadyConfiguredPaths()}.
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
     * @param LibraryWriteOrigin $origin Where the submitted entries come from, which decides what
     *        {@see heldRefusal()} refuses.
     * @param bool $deferAffinity True when the caller points the files at their new libraries
     *        itself, after it answers, by passing the value's `affinity_paths` to
     *        {@see LibraryRepository::recomputeMediaFileLibraryAffinityUnder()}. A path moved to
     *        another library rewrites the library of every file under it, which took 2.7 s for
     *        317,117 files, so the person who moved it is answered first. The save then leaves
     *        config.json unstamped and answers its hash as `config_hash`, and the caller passes both
     *        to {@see settleDeferredAffinity()}.
     * @return Result<mixed>
     */
    public function saveLibraries(
        array $libraries,
        bool  $requirePathsExist = true,
        array $acknowledgedPaths = [],
        bool  $keepUnsubmittedWorkFolders = true,
        array $previousKeys = [],
        bool  $keepBlankPaths = false,
        LibraryWriteOrigin $origin = LibraryWriteOrigin::Tables,
        bool  $deferAffinity = false,
    ): Result {
        $previousKeys = self::sanitizedPreviousKeys($previousKeys);
        $savedResult = $this->persistLibraries($libraries, $requirePathsExist, $acknowledgedPaths, $keepUnsubmittedWorkFolders, $previousKeys, $keepBlankPaths, $origin, $deferAffinity);
        if ($savedResult->isFailure()) {
            return $savedResult;
        }
        ['before' => $before, 'after' => $libraryModels, 'affinity_paths' => $affinityPaths, 'config_hash' => $configHash] = $savedResult->getValue();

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
            'config_path'    => $this->config->getConfigJsonPath(),
            'schema_version' => ConfigJsonStore::SCHEMA_VERSION,
            'affinity_paths' => $affinityPaths,
            'config_hash'    => $configHash,
        ], 'Libraries saved and database synchronized.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds libraries to config.json and the tables in one save, for the guided setup's
     * Libraries step.
     *
     * It is {@see saveLibraries()} with every configured library and work folder kept and
     * `$entries` added, so the same rules refuse the whole call: a path that is not a folder
     * here, an unknown connection, a media type its media manager does not hold, or a path
     * that overlaps another.
     *
     * @param list<array<string, mixed>> $entries config.json entries of kind `library`
     * @return Result<list<Library>> the libraries this call created
     */
    public function addLibraries(array $entries): Result
    {
        $savedResult = $this->persistLibraries([...$this->configuredEntries(), ...$entries], requirePathsExist: true, origin: LibraryWriteOrigin::ConfigFile);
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
     * Adds work folders to config.json and the tables, for a task launched on a folder
     * outside every library.
     *
     * It writes and stamps the sync signature as {@see saveLibraries()} does, and starts no
     * background runner. A work folder is never watched, and from a CLI run the runner would
     * inherit the run's stdout.
     *
     * @param list<array<string, mixed>> $entries config.json entries of kind `work_folder`
     * @return Result<list<Library>> the work folders this call created
     */
    public function addWorkFolders(array $entries): Result
    {
        $savedResult = $this->persistLibraries(
            [...$this->configuredEntries(), ...$entries],
            requirePathsExist: true,
            keepUnsubmittedWorkFolders: false,
            origin: LibraryWriteOrigin::ConfigFile,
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
     * Removes the work folder $id from config.json and the tables.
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

        $savedResult = $this->persistLibraries($remaining, requirePathsExist: true, keepUnsubmittedWorkFolders: false, origin: LibraryWriteOrigin::ConfigFile);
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
     * It is one config.json write and the projection a library save runs, and every other path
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

        $savedResult = $this->persistLibraries($entries, requirePathsExist: true, keepUnsubmittedWorkFolders: false, origin: LibraryWriteOrigin::ConfigFile);
        if ($savedResult->isFailure()) {
            return $savedResult;
        }
        ['before' => $before, 'after' => $libraryModels] = $savedResult->getValue();

        $this->recordLibraryChanges($before, $libraryModels);

        return Result::successWithArray(['added' => $added], 'Added ' . LogText::name($connection->name) . ' to ' . $added . ' library path(s).')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why a write of the libraries is refused while a removal is held, or null when it may go on.
     *
     * A write that starts from config.json makes the removal without asking, so it is measured
     * as a start's sync is even when no start has met the file, and is held the same way. One
     * that starts from the tables takes config.json's own libraries out, so it waits for a
     * removal that is held.
     *
     * @return Result<never>|null
     */
    public function heldRefusal(LibraryWriteOrigin $origin = LibraryWriteOrigin::Tables): ?Result
    {
        if ($origin === LibraryWriteOrigin::Settled) {
            return null;
        }
        $held = $this->heldLibraries->isHeld();
        if ($held->isFailure()) {
            return $held;
        }
        if ($held->getValue()) {
            return self::heldRefusalResult();
        }
        if ($origin !== LibraryWriteOrigin::ConfigFile) {
            return null;
        }

        $assessment = $this->assessConfiguredRemoval($this->libraryRegistry->getLibrariesAndWorkFolders());
        if ($assessment->isFailure()) {
            return $assessment;
        }
        $removal = $assessment->getValue();
        if ($removal === null || !$removal->trips()) {
            return null;
        }
        $this->refuseBulkRemoval($removal)->log($this->resultHandler, __METHOD__);

        return self::heldRefusalResult();
    }

    /**
     * The refusal of a save on a data root that names another root's shared database copy, or
     * null when the save may go on. The save writes the tables before config.json, so this root's
     * connections and libraries would otherwise replace the ones the copy's own data root holds.
     *
     * @return Result<never>|null
     */
    private function sharedCopySaveRefusal(): ?Result
    {
        return $this->sharedCopyHold->refusesSaves()
            ? Result::invalidArgumentFailure(self::SHARED_COPY_SAVE_REFUSAL, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class))
            : null;
    }

    /** @return Result<never> */
    private static function heldRefusalResult(): Result
    {
        return Result::invalidArgumentFailure(HeldLibraries::REFUSAL, LogLevel::Warning)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Ends the held removal `$fingerprint` names, by the answer a person chose on it.
     *
     * It acts once and on that state alone. The state is read again under the claim a start's
     * sync takes, and a difference refuses the answer, as does a removal that is over. On a data
     * root that names another root's shared database copy both answers are refused before
     * anything is written, as every save of the libraries is there, because Remove writes the
     * copy's libraries and Keep writes this root's config.json from them.
     *
     * @return Result<HeldRemoval> what was settled
     */
    public function settleHeldRemoval(string $fingerprint, HeldAnswer $answer): Result
    {
        $refused = $this->sharedCopySaveRefusal();
        if ($refused !== null) {
            return $refused;
        }
        $claim = $this->appSettingsRepository->claimUntil(self::KEY_SYNC_CLAIM, SettingsRegistry::CONFIG_SYNC_CLAIM_TTL_SECONDS)
            ->log($this->resultHandler, __METHOD__);
        if ($claim->isFailure()) {
            return $claim;
        }
        if (!$claim->getValue()) {
            return Result::invalidArgumentFailure('Tabularr is reading config.json now, so nothing was changed. Try again in a moment.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        try {
            $current = $this->heldLibraries->current();
            if ($current->isFailure()) {
                return $current;
            }
            $held = $current->getValue();
            if ($held === null) {
                return Result::invalidArgumentFailure('No removal is held any more, so nothing was changed.', LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            if ($held->fingerprint !== $fingerprint) {
                return Result::invalidArgumentFailure('The libraries on hold have changed since they were shown, so nothing was changed. Read them again before you choose.', LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
            }

            $settled = $answer === HeldAnswer::Remove ? $this->removeHeld($held) : $this->keepHeld($held);
            if ($settled->isFailure()) {
                return $settled;
            }
        } finally {
            $this->appSettingsRepository->releaseClaim(self::KEY_SYNC_CLAIM)->log($this->resultHandler, __METHOD__);
        }
        $this->backgroundSupervisor->ensureRunning(true)->log($this->resultHandler, __METHOD__);

        return Result::successWithObject($held, $answer === HeldAnswer::Remove
            ? sprintf('Removed %s with %s.', ListWords::joined($held->held), CountFormatter::withNoun($held->files, 'file', 'files'))
            : sprintf('Kept %s.', ListWords::joined($held->held)) . self::keptUnnamed($held->unnamed), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What Keep gave the folders config.json did not name, as a sentence for the person who chose it.
     *
     * @param list<string> $unnamed
     */
    private static function keptUnnamed(array $unnamed): string
    {
        return $unnamed === [] ? '' : sprintf(
            ' Monitoring is off and Access is Read Only for %s config.json did not name, %s. Set them in ' . SettingsPath::Libraries->value . '.',
            CountFormatter::withNoun(count($unnamed), 'folder', 'folders'),
            ListWords::joined(array_map(PathNormalizer::forDisplay(...), array_slice($unnamed, 0, self::KEPT_FOLDERS_NAMED))) . (count($unnamed) > self::KEPT_FOLDERS_NAMED ? ', and more' : ''),
        );
    }

    /**
     * Writes config.json's libraries into the tables, as a start does that the guard does not stop.
     *
     * @return Result<mixed>
     */
    private function removeHeld(HeldRemoval $held): Result
    {
        $synced = $this->runSync($held->signature, 'file_to_db', libraries: $held->configured);
        if ($synced->isSuccess()) {
            $this->recordLibraryChanges(self::byId($held->stored), $held->configured);
        }

        return $synced;
    }

    /**
     * Writes the tables' libraries over config.json's, the work folders included. A path config.json
     * names too keeps the settings only config.json holds. Any other starts with Monitoring off and
     * Access at Read Only, because the tables do not say what a person chose for it. A library keeps
     * the settings only config.json holds of the library config.json gives its id, or else of the
     * one that holds one of its paths, and any other starts on their defaults.
     *
     * @return Result<mixed>
     */
    private function keepHeld(HeldRemoval $held): Result
    {
        $configOnly = [];
        $libraryConfigOnly = [];
        $libraryOfPath = [];
        foreach ($held->configured as $library) {
            $libraryConfigOnly[$library->id] = array_intersect_key($library->toConfigArray(), array_flip(Library::CONFIG_ONLY_KEYS));
            foreach ($library->paths as $path) {
                $configOnly[PathNormalizer::onDiskKey($path->path)] = array_intersect_key($path->toConfigArray(), array_flip(LibraryPath::CONFIG_ONLY_KEYS));
                $libraryOfPath[PathNormalizer::onDiskKey($path->path)] ??= $library->id;
            }
        }
        $entries = [];
        foreach ($held->stored as $library) {
            $entry = $library->toConfigArray();
            $paths = [];
            $namedBy = isset($libraryConfigOnly[$library->id]) ? $library->id : null;
            foreach ($entry['paths'] as $path) {
                $paths[] = [...$path, ...$configOnly[PathNormalizer::onDiskKey($path['path'])] ?? ['inotify_enabled' => false, 'read_only' => true]];
                $namedBy ??= $libraryOfPath[PathNormalizer::onDiskKey($path['path'])] ?? null;
            }
            $entries[] = [...$entry, ...($namedBy === null ? [] : $libraryConfigOnly[$namedBy]), 'paths' => $paths];
        }

        $saved = $this->persistLibraries($entries, requirePathsExist: false, keepUnsubmittedWorkFolders: false, origin: LibraryWriteOrigin::Settled);
        if ($saved->isSuccess()) {
            $this->recordLibraryChanges(self::byId($held->configured), $saved->getValue()['after']);
        }

        return $saved;
    }

    /**
     * @param list<Library> $libraries
     * @return array<string, Library>
     */
    private static function byId(array $libraries): array
    {
        $byId = [];
        foreach ($libraries as $library) {
            $byId[$library->id] = $library;
        }

        return $byId;
    }

    /**
     * Every entry config.json holds now, libraries and work folders, in its own shape.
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
     * Every connection a library path of config.json names, the ones it has lost included.
     *
     * @return list<string>
     */
    private function storedConnectionIds(): array
    {
        $ids = [];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            array_push($ids, ...$library->connectionIds());
        }

        return array_values(array_unique($ids));
    }

    /**
     * Puts the connections table back as it was before a library save that did not happen.
     *
     * @param list<Connection>|null $connectionsBefore null when the save changed none
     */
    private function restoreConnections(?array $connectionsBefore): void
    {
        if ($connectionsBefore !== null) {
            $this->syncConnections($connectionsBefore, undoesDeletion: true)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The submitted entries, with each path of config.json going on naming the connections
     * config.json lost. No page can show those, so no save chose to drop one. A path that now
     * names another media manager keeps that one.
     *
     * @param array<int|string, mixed> $libraries
     * @param array<string, Connection> $connections
     * @return array<int|string, mixed>
     */
    private function withLostReferences(array $libraries, array $connections): array
    {
        $stored = [];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            foreach ($library->paths as $path) {
                $manager = $path->connectionId !== null && !isset($connections[$path->connectionId]) ? $path->connectionId : null;
                $servers = array_values(array_filter($path->mediaServers, static fn(string $id): bool => !isset($connections[$id])));
                if ($manager !== null || $servers !== []) {
                    $stored[strtolower($path->path)] = [$manager, $servers];
                }
            }
        }
        if ($stored === []) {
            return $libraries;
        }
        foreach ($libraries as &$library) {
            if (!is_array($library) || !is_array($library['paths'] ?? null)) {
                continue;
            }
            foreach ($library['paths'] as &$path) {
                $lost = is_array($path) ? $stored[strtolower(PathNormalizer::normalize(Cast::toString($path['path'] ?? '')))] ?? null : null;
                if ($lost === null || !is_array($path)) {
                    continue;
                }
                if (Cast::toString($path['connection_config_key'] ?? $path['connection_id'] ?? '') === '' && $lost[0] !== null) {
                    unset($path['connection_config_key']);
                    $path['connection_id'] = $lost[0];
                }
                $path['media_servers'] = array_values(array_unique([...array_map(Cast::toString(...), (array) ($path['media_servers'] ?? [])), ...$lost[1]]));
            }
            unset($path);
        }
        unset($library);

        return $libraries;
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
     * Writes $libraries to the tables and then to config.json, recomputes the file
     * affinity when the save moved a path, and stamps the sync signature.
     *
     * @param array<int|string, mixed> $libraries
     * @param list<string> $acknowledgedPaths
     * @param array<string, string> $previousKeys new library id => previous id
     * @return Result<array{before: array<string, Library>, after: list<Library>, affinity_paths: list<string>, config_hash: string}>
     */
    private function persistLibraries(
        array $libraries,
        bool  $requirePathsExist,
        array $acknowledgedPaths = [],
        bool  $keepUnsubmittedWorkFolders = true,
        array $previousKeys = [],
        bool  $keepBlankPaths = false,
        LibraryWriteOrigin $origin = LibraryWriteOrigin::Tables,
        bool  $deferAffinity = false,
    ): Result {
        $sharedCopy = $this->sharedCopySaveRefusal();
        if ($sharedCopy !== null) {
            return $sharedCopy;
        }
        $held = $this->heldRefusal($origin);
        if ($held !== null) {
            return $held;
        }

        $configPath = $this->config->getConfigJsonPath();
        $documentResult = $this->configJsonStore->read($configPath)->log($this->resultHandler, __METHOD__);
        if ($documentResult->isFailure()) {
            return $documentResult;
        }

        $databaseBeforeResult = $this->libraryRepository->snapshotConfig()->log($this->resultHandler, __METHOD__);
        if ($databaseBeforeResult->isFailure()) {
            return $databaseBeforeResult;
        }
        $databaseBefore = $databaseBeforeResult->getValue();

        $affinityBeforeResult = $this->libraryRepository->affinityInputs()->log($this->resultHandler, __METHOD__);
        if ($affinityBeforeResult->isFailure()) {
            return $affinityBeforeResult;
        }

        // This save stamps config.json as synced, and no later sync finds an edit it stamps. So it
        // reads what the file has now rather than what this worker read before the edit.
        $unsynced = $this->hasUnsyncedEdit($configPath);
        foreach ($unsynced ? [CacheNamespace::CONFIG_CONNECTIONS, CacheNamespace::CONFIG_LIBRARIES] : [] as $namespace) {
            $this->versionedCache->bump($namespace)->log($this->resultHandler, __METHOD__);
        }

        // Events compare file settings, including fields the database does not store.
        // Compensation uses the separate database snapshot, including work folders.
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

        // Connections, unchanged on disk, are needed to validate each library path's connection
        // reference. A restore and an import may bring paths that name a connection this
        // config.json does not have, as the config.json they came from did.
        $connectionsResult = $this->fileConnections();
        if ($connectionsResult->isFailure()) {
            return $connectionsResult;
        }
        $connections = $connectionsResult->getValue();
        $mayBeMissing = $requirePathsExist ? $this->storedConnectionIds() : null;
        if ($keepUnsubmittedWorkFolders) {
            $libraries = $this->withLostReferences($libraries, $connections);
        }

        // The controller keys libraries by their real config id (from the registry), so
        // there is no stale-id reconciliation to do here.
        $librariesResult = $this->configNormalizer->normalizeLibraries($libraries, $connections, requirePathsExist: $requirePathsExist, mountMap: $this->config->getMountMap(), acknowledgedPaths: $acknowledgedPaths, missingConnections: $mayBeMissing, keptBlankPaths: $keptBlankPaths);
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

        // The connections an unsynced edit changed come first, because a path is bound to a
        // connection's row. One the edit took out is marked missing.
        $connectionsBefore = null;
        if ($unsynced) {
            $snapshot = $this->connectionRepository->snapshotConfig()->log($this->resultHandler, __METHOD__);
            if ($snapshot->isFailure()) {
                return $snapshot;
            }
            $connectionsBefore = $snapshot->getValue();
            $connectionSyncResult = $this->syncConnections(array_values($connections));
            if ($connectionSyncResult->isFailure()) {
                return $connectionSyncResult;
            }
        }

        // The database half runs first, and config.json only if it succeeded.
        //
        // A fresh NAS install proved the other order wrong. The file was written,
        // `syncFromConfig` then failed on a wedged connection, and the UI reported "Failed
        // syncing libraries from config transaction" about a library that had been saved,
        // which the next restart's boot-time sync then picked up. A failure reported as a
        // failure and half-committed is the worst of both. syncFromConfig() is a single
        // transaction, so failing here leaves both stores as the user had them.
        $syncResult = $this->libraryRepository->syncFromConfig($libraryModels, $previousKeys);
        if ($syncResult->isFailure()) {
            $this->restoreConnections($connectionsBefore);

            return $syncResult;
        }

        $mutateResult = $this->configJsonStore->mutate(
            $configPath,
            static function (array $document) use ($libraryModels): array {
                $document['libraries'] = array_map(
                    static function (Library $library): array {
                        $entry = $library->toConfigArray();

                        return [...$entry, 'paths' => [...$entry['paths'], ...$library->refusedPaths]];
                    },
                    $libraryModels,
                );
                return $document;
            },
        );
        if ($mutateResult->isFailure()) {
            // The restore changes each id back, so it carries the map reversed. A loop rather
            // than array_flip(), which turns a numeric id into an int.
            $restoredKeys = [];
            foreach ($previousKeys as $configKey => $previousKey) {
                $restoredKeys[$previousKey] = (string) $configKey;
            }
            // First, because a path is bound to a connection's row.
            $this->restoreConnections($connectionsBefore);
            $this->restoreDatabaseAfterFailedConfigWrite(
                'libraries',
                fn(): Result => $this->libraryRepository->syncFromConfig($databaseBefore, $restoredKeys),
            );

            return $mutateResult;
        }

        // The on-disk libraries changed, so the cross-worker registry cache is
        // invalidated.
        $this->versionedCache->bump(CacheNamespace::CONFIG_LIBRARIES)->log($this->resultHandler, __METHOD__);

        $this->purgeRemovedPaths($syncResult);

        $affinityResult = $this->recomputeAffinityIfPathsMoved($affinityBeforeResult->getValue(), $deferAffinity);
        if ($affinityResult->isFailure()) {
            return $affinityResult;
        }

        // A save that leaves the files under its changed paths to the caller leaves config.json
        // unstamped, and the caller stamps it once those files point at their libraries, see
        // settleDeferredAffinity(). A process that stops in between then has the next start's sync
        // point every file at its library, as it does for a config.json edited by hand.
        $affinityPaths = $affinityResult->getValue();
        $configHash = '';
        if ($affinityPaths === []) {
            $metaResult = $this->updateSyncMetadata($configPath, 'ui_to_file_to_db');
            if ($metaResult->isFailure()) {
                return $metaResult;
            }
        } else {
            $signature = $this->getFileSignature($configPath);
            $configHash = $signature->isSuccess() ? Cast::toString($signature->getValue()['hash'] ?? '') : '';
        }
        // This save wrote both stores, and no later sync runs on the file it stamped.
        $this->clearBlockedRemoval();

        return Result::successWithArray(
            ['before' => $before, 'after' => $libraryModels, 'affinity_paths' => $affinityPaths, 'config_hash' => $configHash],
            'Libraries written to config.json and the database.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Points the files under the paths a save left to its caller at the libraries that own them
     * now, and then stamps config.json as synced, see `$deferAffinity` of {@see saveLibraries()}.
     *
     * The save left config.json unstamped, so a process that stops before this runs has the next
     * start's sync point every file at its library. A rewrite that fails stamps nothing for the
     * same reason. The stamp is written only while config.json still has the hash the save wrote,
     * because a save since then stamps its own file, or leaves it to its own caller.
     *
     * @param list<string> $paths The save's `affinity_paths`.
     * @param string $configHash The save's `config_hash`.
     * @return Result<mixed>
     */
    public function settleDeferredAffinity(array $paths, string $configHash): Result
    {
        $category = LogCategory::forClass(self::class);
        $recompute = $this->libraryRepository->recomputeMediaFileLibraryAffinityUnder($paths)->log($this->resultHandler, __METHOD__);
        if ($recompute->isFailure()) {
            return $recompute;
        }
        $signature = $this->getFileSignature($this->config->getConfigJsonPath());
        if ($signature->isFailure()) {
            return $signature;
        }
        /** @var array{mtime: int, hash: string} $current */
        $current = $signature->getValue();
        if ($configHash === '' || $current['hash'] !== $configHash) {
            return Result::noOp('config.json changed after the save, so the save that changed it stamps it.', LogLevel::Debug)->withCategory($category);
        }

        return $this->persistSyncMetadata($current, 'ui_to_file_to_db');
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
     * The submitted entries with the paths config.json holds that name no folder. A caller reads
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
     * The database was updated and then config.json could not be written. Put the
     * database back, so a reported failure means nothing changed anywhere.
     *
     * The two stores are written in this order because config.json is the source of truth
     * and the database is its projection, so the file is written last and the point of no
     * return is the one the user can see. Writing it first produced the defect this closes.
     * On a fresh NAS install the file landed, the database half failed, and the UI reported
     * a failure about a library that had been saved. Nothing in the app disagreed loudly
     * enough to notice, and the next restart's boot-time sync adopted the file hours later.
     *
     * With this order, a failed database write changes nothing, and a failed file write is
     * the one case left where the two can disagree, which is what this compensation is for.
     * The state it restores is read from the database before the save begins. A snapshot
     * read from config.json is empty when the file is damaged, and restoring an empty
     * snapshot soft-deletes every row.
     *
     * It is best effort, and loud when it does not work. If the compensation fails the two
     * stores disagree, and the operator needs the sentence that says so. The boot-time sync
     * converges them on the next restart, toward config.json, which is the copy the user
     * did not change.
     *
     * @param string $what Which half of the document was being saved, for the log line.
     * @param callable(): Result<mixed> $restore Re-syncs the pre-save database snapshot.
     */
    private function restoreDatabaseAfterFailedConfigWrite(string $what, callable $restore): void
    {
        $this->logger->warning(sprintf(
            'config.json could not be written after the %s were synced to the database; '
            . 'restoring the database to its pre-save state so the reported failure means '
            . 'nothing changed.',
            $what,
        ), LogCategory::forClass(self::class));

        $restoreResult = $restore()->log($this->resultHandler, __METHOD__);
        if ($restoreResult->isFailure()) {
            $this->logger->error(sprintf(
                'Could not restore the %s in the database after the failed config.json '
                . 'write: %s. config.json and the database now disagree; the boot-time sync '
                . 'will converge them on config.json at the next restart.',
                $what,
                $restoreResult->getMessage(),
            ), LogCategory::forClass(self::class));
        }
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
     * Owes a merge where the library paths' metadata choices are not those the last save or sync saw,
     * because they rank the sources of the paths' titles. The next scan or Rebuild Title Metadata
     * pays it, whether the dialog, an import, or a hand edit of config.json moved them. The hash is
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
     * Every library path already written to config.json.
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
     * It is read from the registry, which is config.json, rather than from the database
     * projection. config.json is what this save rewrites, so it answers whether a path was
     * already saved. A path the submission introduces is absent from it and is still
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

    /** @return array<string, mixed> */
    public function getSyncStatus(): array
    {
        /** @var int $mtime */
        $mtime = $this->getSettingValue(self::KEY_FILE_MTIME, 0);
        /** @var string $hash */
        $hash = $this->getSettingValue(self::KEY_FILE_HASH, '');
        /** @var int $version */
        $version = $this->getSettingValue(self::KEY_SCHEMA_VERSION, 0);

        return [
            'last_synced_at'      => $this->getSettingValue(self::KEY_LAST_SYNCED_AT),
            'last_sync_direction' => $this->getSettingValue(self::KEY_LAST_SYNC_DIRECTION),
            'config_json_mtime'   => $mtime,
            'config_json_hash'    => $hash,
            'schema_version'      => $version,
        ];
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
     * Serialize normalized {@see Connection} models into the config.json `connections`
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

    /**
     * Records the config.json now on disk as synced, for a writer that changed the file and
     * the database together and must not have its write read back as an outside edit.
     *
     * @return Result<null>
     */
    public function stampConfigSignature(string $direction): Result
    {
        return $this->updateSyncMetadata($this->config->getConfigJsonPath(), $direction);
    }

    /**
     * Takes a {@see stampConfigSignature()} back, to what {@see getSyncStatus()} answered before it,
     * so the next sync compares config.json with the tables.
     *
     * @param array<string, mixed> $status
     * @return Result<null>
     */
    public function putBackConfigSignature(array $status): Result
    {
        return $this->persistSyncMetadata(
            ['mtime' => $status['config_json_mtime'] ?? 0, 'hash' => $status['config_json_hash'] ?? ''],
            Cast::toString($status['last_sync_direction'] ?? ''),
        );
    }

    /** @return Result<null> */
    private function updateSyncMetadata(string $configPath, string $direction): Result
    {
        $signatureResult = $this->getFileSignature($configPath);
        if ($signatureResult->isFailure()) {
            return $signatureResult;
        }

        /** @var array<string, mixed> $signature */
        $signature = $signatureResult->getValue();
        return $this->persistSyncMetadata($signature, $direction);
    }

    /** @param array<string, mixed> $signature *
     * @return Result<null>
     */
    private function persistSyncMetadata(array $signature, string $direction): Result
    {
        $sigMtime = Cast::toInt($signature['mtime'] ?? 0);
        $sigHash = Cast::toString($signature['hash'] ?? '');

        // Results collected and checked in the foreach loop below (lines 231-234).
        $writes = [
            $this->appSettingsRepository->upsertRaw(self::KEY_LAST_SYNCED_AT, gmdate(DATE_ATOM)),
            $this->appSettingsRepository->upsertRaw(self::KEY_LAST_SYNC_DIRECTION, $direction),
            $this->appSettingsRepository->upsertRaw(self::KEY_FILE_MTIME, (string) $sigMtime),
            $this->appSettingsRepository->upsertRaw(self::KEY_FILE_HASH, $sigHash),
            $this->appSettingsRepository->upsertRaw(self::KEY_SCHEMA_VERSION, (string) ConfigJsonStore::SCHEMA_VERSION),
        ];

        foreach ($writes as $result) {
            if ($result->isFailure()) {
                return $result;
            }
        }

        return Result::success('Sync metadata updated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<mixed>> */

    private function getFileSignature(string $path): Result
    {
        if (!is_file($path)) {
            return Result::fileNotFoundFailure('Config file not found: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }

        $hash = @sha1_file($path);
        $mtime = @filemtime($path);
        if (!is_string($hash) || $mtime === false) {
            return Result::fileSystemFailure('Failed calculating config file signature: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray([
            'hash'  => $hash,
            'mtime' => (int) $mtime,
        ], 'Config file signature calculated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private function getSettingValue(string $key, mixed $default = ''): mixed
    {
        $result = $this->appSettingsRepository->getByKey($key);
        if ($result->isFailure()) {
            $this->logger->debug('Failed loading sync setting for key=' . $key . ', using default.', LogCategory::forClass(self::class));
            return $default;
        }

        $row = $result->getValue();
        if ($row === []) {
            return $default;
        }

        return $row['value'] ?? $default;
    }

    /**
     * How much of the live library this config would remove, null when it removes nothing,
     * and a failure when the size cannot be measured.
     *
     * Null rather than a zero assessment because "nothing to remove" is the steady state,
     * a config that matches the database, and it must cost nothing. The two counts below
     * only run once the pre-flight has found paths going away, so a boot that changes no
     * libraries pays one indexed read of `library_paths` and stops.
     *
     * A failure from any of the three reads is a refusal, not a null. The caller uses this
     * to decide whether a soft-delete of most of the library goes ahead unattended, and a
     * database that will not answer is not an answer of "small enough".
     *
     * @param list<Library> $libraries
     * @return Result<BulkDeletionAssessment|null>
     */
    private function assessConfiguredRemoval(array $libraries): Result
    {
        if (!$this->bulkDeletionGuard->isEnabled()) {
            return Result::successWithNullableObject(
                null,
                BulkDeletionAssessment::class,
                'Bulk deletion guard is off.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $pathsResult = $this->libraryRepository->capturePathsForRemovedLibraries($libraries)
            ->log($this->resultHandler, __METHOD__);
        if ($pathsResult->isFailure()) {
            return Result::databaseFailure(
                'The paths this config would remove could not be read: ' . ReaderMessage::of($pathsResult),
            )->withFailureReason(MessageAudience::Reader)->withCause($pathsResult)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var list<string> $paths */
        $paths = $pathsResult->getValue();
        if ($paths === []) {
            return Result::successWithNullableObject(
                null,
                BulkDeletionAssessment::class,
                'This config removes no library path.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $affectedResult = $this->mediaFileScopeRepository->countLiveFilesUnderPaths($paths)
            ->log($this->resultHandler, __METHOD__);
        $liveTotalResult = $this->mediaFileScopeRepository->countLiveFiles()
            ->log($this->resultHandler, __METHOD__);
        if ($affectedResult->isFailure() || $liveTotalResult->isFailure()) {
            $failed = $affectedResult->isFailure() ? $affectedResult : $liveTotalResult;
            return Result::databaseFailure(
                'The size of the removal this config makes could not be counted: ' . ReaderMessage::of($failed),
            )->withFailureReason(MessageAudience::Reader)->withCause($failed)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithNullableObject(
            $this->bulkDeletionGuard->assess($affectedResult->getValue(), $liveTotalResult->getValue()),
            BulkDeletionAssessment::class,
            'Configured removal assessed.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records that the guard could not measure the removal, and ends the boot pass.
     *
     * No library is written, as for a removal that is too large. Nothing is
     * written to the blocked-removal counters, because there is no measurement to write and
     * the health check states a share. Every boot re-assesses, so the sync applies itself
     * once the database answers again.
     *
     * @return Result<mixed>
     */
    private function refuseUnmeasuredRemoval(string $reason): Result
    {
        $this->logger->error(sprintf(
            'Config sync stopped before writing: the bulk-deletion guard could not size what'
            . ' applying config.json would remove, so no library was changed. %s',
            $reason,
        ), LogCategory::forClass(self::class));

        return Result::noOp(
            'Config sync stopped: the size of its removal could not be measured.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records the refused removal and returns the no-op the boot pass ends on.
     *
     * No library is written, not just the destructive half. A config this far from the
     * database is not a config to half-apply: adding its libraries while refusing to remove
     * the others would leave a state neither the file nor the database describes, and the
     * user is about to be asked about the file as a whole. The connections are synced by then,
     * because one that is missing keeps its data.
     *
     * Sync metadata is not persisted. The mtime and hash pair is the already-synced guard,
     * so writing it here marks a config that never applied as applied, and the next boot
     * skips the check that is the only thing telling the user anything is wrong. Left
     * unwritten, every boot re-assesses: fix config.json and the next start syncs normally,
     * with no state to clear by hand.
     *
     * @return Result<mixed>
     */
    private function refuseBulkRemoval(BulkDeletionAssessment $assessment): Result
    {
        $this->logger->warning(sprintf(
            'Config sync stopped before writing: applying config.json would soft-delete %s.'
            . ' No files were marked and no libraries were changed. Remove or keep the libraries on'
            . ' ' . SettingsPath::Status->value . ', or correct config.json and restart.',
            $assessment->describe(),
        ), LogCategory::forClass(self::class));

        // Status shows the count as a share of the total, so the two are always of one refusal.
        $this->appSettingsRepository->upsertTogether([
            HeldConfigRemoval::KEY_AFFECTED => (string) $assessment->affected,
            HeldConfigRemoval::KEY_LIVE_TOTAL => (string) $assessment->liveTotal,
            HeldConfigRemoval::KEY_AT => gmdate(DATE_ATOM),
        ])->log($this->resultHandler, __METHOD__);

        return Result::noOp(
            'Config sync stopped: it would soft-delete ' . $assessment->describe() . '.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Retires the record of a held removal that config.json no longer makes, for a start that skips
     * the sync because config.json matches the copy it last synced. A sync would retire it when it
     * completes, and without this a record left in that state stayed on Settings, Status with
     * nothing to answer, although the held panel says the hold ends when Tabularr restarts.
     */
    private function retireStaleHold(): void
    {
        $stale = $this->heldLibraries->isStale()->log($this->resultHandler, __METHOD__);
        if ($stale->isFailure() || !$stale->getValue()) {
            return;
        }
        $this->clearBlockedRemoval();
        $this->logger->info('The Bulk Delete Guard no longer holds a removal, because config.json no longer removes a library.', LogCategory::forClass(self::class));
    }

    /** Forgets a refused removal once a sync or a save has written the libraries. */
    private function clearBlockedRemoval(): void
    {
        // Retired, not zeroed: `upsertRaw()` sets `deleted_at IS NULL` on conflict, so a later
        // refusal writes the same rows back rather than needing a second spelling of
        // "there is nothing pending" that the health check would also have to know.
        $this->appSettingsRepository->softDeleteKeys([
            HeldConfigRemoval::KEY_AFFECTED,
            HeldConfigRemoval::KEY_LIVE_TOTAL,
            HeldConfigRemoval::KEY_AT,
        ])->log($this->resultHandler, __METHOD__);
    }

    /**
     * Runs LibraryPathDeletionCleaner for every removed path detected by
     * syncFromConfig.  Must be called BEFORE recomputeMediaFileLibraryAffinity
     * so the cleaner sets deleted_at and recompute only touches live rows.
     *
     * Files under a path some library still configures stay live, and the recompute moves
     * them to that library.
     *
     * @param Result $syncResult Result from syncFromConfig, whose value may contain 'removed_paths'.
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

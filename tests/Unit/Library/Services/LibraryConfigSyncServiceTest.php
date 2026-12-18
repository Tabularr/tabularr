<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Services;

use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataPurge;
use App\Connections\Registry\ConnectionDataPurges;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\MissingConnections;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\BulkDeletionGuard;
use App\Library\Cleanup\LibraryPathDeletionCleaner;
use App\Library\Exclusions\AppFolderPlaces;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Libraries\Location\MediaLocationMoveJournal;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Library\Services\LibraryConfigSyncService;
use App\MediaServer\MediaServerIdentityRefresh;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see LibraryConfigSyncService}. The config.json ↔ database reconcile
 * orchestrator. Focus is the load-bearing behavior:
 *
 *   - {@see LibraryConfigSyncService::syncFromConfigIfNeeded()}: the file-signature
 *     short-circuit (no-op when the on-disk signature already matches the stored
 *     metadata), the `force` override, ordered sub-step failure propagation
 *     (connections to libraries to affinity to metadata), and. The durable-identity
 *     guard. That every removed library path is routed to the deletion cleaner
 *     with the correct {@see DeleteReason}.
 *   - {@see LibraryConfigSyncService::getSyncStatus()} setting mapping + defaults.
 *   - {@see LibraryConfigSyncService::verifyLibraryPath()} empty-vs-existing paths.
 *
 * `ConnectionRepository` and `MountMapResolver` are `final` (unmockable) so they are
 * built real. The repository over a migrated in-memory-style temp SQLite DB (its
 * `syncFromConfig([])` runs a genuine, succeeding transaction over an empty table),
 * the resolver over a mocked Config. `ConfigNormalizer`/`ConfigJsonStore` are `final`
 * too but unused by the exercised methods, so they are constructed cheaply and never
 * driven. Every remaining collaborator is a mock, so each test pins exactly which
 * sub-step ran.
 */
#[AllowMockObjectsWithoutExpectations]
final class LibraryConfigSyncServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    /** The modified time {@see untouchedFolder()} sets, a moment long past. */
    private const int UNTOUCHED_TIME = 1_700_000_000;

    /** The write policy the service is built with, or null for Read and Write. */
    private ?FixedWritePolicy $writePolicy = null;
    private ?ScanOwedMergeRepository $owedScanMerges = null;
    private ?AppFolderPlaces $appFolderPlaces = null;
    private string $configPath;

    private Config&Stub $config;
    private AppSettingsRepository&MockObject $appSettingsRepository;
    private LibraryRepository&MockObject $libraryRepository;
    private LibraryPathDeletionCleaner&MockObject $deletionCleaner;
    private ConnectionRegistry&Stub $connectionRegistry;
    private LibraryRegistry&Stub $libraryRegistry;
    private VersionedCache&Stub $versionedCache;
    private BackgroundSupervisor&Stub $backgroundSupervisor;
    private MediaFileScopeRepository&MockObject $mediaFileRepository;
    private BulkDeletionGuard $bulkDeletionGuard; // final. Built real over a Config stub
    private ?\App\Core\Events\EventRecorder $eventRecorder = null;
    private ?\Tests\Support\Realtime\RecordingMercurePublisher $publisher = null;
    /** The hold a test sets on the shared database copy, or null for folders with no marker. */
    private ?\App\Core\Database\Migration\SharedCopyHold $sharedCopyHold = null;

    /** What the guard's pre-flight reports going away; empty is the steady state. */
    /** @var list<string> */
    private array $removedPaths = [];

    /** Live rows under {@see $removedPaths}, and live rows in the library. */
    private int $affectedFiles = 0;
    private int $liveFileTotal = 0;
    private ConnectionRepository $connectionRepository; // final. Built real
    /** The real connection repository's underlying database, so a test can break it on purpose. */
    private SqliteConnection $connectionRepositoryDb;
    private MainDatabase $connectionRepositoryMain;
    /** @var array<string, string> the settings rows a test stores */
    private array $storedSettings = [];
    /** @var array<string, string> the settings rows the service wrote, by key */
    private array $writtenSettings = [];

    /** @var list<ConnectionDataPurge> what counts the data of a missing connection */
    private array $dataPurges = [];
    /** @var Result<list<Library>>|null */
    private ?Result $librarySnapshot = null;

    /**
     * The affinity inputs a save reads before and after its write, in that order. Each read
     * takes the next answer, and an empty queue answers no active path.
     *
     * @var list<Result<list<array{library_id: int, path: string}>>>
     */
    private array $affinityInputs = [];

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('libconfsync');
        $this->configPath = $this->tempDir . '/config.json';
        file_put_contents($this->configPath, '{"libraries":{},"connections":{}}');

        $this->config = self::createStub(Config::class);
        $this->config->method('getConfigJsonPath')->willReturn($this->configPath);
        $this->config->method('getMountMap')->willReturn(new MountMap([]));

        $this->appSettingsRepository = $this->createMock(AppSettingsRepository::class);
        // Metadata writes succeed unless a test overrides one, and each is kept so a test can
        // read what a sync wrote.
        $this->appSettingsRepository->method('upsertTogether')->willReturn(Result::success('', LogLevel::Debug));
        $this->appSettingsRepository->method('upsertRaw')->willReturnCallback(function (string $key, string $value): Result {
            $this->writtenSettings[$key] = $value;

            return Result::success('', LogLevel::Debug);
        });
        // Status reads default to "no stored setting" unless a test overrides.
        $this->appSettingsRepository->method('getByKey')->willReturnCallback(fn(string $key): Result
            => Result::successWithArray(isset($this->storedSettings[$key]) ? ['value' => $this->storedSettings[$key]] : [], '', LogLevel::Debug));
        // The cross-worker sync claim is won unless a test says otherwise.
        $this->appSettingsRepository->method('claimUntil')
            ->willReturn(Result::successWithBool(true, '', LogLevel::Debug));
        $this->appSettingsRepository->method('releaseClaim')
            ->willReturn(Result::successWithBool(true, '', LogLevel::Debug));
        // Retiring the guard's blocked-removal record happens on every completed sync.
        $this->appSettingsRepository->method('softDeleteKeys')
            ->willReturn(Result::successWithInt(0, '', LogLevel::Debug));

        $this->libraryRepository = $this->createMock(LibraryRepository::class);
        $this->libraryRepository->method('snapshotConfig')->willReturnCallback(fn(): Result => $this->librarySnapshot ?? Result::successWithArray([]));
        $this->libraryRepository->method('affinityInputs')->willReturnCallback(fn(): Result => array_shift($this->affinityInputs) ?? Result::successWithArray([]));
        // The guard's pre-flight: nothing is being removed unless a test says so, which is
        // what keeps every test written before the guard existed on its original path.
        // Read through the three properties below rather than fixed values: a second
        // `method()` call on the same mock does not replace the first, so a test that
        // needs a different answer would otherwise have to rebuild the mock. And rebuild
        // it after its own expectations were already set on the old one.
        $this->libraryRepository->method('capturePathsForRemovedLibraries')
            ->willReturnCallback(fn(): Result => Result::successWithArray($this->removedPaths, '', LogLevel::Debug));

        $this->mediaFileRepository = $this->createMock(MediaFileScopeRepository::class);
        $this->mediaFileRepository->method('countLiveFilesUnderPaths')
            ->willReturnCallback(fn(): Result => Result::successWithInt($this->affectedFiles, '', LogLevel::Debug));
        $this->mediaFileRepository->method('countLiveFiles')
            ->willReturnCallback(fn(): Result => Result::successWithInt($this->liveFileTotal, '', LogLevel::Debug));
        $this->bulkDeletionGuard = new BulkDeletionGuard($this->guardConfig(50));
        $this->deletionCleaner = $this->createMock(LibraryPathDeletionCleaner::class);
        $this->connectionRegistry = self::createStub(ConnectionRegistry::class);
        $this->connectionRegistry->method('getConnections')->willReturn([]);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibraries')->willReturn([]);
        $this->versionedCache = self::createStub(VersionedCache::class);
        // Result is final, so an auto-generated return value is impossible. The
        // save paths bump the config namespaces and would die on the stub itself.
        $this->versionedCache->method('bump')->willReturn(Result::success('', LogLevel::Debug));
        $this->backgroundSupervisor = self::createStub(BackgroundSupervisor::class);
        $this->backgroundSupervisor->method('ensureRunning')->willReturn(Result::success('', LogLevel::Debug));

        $database = $this->migratedDatabase();
        $this->connectionRepositoryMain = $database;
        $this->connectionRepositoryDb = $database->getDb();
        $this->connectionRepository = new ConnectionRepository(
            $database,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            new MediaServerSweepRepository($database, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            new \App\Connections\Registry\ConnectionDataClearRepository($database, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()),
        );
    }

    // syncFromConfigIfNeeded: signature short-circuit

    public function testSyncFailsWhenConfigFileMissing(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('getConfigJsonPath')->willReturn($this->tempDir . '/absent.json');
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        $result = $this->service()->syncFromConfigIfNeeded();

        self::assertTrue($result->isFailure());
    }

    public function testSyncIsNoOpWhenStoredSignatureMatchesFile(): void
    {
        // Seed the stored metadata to exactly match the config file on disk.
        $this->stubStoredSignature($this->configPath);
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');
        $this->deletionCleaner->expects(self::never())->method('softDeleteFilesForRemovedPath');

        $result = $this->service()->syncFromConfigIfNeeded(); // force = false

        self::assertTrue($result->isNoOp(), 'a matching signature must short-circuit to a no-op, not re-sync');
    }

    public function testForceBypassesTheNoOpAndSyncsSuccessfully(): void
    {
        // Even with a matching stored signature, force runs the full sync.
        $this->stubStoredSignature($this->configPath);
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->syncFromConfigIfNeeded(force: true, direction: 'file_to_db');

        self::assertTrue($result->isSuccess());
        self::assertSame('file_to_db', $this->asArray($result->getValue())['direction']);
    }

    // what a sync tells the other workers

    /**
     * A sync of an edited config.json, such as the one bin/run.php runs after a connection was
     * added by hand, has every web worker and the runner read the file again, as a save in the app
     * does. The file's caches are bumped before the libraries are read, so a long-lived worker that
     * cached them before the edit syncs what the file holds now. The path map, which joins the
     * connections table, is bumped once that table is written, and every open page that says what a
     * piece of work needs is told.
     */
    public function testASyncOfAnEditedConfigJsonHasEveryWorkerReadItAgain(): void
    {
        $steps = [];
        $this->versionedCache = self::createStub(VersionedCache::class);
        $this->versionedCache->method('bump')->willReturnCallback(static function (string $namespace) use (&$steps): Result {
            $steps[] = 'bump ' . $namespace;

            return Result::success('', LogLevel::Debug);
        });
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturnCallback(static function () use (&$steps): array {
            $steps[] = 'read libraries';

            return [];
        });
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());
        $this->publisher = new \Tests\Support\Realtime\RecordingMercurePublisher();

        $result = $this->service()->syncFromConfigIfNeeded();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            'bump ' . CacheNamespace::CONFIG_GLOBAL,
            'bump ' . CacheNamespace::CONFIG_CONNECTIONS,
            'bump ' . CacheNamespace::CONFIG_LIBRARIES,
            'read libraries',
            'bump ' . CacheNamespace::LIBRARY_PATHS,
        ], $steps);
        self::assertSame([[\App\Realtime\Mercure\MercureTopics::tasks(), \App\Realtime\Mercure\MercureEvents::CONNECTIONS_CHANGED]], array_map(static fn(array $sent): array => [$sent['topic'], $sent['event']['event_type'] ?? ''], $this->publisher->events));
    }

    /** A config.json that no one edited since the last sync tells no worker anything. */
    public function testASyncThatFindsNothingNewTellsNoWorker(): void
    {
        $this->stubStoredSignature($this->configPath);
        $bumps = [];
        $this->versionedCache = self::createStub(VersionedCache::class);
        $this->versionedCache->method('bump')->willReturnCallback(static function (string $namespace) use (&$bumps): Result {
            $bumps[] = $namespace;

            return Result::success('', LogLevel::Debug);
        });
        $this->publisher = new \Tests\Support\Realtime\RecordingMercurePublisher();

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isNoOp());
        self::assertSame([], $bumps);
        self::assertSame([], $this->publisher->events);
    }

    // the cross-worker sync claim

    /**
     * A worker that loses the claim does none of the work.
     *
     * The signature guard above is a read followed by an act, and every FrankenPHP
     * worker now runs this at boot. Within the same millisecond of every other. After
     * any config.json change they all read "not synced" and all pass the guard together,
     * so without the claim they all run the sync at once, including
     * recomputeMediaFileLibraryAffinity(): a whole-table UPDATE measured at 5.8s on the
     * live library, N of them piled onto one SQLite writer.
     */
    public function testAWorkerThatLosesTheSyncClaimDoesNoWork(): void
    {
        $this->appSettingsRepository = $this->createMock(AppSettingsRepository::class);
        $this->appSettingsRepository->method('getByKey')
            ->willReturn(Result::successWithArray([], '', LogLevel::Debug));
        $this->appSettingsRepository->method('claimUntil')
            ->willReturn(Result::successWithBool(false, '', LogLevel::Debug));

        $this->libraryRepository->expects(self::never())->method('syncFromConfig');
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');
        $this->appSettingsRepository->expects(self::never())->method('upsertRaw');

        $result = $this->service()->syncFromConfigIfNeeded();

        self::assertTrue($result->isNoOp(), 'Losing the claim means another worker is doing it, not that anything failed.');
    }

    /**
     * A worker that wins the claim only after another worker finished the same sync does none of
     * the work again. Two web workers that boot after a hand edit both read "not synced" before
     * either stamps the file's signature, and the second takes the claim the first released, so
     * without a second look at the stamp it ran the whole sync again: the library affinity update a
     * second time, every config cache bumped twice, and connections.changed sent twice.
     */
    public function testAWorkerThatWinsTheClaimAfterAnotherSyncedTheSameFileDoesNoWork(): void
    {
        $this->appSettingsRepository = $this->createMock(AppSettingsRepository::class);
        $this->appSettingsRepository->method('getByKey')->willReturnCallback(fn(string $key): Result
            => Result::successWithArray(isset($this->storedSettings[$key]) ? ['value' => $this->storedSettings[$key]] : [], '', LogLevel::Debug));
        // The other worker stamps the signature of the same config.json and releases its claim
        // between this worker's first read and its claim.
        $this->appSettingsRepository->method('claimUntil')->willReturnCallback(function (): Result {
            $this->storedSettings['config_sync.config_json_mtime'] = (string) filemtime($this->configPath);
            $this->storedSettings['config_sync.config_json_hash'] = (string) sha1_file($this->configPath);

            return Result::successWithBool(true, '', LogLevel::Debug);
        });
        $this->appSettingsRepository->expects(self::once())->method('releaseClaim')
            ->willReturn(Result::successWithBool(true, '', LogLevel::Debug));
        $this->appSettingsRepository->expects(self::never())->method('upsertRaw');
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');
        $bumps = [];
        $this->versionedCache = self::createStub(VersionedCache::class);
        $this->versionedCache->method('bump')->willReturnCallback(static function (string $namespace) use (&$bumps): Result {
            $bumps[] = $namespace;

            return Result::success('', LogLevel::Debug);
        });
        $this->publisher = new \Tests\Support\Realtime\RecordingMercurePublisher();

        $result = $this->service()->syncFromConfigIfNeeded();

        self::assertTrue($result->isNoOp(), $result->getMessage());
        self::assertSame([], $bumps, 'The other worker already had every worker read config.json again.');
        self::assertSame([], $this->publisher->events, 'The other worker already told the open pages.');
    }

    /** The winner does the work, and hands the claim back when it is done. */
    public function testTheWinnerSyncsAndThenReleasesTheClaim(): void
    {
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());
        $this->appSettingsRepository->expects(self::once())->method('releaseClaim')
            ->willReturn(Result::successWithBool(true, '', LogLevel::Debug));

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isSuccess());
    }

    /**
     * A sync that FAILED still releases the claim, so the next caller retries at once
     * rather than waiting out a deadline that only exists to survive a crash.
     */
    public function testAFailedSyncStillReleasesTheClaim(): void
    {
        $this->libraryRepository->method('syncFromConfig')
            ->willReturn(Result::databaseFailure('boom')->withCategory('LibraryRepository'));
        $this->appSettingsRepository->expects(self::once())->method('releaseClaim')
            ->willReturn(Result::successWithBool(true, '', LogLevel::Debug));

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isFailure());
    }

    /**
     * A forced sync never claims. `force` means a person just saved settings and is
     * waiting for the outcome; answering "another worker has it" would report success
     * for a write that never happened.
     */
    public function testAForcedSyncDoesNotTakeTheClaim(): void
    {
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());
        $this->appSettingsRepository->expects(self::never())->method('claimUntil');
        $this->appSettingsRepository->expects(self::never())->method('releaseClaim');

        self::assertTrue($this->service()->syncFromConfigIfNeeded(force: true)->isSuccess());
    }

    // the hold after a failed sync

    /**
     * A sync that fails on the database is not tried again for a minute for the same
     * config.json. Every web request of the built-in server boots once, and a damaged
     * tabularr.db made each of them spend about two seconds on the library affinity update
     * that failed, so the page that says to restore a backup answered late.
     */
    public function testASyncThatFailedOnTheDatabaseIsNotTriedAgainForAMinute(): void
    {
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->expects(self::once())->method('recomputeMediaFileLibraryAffinity')
            ->willReturn(Result::databaseFailure('database disk image is malformed')->withCategory('LibraryRepository'));

        $first = $this->service()->syncFromConfigIfNeeded();
        $this->storedSettings = $this->writtenSettings;
        $second = $this->service()->syncFromConfigIfNeeded();

        self::assertTrue($first->isFailure());
        self::assertTrue($second->isNoOp(), $second->getMessage());
        self::assertStringContainsString('failed', $second->getMessage());
    }

    /** The hold names the config.json that failed and ends a minute after the failure. */
    public function testTheHoldEndsAMinuteAfterTheFailure(): void
    {
        $this->libraryRepository->method('syncFromConfig')
            ->willReturn(Result::databaseFailure('database disk image is malformed')->withCategory('LibraryRepository'));
        $before = time();

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isFailure());

        $hold = $this->writtenSettings['config_sync.failed_hold'] ?? '';
        self::assertMatchesRegularExpression('/^\d+:[0-9a-f]{40}$/', $hold);
        [$until, $hash] = explode(':', $hold, 2);
        self::assertSame(sha1_file($this->configPath), $hash);
        self::assertGreaterThanOrEqual($before + 60, (int) $until);
        self::assertLessThanOrEqual(time() + 60, (int) $until);
    }

    /** Once the minute is over, the next unattended sync tries again. */
    public function testASyncIsTriedAgainOnceTheHoldIsOver(): void
    {
        $this->storedSettings['config_sync.failed_hold'] = (time() - 1) . ':' . sha1_file($this->configPath);
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isSuccess());
    }

    /**
     * A hold never lasts longer than the minute it was written for. The clock that wrote it may
     * have run ahead and been set right since, which leaves an end a year away, and the sync at
     * startup would then never be tried again for this config.json.
     */
    public function testAHoldThatEndsLaterThanAMinuteFromNowHoldsNothing(): void
    {
        $this->storedSettings['config_sync.failed_hold'] = (time() + 365 * 86400) . ':' . sha1_file($this->configPath);
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isSuccess());
    }

    /** A config.json that changed since the failure is synced at once. */
    public function testAChangedConfigIsSyncedDuringTheHold(): void
    {
        $this->storedSettings['config_sync.failed_hold'] = (time() + 60) . ':' . str_repeat('0', 40);
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isSuccess());
    }

    /** A person who saved settings waits for the outcome, so a forced sync is never held. */
    public function testAForcedSyncIsNeverHeld(): void
    {
        $this->storedSettings['config_sync.failed_hold'] = (time() + 60) . ':' . sha1_file($this->configPath);
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        self::assertTrue($this->service()->syncFromConfigIfNeeded(force: true)->isSuccess());
    }

    /** Only a database failure holds the retry, because only that one keeps failing slowly. */
    public function testAFailureThatIsNotTheDatabasesHoldsNothing(): void
    {
        $this->libraryRepository->method('syncFromConfig')
            ->willReturn(Result::invalidArgumentFailure('a library has no path')->withCategory('LibraryRepository'));

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isFailure());
        self::assertArrayNotHasKey('config_sync.failed_hold', $this->writtenSettings);
    }

    /**
     * A forced sync that failed on the database holds the unattended ones too, because the
     * same database fails them the same way, and the person who saved can still save again.
     */
    public function testAForcedSyncThatFailedOnTheDatabaseHoldsTheUnattendedOnes(): void
    {
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')
            ->willReturn(Result::databaseFailure('database disk image is malformed')->withCategory('LibraryRepository'));

        self::assertTrue($this->service()->syncFromConfigIfNeeded(force: true)->isFailure());
        $this->storedSettings = $this->writtenSettings;
        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isNoOp());
    }

    // ordered failure propagation

    public function testLibrarySyncFailureAbortsBeforeAffinityRecompute(): void
    {
        $this->libraryRepository->method('syncFromConfig')
            ->willReturn(Result::databaseFailure('boom')->withCategory('LibraryRepository'));
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');

        $result = $this->service()->syncFromConfigIfNeeded(force: true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('boom', $result->getMessage());
    }

    public function testAffinityFailureAbortsBeforeMetadataPersist(): void
    {
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')
            ->willReturn(Result::databaseFailure('affinity failed')->withCategory('LibraryRepository'));

        $result = $this->service()->syncFromConfigIfNeeded(force: true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('affinity failed', $result->getMessage());
        // persistSyncMetadata must not run once affinity failed, and the hold is all it wrote.
        self::assertSame(['config_sync.failed_hold'], array_keys($this->writtenSettings));
    }

    // purgeRemovedPaths: the durable-identity guard

    public function testRemovedPathsAreRoutedToTheCleanerWithTheCorrectReason(): void
    {
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([
            'removed_paths' => [
                'library_path_deleted' => ['/media/movies/old'],
                'library_deleted'      => ['/media/tv/gone'],
            ],
        ]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $matcher = self::exactly(2);
        $seen = [];
        $this->deletionCleaner->expects($matcher)->method('softDeleteFilesForRemovedPath')
            ->willReturnCallback(function (string $path, string $now, string $reason) use (&$seen): Result {
                $seen[$path] = $reason;
                return Result::success();
            });

        $result = $this->service()->syncFromConfigIfNeeded(force: true);

        self::assertTrue($result->isSuccess());
        self::assertSame(DeleteReason::LIBRARY_PATH_DELETED, $seen['/media/movies/old'] ?? null);
        self::assertSame(DeleteReason::LIBRARY_DELETED, $seen['/media/tv/gone'] ?? null);
    }

    // -- The bulk-deletion guard --------------------------------------------------

    // Measured on a Debian 13 guest, 2026-09-06: a fresh install ships `libraries: []`,
    // and booting it over a copy of a real library soft-deleted 136,787 of 136,994 live
    // rows in about 35 seconds. The paths it removed did not exist on that machine at all
    // - this reconciliation reads config.json and never looks at the filesystem, so there
    // is nothing in its input that separates "the user removed these libraries" from
    // "this config has never met this database".

    // Three sides, because a guard checked only through its refusal is half tested: the
    // sync it stops, the sync it lets through, and the explicit save it must never touch.

    public function testAnUnattendedSyncThatWouldRemoveMostOfTheLibraryIsStoppedBeforeAnyWrite(): void
    {
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');
        $this->deletionCleaner->expects(self::never())->method('softDeleteFilesForRemovedPath');

        $result = $this->serviceRemoving(['/media/tv'], affected: 136787, liveTotal: 136994)
            ->syncFromConfigIfNeeded();

        self::assertTrue($result->isNoOp(), 'the boot pass ends on a no-op, not a failure it would retry as one');
        self::assertStringContainsString('136,787', $result->getMessage());
        self::assertStringContainsString('136,994', $result->getMessage());
    }

    /**
     * The refusal must NOT persist the mtime+hash pair. That pair is the "already synced"
     * guard, so writing it would mark a config that never applied as applied, and the next
     * boot would skip the only check telling the user anything is wrong.
     */
    public function testAStoppedSyncDoesNotRecordTheConfigAsSynced(): void
    {
        $written = [];
        $this->appSettingsRepository->method('upsertRaw')
            ->willReturnCallback(function (string $key) use (&$written): Result {
                $written[] = $key;
                return Result::success('', LogLevel::Debug);
            });
        $together = [];
        $this->appSettingsRepository->method('upsertTogether')
            ->willReturnCallback(function (array $values) use (&$together): Result {
                $together[] = $values;
                return Result::success('', LogLevel::Debug);
            });

        $result = $this->serviceRemoving(['/media/tv'], affected: 136787, liveTotal: 136994)
            ->syncFromConfigIfNeeded();

        self::assertTrue($result->isNoOp());
        self::assertNotContains('config_sync.config_json_hash', $written, 'a refused sync is not a completed one');
        self::assertNotContains('config_sync.config_json_mtime', $written);
        self::assertCount(1, $together, 'and the health check has nothing to read without this');
        self::assertSame(['136787', '136994'], [$together[0]['config_sync.blocked_affected'] ?? null, $together[0]['config_sync.blocked_live_total'] ?? null]);
        self::assertArrayHasKey('config_sync.blocked_at', $together[0]);
    }

    /**
     * The control: removing one library of several is a routine edit and must go through
     * untouched. On the reference library the largest single library is 63,415 of 136,994
     * live files, which is the number the 50% default is chosen around.
     */
    public function testAnUnattendedSyncRemovingOneLargeLibraryIsNotStopped(): void
    {
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')
            ->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->serviceRemoving(['/media/music'], affected: 63415, liveTotal: 136994)
            ->syncFromConfigIfNeeded();

        self::assertTrue($result->isSuccess(), '46% of the library is a removal the user may make unasked');
    }

    /**
     * A forced sync is a person acting - they saved on Settings, Libraries, or answered
     * the guard's own confirmation. Asking again would be asking a question already
     * answered, and it is what makes the health issue's advice true.
     */
    public function testAnExplicitForcedSyncIsNeverStoppedHoweverMuchItRemoves(): void
    {
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')
            ->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->serviceRemoving(['/media/tv'], affected: 136994, liveTotal: 136994)
            ->syncFromConfigIfNeeded(force: true);

        self::assertTrue($result->isSuccess());
    }

    /** With the guard off the pass proceeds, and pays for none of the counting. */
    public function testADisabledGuardNeitherStopsTheSyncNorCountsTheLibrary(): void
    {
        $this->libraryRepository->expects(self::never())->method('capturePathsForRemovedLibraries');
        $this->mediaFileRepository->expects(self::never())->method('countLiveFiles');
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')
            ->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $this->bulkDeletionGuard = new BulkDeletionGuard($this->guardConfig(100));

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isSuccess());
    }

    /**
     * A config that removes nothing is the steady state, and it must cost nothing beyond
     * the pre-flight read - no counting, and no assessment.
     */
    public function testASyncThatRemovesNoPathsNeverCountsTheLibrary(): void
    {
        $this->mediaFileRepository->expects(self::never())->method('countLiveFiles');
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')
            ->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isSuccess());
    }

    /**
     * A guard that cannot read the paths going away refuses the sync. The sync it would
     * otherwise wave through soft-deletes every file under those paths, and an unreadable
     * `library_paths` is not evidence that the removal is small.
     */
    public function testAPathCaptureFailureStopsTheSync(): void
    {
        $this->libraryRepository = $this->createMock(LibraryRepository::class);
        $this->libraryRepository->method('snapshotConfig')->willReturnCallback(fn(): Result => $this->librarySnapshot ?? Result::successWithArray([]));
        $this->libraryRepository->method('capturePathsForRemovedLibraries')
            ->willReturn(Result::databaseFailure('library_paths unreadable'));
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        $result = $this->service()->syncFromConfigIfNeeded();

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('could not be measured', $result->getMessage());
    }

    /** The same refusal when the counts behind the assessment cannot be taken. */
    public function testACountFailureStopsTheSync(): void
    {
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');
        $this->mediaFileRepository = $this->createMock(MediaFileScopeRepository::class);
        $this->mediaFileRepository->method('countLiveFilesUnderPaths')
            ->willReturn(Result::databaseFailure('count failed'));
        $this->mediaFileRepository->method('countLiveFiles')
            ->willReturn(Result::successWithInt(136994));
        $this->removedPaths = ['/media/tv'];

        $result = $this->service()->syncFromConfigIfNeeded();

        self::assertTrue($result->isNoOp());
        self::assertStringContainsString('could not be measured', $result->getMessage());
    }

    /** The refusal writes no blocked-removal counters, because there is no measurement. */
    public function testAnUnmeasuredRefusalRecordsNoCounters(): void
    {
        $this->libraryRepository = $this->createMock(LibraryRepository::class);
        $this->libraryRepository->method('snapshotConfig')->willReturnCallback(fn(): Result => $this->librarySnapshot ?? Result::successWithArray([]));
        $this->libraryRepository->method('capturePathsForRemovedLibraries')
            ->willReturn(Result::databaseFailure('library_paths unreadable'));
        $this->appSettingsRepository->expects(self::never())->method('upsertRaw');

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isNoOp());
    }

    /**
     * A service whose pre-flight reports $paths going away, carrying $affected of
     * $liveTotal live rows. Sets the three properties setUp()'s callbacks read, so a test
     * may put its own expectations on the mocks before calling this.
     *
     * @param list<string> $paths
     */
    private function serviceRemoving(array $paths, int $affected, int $liveTotal): LibraryConfigSyncService
    {
        $this->removedPaths = $paths;
        $this->affectedFiles = $affected;
        $this->liveFileTotal = $liveTotal;

        return $this->service();
    }

    // getSyncStatus

    public function testGetSyncStatusMapsEveryStoredSetting(): void
    {
        $this->appSettingsRepository = $this->createMock(AppSettingsRepository::class);
        $this->appSettingsRepository->method('getByKey')->willReturnCallback(
            fn(string $key): Result => Result::successWithArray(
                ['value' => match ($key) {
                    'config_sync.last_synced_at'      => '2026-07-18T00:00:00+00:00',
                    'config_sync.last_sync_direction' => 'file_to_db',
                    'config_sync.config_json_mtime'   => 111,
                    'config_sync.config_json_hash'    => 'deadbeef',
                    'config_sync.schema_version'      => 7,
                    default                           => null,
                }],
                '',
                LogLevel::Debug,
            ),
        );

        $status = $this->service()->getSyncStatus();

        self::assertSame('2026-07-18T00:00:00+00:00', $status['last_synced_at']);
        self::assertSame('file_to_db', $status['last_sync_direction']);
        self::assertSame(111, $status['config_json_mtime']);
        self::assertSame('deadbeef', $status['config_json_hash']);
        self::assertSame(7, $status['schema_version']);
    }

    public function testGetSyncStatusFallsBackToDefaultsWhenSettingsAreMissing(): void
    {
        // setUp already stubs getByKey to empty row to defaults.
        $status = $this->service()->getSyncStatus();

        self::assertSame(0, $status['config_json_mtime']);
        self::assertSame('', $status['config_json_hash']);
        self::assertSame(0, $status['schema_version']);
    }

    // verifyLibraryPath

    public function testVerifyLibraryPathRejectsAnEmptyPath(): void
    {
        $result = $this->service()->verifyLibraryPath('');

        self::assertTrue($result->isFailure());
    }

    public function testVerifyLibraryPathReportsAnExistingDirectory(): void
    {
        $result = $this->service()->verifyLibraryPath($this->tempDir);

        self::assertTrue($result->isSuccess());
        self::assertTrue($this->asArray($result->getValue())['exists']);
    }

    public function testVerifyLibraryPathWritesATestFileWhileTheAppIsReadAndWrite(): void
    {
        $folder = $this->untouchedFolder();

        $verified = $this->asArray($this->service()->verifyLibraryPath($folder)->getValue());

        clearstatcache();
        self::assertSame([true, true], [$verified['writable'], filemtime($folder) !== self::UNTOUCHED_TIME]);
    }

    /**
     * While Library Access is read only, and inside a library marked read only, the check
     * still says whether the folder exists and writes nothing into it.
     */
    public function testVerifyLibraryPathWritesNothingWhereTheAppMayNotWrite(): void
    {
        $folder = $this->untouchedFolder();
        $this->writePolicy = FixedWritePolicy::globallyReadOnly();
        $whileReadOnly = $this->asArray($this->service()->verifyLibraryPath($folder)->getValue());

        $this->writePolicy = null;
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('findLibraryPathForPath')->willReturn(
            new LibraryPath($folder, 'movie', 1, null, false, readOnly: true),
        );
        $markedReadOnly = $this->asArray($this->service()->verifyLibraryPath($folder)->getValue());

        clearstatcache();
        self::assertSame(
            [[true, null], [true, null], self::UNTOUCHED_TIME],
            [[$whileReadOnly['exists'], $whileReadOnly['writable']], [$markedReadOnly['exists'], $markedReadOnly['writable']], filemtime($folder)],
        );
    }

    /** A folder whose time is in the past, so a file created and deleted in it moves the time. */
    private function untouchedFolder(): string
    {
        $folder = $this->tempDir . '/untouched';
        mkdir($folder);
        touch($folder, self::UNTOUCHED_TIME);
        clearstatcache();

        return $folder;
    }

    // saveLibraries: which paths the existence check applies to

    /** A library at the tasks folder or over config.json would let a file task write them. */
    public function testSaveRefusesALibraryOverTheAppsOwnFiles(): void
    {
        foreach ([AppDataRoot::resolve(), dirname(AppDataRoot::resolve()), AppDataRoot::tasksDir()] as $path) {
            $result = $this->service()->saveLibraries([
                ['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => $path, 'media_type' => 'movie']]],
            ], requirePathsExist: false);

            self::assertTrue($result->isFailure(), $path);
            self::assertStringContainsString('A library or an import cannot use', $result->getMessage());
        }
    }

    /** Settings refuses a path at or in a folder of the app's own. One configured so before, and one a restore brings, stay. */
    public function testSaveRefusesAPathThisSaveIntroducesAtOrInAnAppFolder(): void
    {
        $places = self::createStub(AppFolderPlaces::class);
        $places->method('pathRefusal')->willReturnCallback(static fn(string $path): ?string => str_ends_with($path, '/scratch') ? 'It is also the Temp Directory.' : null);
        $this->appFolderPlaces = $places;
        $scratch = $this->tempDir . '/scratch';
        mkdir($scratch);
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());
        $entry = [['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => $scratch, 'media_type' => 'movie']]]];

        $added = $this->service()->saveLibraries($entry);
        $restored = $this->service()->saveLibraries($entry, requirePathsExist: false);
        $this->stubConfiguredLibraryPath('movies', $scratch);
        $kept = $this->service()->saveLibraries($entry);

        self::assertTrue($added->isFailure());
        self::assertSame('It is also the Temp Directory.', $added->getMessage());
        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertTrue($kept->isSuccess(), $kept->getMessage());
    }

    public function testSaveRefusesAPathThisSaveIntroducesThatDoesNotExist(): void
    {
        $result = $this->service()->saveLibraries([
            ['id' => 'movies', 'name' => 'Movies', 'paths' => [
                ['path' => $this->tempDir . '/not-there', 'media_type' => 'movie'],
            ]],
        ]);

        self::assertTrue($result->isFailure(), 'a newly-typed path that is not on disk is still a typo');
        self::assertStringContainsString('cannot use the path', $result->getMessage());
    }

    /**
     * The regression this exists for: one library path went away (a sleeping NAS, an
     * unmounted share) and the whole Libraries page froze. Every save round-trips the
     * full library set, so the stale path was re-validated on each attempt and refused
     * the save with a raw `[ConfigNormalizer]` line naming a library the user was not
     * editing. Adding a path to a *different* library was impossible until the broken
     * one was deleted.
     */
    public function testSaveKeepsAnAlreadyConfiguredPathThatNoLongerExists(): void
    {
        $missing = $this->tempDir . '/vanished';
        $present = $this->tempDir . '/movies';
        mkdir($present);
        $this->stubConfiguredLibraryPath('anime-shows', $missing);
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->saveLibraries([
            ['id' => 'anime-shows', 'name' => 'Anime', 'paths' => [
                ['path' => $missing, 'media_type' => 'series'],
            ]],
            // The library the user is actually editing, whose path is fine.
            ['id' => 'movies', 'name' => 'Movies', 'paths' => [
                ['path' => $present, 'media_type' => 'movie'],
            ]],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testAnAlreadyConfiguredPathIsNotExemptWhenTheCheckIsOff(): void
    {
        // requirePathsExist: false already skips the check wholesale (bundle/restore), so
        // the exemption must not be the thing doing the work there. Nothing to assert
        // about acknowledgment, only that the two do not interfere.
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->saveLibraries([
            ['id' => 'movies', 'name' => 'Movies', 'paths' => [
                ['path' => $this->tempDir . '/nowhere', 'media_type' => 'movie'],
            ]],
        ], requirePathsExist: false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    // helpers

    /** Make the registry report one library path as already written to config.json. */
    private function stubConfiguredLibraryPath(string $libraryId, string $path): void
    {
        $library = new Library($libraryId, $libraryId, '', [
            new LibraryPath($path, 'series', 1, null, false),
        ]);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibraries')->willReturn([$library]);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn([$library]);
    }

    /**
     * The settings page submits a library without the path that names no folder. The save keeps that
     * entry, so the files it stands for are not removed, until every stored path is submitted.
     *
     * @param list<string> $stored
     * @param list<string> $submitted
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('submissionsOfARefusedPath')]
    public function testASaveKeepsAPathThatNamesNoFolder(array $stored, array $submitted, bool $kept): void
    {
        $path = static fn(string $name): LibraryPath => new LibraryPath($name, 'movie', 1, null, false);
        $refused = ['path' => ' /', 'media_type' => 'movie'];
        $library = new Library('films', 'Films', '', [], refusedPaths: [$refused]);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibraries')->willReturn([$library]);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn([$library]);
        $this->libraryRepository = $this->createMock(LibraryRepository::class);
        $this->libraryRepository->method('snapshotConfig')->willReturn(Result::successWithArray([new Library('films', 'Films', '', array_map($path, $stored))]));
        $this->libraryRepository->method('affinityInputs')->willReturn(Result::successWithArray([]));
        $synced = [];
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')->willReturnCallback(static function (array $models) use (&$synced): Result {
            $synced = $models;

            return Result::successWithArray([]);
        });

        $result = $this->service()->saveLibraries([
            ['id' => 'films', 'name' => 'Films', 'paths' => array_map(static fn(string $name): array => ['path' => $name, 'media_type' => 'movie'], $submitted)],
        ], requirePathsExist: false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(Library::class, $synced[0]);
        self::assertSame($kept ? [$refused] : [], $synced[0]->refusedPaths);
        $written = $this->asArray(json_decode((string) file_get_contents($this->configPath), true));
        $entry = $this->asArray($this->asArray($written['libraries'] ?? [])[0] ?? []);
        self::assertSame(
            [...$submitted, ...($kept ? [' /'] : [])],
            array_column($this->asArray($entry['paths'] ?? []), 'path'),
        );
    }

    /** @return iterable<string, array{0: list<string>, 1: list<string>, 2: bool}> */
    public static function submissionsOfARefusedPath(): iterable
    {
        yield 'without any path' => [['/media/films'], [], true];
        yield 'with another path' => [['/media/films'], ['/media/other'], true];
        yield 'with one of two' => [['/media/films', '/media/more'], ['/media/films'], true];
        yield 'with the stored path' => [['/media/films'], ['/media/films'], false];
    }

    /** A save that brings one refuses it. */
    public function testASaveRefusesAPathThatNamesNoFolder(): void
    {
        $result = $this->service()->saveLibraries([
            ['id' => 'films', 'name' => 'Films', 'paths' => [['path' => ' /', 'media_type' => 'movie']]],
        ], requirePathsExist: false);

        self::assertTrue($result->isFailure());
        self::assertSame('Library path cannot be empty for library: films', $result->getMessage());
    }

    /** A restore keeps it, because the restored database holds the files of its library. */
    public function testARestoreKeepsAPathThatNamesNoFolder(): void
    {
        $synced = [];
        $this->libraryRepository->method('syncFromConfig')->willReturnCallback(static function (array $models) use (&$synced): Result {
            $synced = $models;

            return Result::successWithArray([]);
        });
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->saveLibraries([
            ['id' => 'films', 'name' => 'Films', 'paths' => [['path' => ' /', 'media_type' => 'movie']]],
        ], requirePathsExist: false, keepUnsubmittedWorkFolders: false, keepBlankPaths: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(Library::class, $synced[0]);
        self::assertCount(1, $synced[0]->refusedPaths);
    }

    // saveLibraries / saveConnections: the two stores commit in one order

    /** A failed snapshot read refuses the save before syncing database rows. */
    public function testFailedLibrarySnapshotRefusesTheSave(): void
    {
        $before = file_get_contents($this->configPath);
        $this->librarySnapshot = Result::databaseFailure('Snapshot read failed.');
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');

        $result = $this->service()->saveLibraries([], requirePathsExist: false);

        self::assertTrue($result->isFailure());
        self::assertSame('Snapshot read failed.', $result->getMessage());
        self::assertSame($before, file_get_contents($this->configPath));
    }

    /**
     * A failed database sync must leave config.json exactly as it was.
     *
     * The other order shipped, and a fresh NAS install found it: config.json was written
     * first, `syncFromConfig` then failed on a connection that could not write, and the
     * UI reported "Failed syncing libraries from config transaction". About a library
     * that had in fact been saved to the file, and that the next restart's boot-time sync
     * duly adopted. A failure that is reported as a failure and half-committed is the
     * worst of both, and it is invisible until somebody restarts.
     */
    public function testAFailedDatabaseSyncLeavesConfigJsonUntouched(): void
    {
        $before = file_get_contents($this->configPath);

        $this->libraryRepository->method('syncFromConfig')->willReturn(
            Result::databaseFailure('syncFromConfig begin failed (5): database is locked'),
        );
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');

        $result = $this->service()->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false);

        self::assertTrue($result->isFailure(), 'the save must report the database failure');
        self::assertSame(
            $before,
            file_get_contents($this->configPath),
            'config.json must not carry a change the database refused',
        );
    }

    /** The same promise on the connections half. One branch fixed and its twin left is not a fix. */
    /**
     * A save of the connections tells every open page, because what a page says a piece of work
     * needs, such as a schedule's row on System Schedules, follows the connections. A save that
     * fails changes nothing, so it tells no page.
     */
    public function testASavedConnectionTellsEveryOpenPage(): void
    {
        $this->publisher = new \Tests\Support\Realtime\RecordingMercurePublisher();
        $saved = $this->service()->saveConnections([]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame([[\App\Realtime\Mercure\MercureTopics::tasks(), \App\Realtime\Mercure\MercureEvents::CONNECTIONS_CHANGED]], array_map(static fn(array $sent): array => [$sent['topic'], $sent['event']['event_type'] ?? ''], $this->publisher->events));

        $this->publisher = new \Tests\Support\Realtime\RecordingMercurePublisher();
        $this->connectionRepositoryDb->exec('DROP TABLE connections');
        self::assertTrue($this->service()->saveConnections([])->isFailure());
        self::assertSame([], $this->publisher->events);
    }

    /**
     * A data root with no marker of its own whose database is the shared copy, in a folder whose
     * marker names another checkout, saves no connection and no library, because the save would
     * write this root's connections and libraries into the copy the main checkout's data root
     * owns. Neither the tables nor config.json change.
     */
    public function testASaveOnARootThatNamesAnotherRootsCopyIsRefused(): void
    {
        $this->sharedCopyHold = $this->holdOnTheCopy(rootMarked: false);
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');
        $before = (string) file_get_contents($this->configPath);

        $connections = $this->service()->saveConnections([
            'radarr-1' => ['type' => 'radarr', 'name' => 'Radarr', 'address' => 'radarr.test', 'port' => 7878],
        ]);
        $libraries = $this->service()->saveLibraries(['films' => ['name' => 'Films', 'paths' => []]], requirePathsExist: false);
        $added = $this->service()->addWorkFolders([]);

        self::assertTrue($connections->isFailure());
        self::assertSame(LibraryConfigSyncService::SHARED_COPY_SAVE_REFUSAL, $connections->getMessage());
        self::assertTrue($libraries->isFailure());
        self::assertSame(LibraryConfigSyncService::SHARED_COPY_SAVE_REFUSAL, $libraries->getMessage());
        self::assertTrue($added->isFailure());
        self::assertSame(LibraryConfigSyncService::SHARED_COPY_SAVE_REFUSAL, $added->getMessage());
        self::assertSame(0, $this->connectionRepositoryDb->querySingle('SELECT COUNT(*) FROM connections'));
        self::assertSame($before, file_get_contents($this->configPath));
    }

    /**
     * A worktree's preview on the main checkout's own data root, which holds the marker as the
     * copy's folder does, saves as before, because that root's config.json and the copy belong
     * together.
     */
    public function testASaveOnTheMainRootFromAWorktreeGoesOn(): void
    {
        $this->sharedCopyHold = $this->holdOnTheCopy(rootMarked: true);
        self::assertTrue($this->sharedCopyHold->holdsThisCode());
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));

        $connections = $this->service()->saveConnections([
            'radarr-1' => ['type' => 'radarr', 'name' => 'Radarr', 'address' => 'radarr.test', 'port' => 7878],
        ]);
        $libraries = $this->service()->saveLibraries(['films' => ['name' => 'Films', 'paths' => []]], requirePathsExist: false);

        self::assertTrue($connections->isSuccess(), $connections->getMessage());
        self::assertTrue($libraries->isSuccess(), $libraries->getMessage());
        self::assertSame(1, $this->connectionRepositoryDb->querySingle('SELECT COUNT(*) FROM connections'));
    }

    /**
     * A hold of this test's checkout on a copy in a temp folder whose marker names another
     * checkout, on the test's data root, which holds the same marker when `$rootMarked`.
     */
    private function holdOnTheCopy(bool $rootMarked): \App\Core\Database\Migration\SharedCopyHold
    {
        $copies = $this->createTemporaryDirectory('libconfsync-shared-databases');
        $main = $this->createTemporaryDirectory('libconfsync-main');
        self::assertTrue(\App\Core\Database\Migration\SharedCopyGuard::writeMarker($copies, $main));
        if ($rootMarked) {
            self::assertTrue(\App\Core\Database\Migration\SharedCopyGuard::writeMarker($this->tempDir, $main));
        }
        $checkout = dirname(__DIR__, 4);
        self::assertFileExists($checkout . '/.git', 'The suite runs from a git checkout.');

        return new \App\Core\Database\Migration\SharedCopyHold($this->tempDir, $checkout, $copies . '/tabularr.db');
    }

    public function testAFailedConnectionSyncLeavesConfigJsonUntouched(): void
    {
        $before = file_get_contents($this->configPath);

        // ConnectionRepository is final, so the failure is produced rather than stubbed:
        // the table its transaction writes is removed out from under the real repository.
        $this->connectionRepositoryDb->exec('DROP TABLE connections');

        $result = $this->service()->saveConnections([
            'radarr-1' => ['type' => 'radarr', 'name' => 'Radarr', 'url' => 'http://localhost:7878', 'api_key' => 'k'],
        ]);

        self::assertTrue($result->isFailure());
        self::assertSame($before, file_get_contents($this->configPath));
    }

    /**
     * A save that changes only what the affinity does not read, such as a path's media
     * servers, leaves every active path under its library, so no file can move and the
     * whole-table recompute is skipped.
     */
    public function testASaveThatMovesNoPathSkipsTheAffinityRecompute(): void
    {
        $this->affinityInputs = [
            Result::successWithArray([['library_id' => 1, 'path' => '/media/Series/TV-MAIN']]),
            Result::successWithArray([['library_id' => 1, 'path' => '/media/Series/TV-MAIN']]),
        ];
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');

        $result = $this->service()->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * A save that changes a path's text can move files between libraries, so it recomputes the
     * files under the old path and the new one, and no others.
     */
    public function testASaveThatMovesAPathRecomputesTheAffinity(): void
    {
        $this->affinityInputs = [
            Result::successWithArray([['library_id' => 1, 'path' => '/media/Series/TV-MAIN']]),
            Result::successWithArray([['library_id' => 1, 'path' => '/media/Series/TV-SHOWS']]),
        ];
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');
        $this->libraryRepository->expects(self::once())->method('recomputeMediaFileLibraryAffinityUnder')
            ->with(['/media/Series/TV-MAIN', '/media/Series/TV-SHOWS'])->willReturn(Result::success());

        $result = $this->service()->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A path moved to another library changes the answer for its files, so it recomputes them alone. */
    public function testASaveThatMovesAPathToAnotherLibraryRecomputesTheAffinity(): void
    {
        $this->affinityInputs = [
            Result::successWithArray([['library_id' => 1, 'path' => '/media/Series/TV-MAIN']]),
            Result::successWithArray([['library_id' => 2, 'path' => '/media/Series/TV-MAIN']]),
        ];
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');
        $this->libraryRepository->expects(self::once())->method('recomputeMediaFileLibraryAffinityUnder')
            ->with(['/media/Series/TV-MAIN'])->willReturn(Result::success());

        self::assertTrue($this->service()->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false)->isSuccess());
    }

    /**
     * Move to Library answers before the files under the path are pointed at their new library,
     * and a process that stops in between, as at a restart of the service, never runs that rewrite.
     * The save leaves config.json unstamped, so the next start's sync points every file at its
     * library, rather than leaving the moved files in the library they left.
     */
    public function testAStopBeforeTheFollowUpOfAMoveLeavesTheNextStartToPointTheFiles(): void
    {
        $this->affinityInputs = [
            Result::successWithArray([['library_id' => 1, 'path' => '/media/Series/TV-MAIN']]),
            Result::successWithArray([['library_id' => 2, 'path' => '/media/Series/TV-MAIN']]),
        ];
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinityUnder');
        $this->libraryRepository->expects(self::once())->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $saved = $this->service()->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false, deferAffinity: true);
        // The process stops here, and the next one starts with what the save stored.
        $this->storedSettings = $this->writtenSettings;
        $next = $this->service()->syncFromConfigIfNeeded();

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertTrue($next->isSuccess() && !$next->isNoOp(), 'the next start syncs config.json again: ' . $next->getMessage());
    }

    /**
     * The follow-up of a move points the files under the path at their library and then stamps
     * config.json as synced, so the next start reads nothing again.
     */
    public function testTheFollowUpOfAMoveStampsTheSyncSoTheNextStartReadsNothingAgain(): void
    {
        $this->affinityInputs = [
            Result::successWithArray([['library_id' => 1, 'path' => '/media/Series/TV-MAIN']]),
            Result::successWithArray([['library_id' => 2, 'path' => '/media/Series/TV-MAIN']]),
        ];
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');
        $this->libraryRepository->expects(self::once())->method('recomputeMediaFileLibraryAffinityUnder')
            ->with(['/media/Series/TV-MAIN'])->willReturn(Result::success());

        $service = $this->service();
        $saved = $service->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false, deferAffinity: true);
        $value = $saved->getValue();
        self::assertIsArray($value);
        $followed = $service->settleDeferredAffinity(Cast::toStringList($value['affinity_paths'] ?? []), Cast::toString($value['config_hash'] ?? ''));
        $this->storedSettings = $this->writtenSettings;

        self::assertTrue($followed->isSuccess(), $followed->getMessage());
        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isNoOp());
    }

    /**
     * A follow-up whose rewrite failed stamps nothing, so the next start points the files, and one
     * that finds config.json changed by a save since leaves the stamp to that save.
     */
    public function testAFollowUpStampsOnlyAfterItsRewriteAndOnlyTheFileItsSaveWrote(): void
    {
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinityUnder')->willReturnOnConsecutiveCalls(
            Result::databaseFailure('database is locked')->withCategory('LibraryRepository'),
            Result::success(),
        );
        $hash = (string) sha1_file($this->configPath);

        self::assertTrue($this->service()->settleDeferredAffinity(['/media/Series/TV-MAIN'], $hash)->isFailure());
        self::assertSame([], $this->writtenSettings);
        file_put_contents($this->configPath, '{"libraries":{"films":{}},"connections":{}}');
        self::assertTrue($this->service()->settleDeferredAffinity(['/media/Series/TV-MAIN'], $hash)->isNoOp());
        self::assertSame([], $this->writtenSettings);
    }

    /** An affinity read that fails before the write refuses the save and writes nothing. */
    public function testAFailedAffinityReadRefusesTheSaveBeforeAnyWrite(): void
    {
        $this->affinityInputs = [Result::databaseFailure('affinity read failed')];
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');

        $result = $this->service()->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false);

        self::assertTrue($result->isFailure());
        self::assertSame('{"libraries":{},"connections":{}}', file_get_contents($this->configPath));
    }

    /** The happy path still lands in both stores. */
    public function testASuccessfulSaveWritesBothStores(): void
    {
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $written = $this->asArray(json_decode((string) file_get_contents($this->configPath), true));
        self::assertStringContainsString('Films', json_encode($written['libraries'] ?? []) ?: '');
    }

    // work folders: a save and a sync keep what config.json names

    /** The settings page submits libraries alone, and the work folder it never showed survives. */
    public function testASaveKeepsTheWorkFoldersItWasNotGiven(): void
    {
        $this->stubWorkFolder();
        $synced = [];
        $this->libraryRepository->method('syncFromConfig')->willReturnCallback(
            static function (array $models) use (&$synced): Result {
                $synced = $models;

                return Result::successWithArray([]);
            },
        );
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->saveLibraries([
            ['id' => 'films', 'name' => 'Films', 'paths' => [['path' => $this->tempDir . '/films', 'media_type' => 'movie']]],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['films:library', 'downloads:work_folder'],
            self::describeEntries($synced, static fn(Library $library): string => $library->id . ':' . $library->kind->value),
        );
        $written = $this->asArray(json_decode((string) file_get_contents($this->configPath), true));
        $entries = $this->asArray($written['libraries'] ?? []);
        self::assertSame('work_folder', $this->asArray($entries[1] ?? [])['kind'] ?? null);
    }

    /** A backup restore replaces the work folders, so one the backup did not have is gone. */
    public function testASaveThatReplacesWorkFoldersDropsTheOnesItWasNotGiven(): void
    {
        $this->stubWorkFolder();
        $synced = [];
        $this->libraryRepository->method('syncFromConfig')->willReturnCallback(
            static function (array $models) use (&$synced): Result {
                $synced = $models;

                return Result::successWithArray([]);
            },
        );
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->saveLibraries(
            [['id' => 'films', 'name' => 'Films', 'paths' => [['path' => $this->tempDir . '/films', 'media_type' => 'movie']]]],
            keepUnsubmittedWorkFolders: false,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['films:library'],
            self::describeEntries($synced, static fn(Library $library): string => $library->id . ':' . $library->kind->value),
        );
        $written = $this->asArray(json_decode((string) file_get_contents($this->configPath), true));
        self::assertCount(1, $this->asArray($written['libraries'] ?? []));
    }

    /** A work folder submitted again as a work folder replaces the kept copy rather than doubling it. */
    public function testAResubmittedWorkFolderReplacesTheKeptOne(): void
    {
        $this->stubWorkFolder();
        $synced = [];
        $this->libraryRepository->method('syncFromConfig')->willReturnCallback(
            static function (array $models) use (&$synced): Result {
                $synced = $models;

                return Result::successWithArray([]);
            },
        );
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->saveLibraries([
            ['id' => 'downloads', 'name' => 'Renamed', 'kind' => 'work_folder', 'paths' => [['path' => $this->tempDir . '/downloads']]],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['downloads:Renamed'],
            self::describeEntries($synced, static fn(Library $library): string => $library->id . ':' . $library->name),
        );
    }

    /** A path's choices rank its titles' sources, so a save that moves them owes a merge, and no other save does. */
    public function testASaveThatMovesAPathsMetadataChoicesOwesAMerge(): void
    {
        $this->stubWorkFolder();
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::success());
        $owed = 0;
        $this->owedScanMerges = self::createStub(ScanOwedMergeRepository::class);
        $this->owedScanMerges->method('record')->willReturnCallback(static function () use (&$owed): Result {
            $owed++;

            return Result::successWithInt(1);
        });
        $save = fn(array $keys): bool => $this->service()->saveLibraries([
            ['id' => 'films', 'name' => 'Films', 'paths' => [['path' => $this->tempDir . '/films', 'media_type' => 'movie', ...$keys]]],
        ])->isSuccess();

        self::assertTrue($save(['read_only' => true, 'episode_order' => 'dvd']));
        self::assertSame(0, $owed);
        self::assertTrue($save(['provider_language' => 'ja-JP']));
        self::assertSame(1, $owed);
    }

    /** A hand edit of config.json moves no save, so the sync that reads it owes the merge, once for each change. */
    public function testASyncThatFindsMovedMetadataChoicesOwesAMerge(): void
    {
        $this->appSettingsRepository = $this->createMock(AppSettingsRepository::class);
        $this->appSettingsRepository->method('getByKey')->willReturnCallback(fn(string $key): Result
            => Result::successWithArray(isset($this->storedSettings[$key]) ? ['value' => $this->storedSettings[$key]] : [], '', LogLevel::Debug));
        $this->appSettingsRepository->method('upsertRaw')->willReturnCallback(function (string $key, string $value): Result {
            $this->storedSettings[$key] = $value;

            return Result::success('', LogLevel::Debug);
        });
        $this->appSettingsRepository->method('softDeleteKeys')->willReturn(Result::successWithInt(0, '', LogLevel::Debug));
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());
        $answers = [Result::databaseFailure('locked')];
        $owed = 0;
        $this->owedScanMerges = self::createStub(ScanOwedMergeRepository::class);
        $this->owedScanMerges->method('record')->willReturnCallback(static function () use (&$owed, &$answers): Result {
            $owed++;

            return array_shift($answers) ?? Result::successWithInt(1);
        });
        $sync = function (string $source): void {
            $this->libraryRegistry = self::createStub(LibraryRegistry::class);
            $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn([
                'films' => new Library('films', 'Films', '', [new LibraryPath('/films', 'movie', 1, null, false, metadataSource: $source)]),
            ]);
            self::assertTrue($this->service()->syncFromConfigIfNeeded(force: true)->isSuccess());
        };

        $sync('');
        self::assertSame(0, $owed, 'A path with no choice owes nothing.');
        $sync('themoviedb');
        $sync('themoviedb');
        self::assertSame(2, $owed, 'A debt that was refused is owed by the next sync.');
        $sync('themoviedb');
        self::assertSame(2, $owed);
        $sync('');
        self::assertSame(3, $owed, 'A choice taken back is a change.');
    }

    /** A new library cannot take a work folder's id, which config.json keys entries by. */
    public function testASaveRefusesALibraryThatTakesAWorkFoldersId(): void
    {
        $this->stubWorkFolder();
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        $result = $this->service()->saveLibraries([
            ['id' => 'downloads', 'name' => 'Downloads library', 'paths' => [['path' => $this->tempDir . '/films', 'media_type' => 'movie']]],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('work folder "Downloads"', $result->getMessage());
    }

    /** A new library cannot take a work folder's name, which the `libraries` table keeps unique. */
    public function testASaveRefusesALibraryThatTakesAWorkFoldersName(): void
    {
        $this->stubWorkFolder();
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        $result = $this->service()->saveLibraries([
            ['id' => 'dl', 'name' => 'Downloads', 'paths' => [['path' => $this->tempDir . '/films', 'media_type' => 'movie']]],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('work folder "Downloads"', $result->getMessage());
    }

    /** A library saved over a work folder is refused, naming the work folder. */
    public function testASaveRefusesALibraryThatContainsAWorkFolder(): void
    {
        $this->stubWorkFolder();
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        $result = $this->service()->saveLibraries([
            ['id' => 'everything', 'name' => 'Everything', 'paths' => [['path' => $this->tempDir, 'media_type' => 'movie']]],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('contains the work folder "Downloads"', $result->getMessage());
    }

    /**
     * The boot sync hands the database every config.json entry, so a work folder is neither
     * soft-deleted nor measured by the bulk-deletion guard as a removal.
     */
    public function testTheBootSyncKeepsTheWorkFolders(): void
    {
        $this->stubWorkFolder();
        $this->liveFileTotal = 100;
        $this->libraryRepository->expects(self::once())->method('capturePathsForRemovedLibraries')
            ->with(self::callback(static fn(array $models): bool => count($models) === 2))
            ->willReturn(Result::successWithArray([], '', LogLevel::Debug));
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')
            ->with(self::callback(static fn(array $models): bool => count($models) === 2 && $models[1] instanceof Library && $models[1]->isWorkFolder()))
            ->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->syncFromConfigIfNeeded();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** The Events page names a work folder as one, so it does not read as a new library. */
    public function testAddingAWorkFolderIsRecordedAsAWorkFolder(): void
    {
        mkdir($this->tempDir . '/downloads');
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());
        $recorder = $this->createMock(\App\Core\Events\EventRecorder::class);
        $recorder->expects(self::once())->method('record')
            ->with(self::anything(), 'Added the work folder "Downloads".');
        $this->eventRecorder = $recorder;

        $result = $this->service()->saveLibraries([
            ['id' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder', 'paths' => [['path' => $this->tempDir . '/downloads']]],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * A task launch adds its work folder beside every entry config.json holds, and starts no
     * background runner, which a CLI run would otherwise leave holding its stdout.
     */
    public function testAddingAWorkFolderKeepsEveryEntryAndStartsNoRunner(): void
    {
        $this->stubWorkFolder();
        mkdir($this->tempDir . '/subs');
        $synced = [];
        $this->libraryRepository->method('syncFromConfig')->willReturnCallback(
            static function (array $models) use (&$synced): Result {
                $synced = $models;

                return Result::successWithArray([]);
            },
        );
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());
        $supervisor = $this->createMock(BackgroundSupervisor::class);
        $supervisor->expects(self::never())->method('ensureRunning');
        $this->backgroundSupervisor = $supervisor;

        $result = $this->service()->addWorkFolders([
            ['id' => 'subs', 'name' => 'subs', 'kind' => 'work_folder', 'paths' => [['path' => $this->tempDir . '/subs', 'media_type' => 'unknown']]],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['films:library', 'downloads:work_folder', 'subs:work_folder'],
            self::describeEntries($synced, static fn(Library $library): string => $library->id . ':' . $library->kind->value),
        );
        self::assertSame(['subs'], array_map(static fn(Library $library): string => $library->id, $result->getValue()));
        $written = $this->asArray(json_decode((string) file_get_contents($this->configPath), true));
        self::assertCount(3, $this->asArray($written['libraries'] ?? []));
    }

    /** The Libraries step adds several libraries in one save, keeps every entry, and starts the runner a watched path needs. */
    public function testAddingLibrariesKeepsEveryEntryAndReturnsTheNewOnes(): void
    {
        $this->stubWorkFolder();
        mkdir($this->tempDir . '/tv');
        mkdir($this->tempDir . '/music');
        $synced = [];
        $this->libraryRepository->method('syncFromConfig')->willReturnCallback(
            static function (array $models) use (&$synced): Result {
                $synced = $models;

                return Result::successWithArray([]);
            },
        );
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());
        $supervisor = $this->createMock(BackgroundSupervisor::class);
        $supervisor->expects(self::once())->method('ensureRunning')->with(true)->willReturn(Result::success());
        $this->backgroundSupervisor = $supervisor;

        $result = $this->service()->addLibraries([
            ['id' => 'tv', 'name' => 'TV', 'paths' => [['path' => $this->tempDir . '/tv', 'media_type' => 'series', 'inotify_enabled' => true]]],
            ['id' => 'music', 'name' => 'Music', 'paths' => [['path' => $this->tempDir . '/music', 'media_type' => 'music', 'title_depth' => 2]]],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['films:library', 'downloads:work_folder', 'tv:library', 'music:library'],
            self::describeEntries($synced, static fn(Library $library): string => $library->id . ':' . $library->kind->value),
        );
        self::assertSame(['tv', 'music'], array_map(static fn(Library $library): string => $library->id, $result->getValue()));
    }

    /** A path that is not a folder here refuses the whole call, and nothing is written. */
    public function testAddingLibrariesRefusesAMissingPath(): void
    {
        $this->stubWorkFolder();
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        $result = $this->service()->addLibraries([
            ['id' => 'tv', 'name' => 'TV', 'paths' => [['path' => $this->tempDir . '/nowhere', 'media_type' => 'series']]],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('cannot use the path', $result->getMessage());
    }

    public function testRemovingAWorkFolderKeepsEveryOtherEntryAndStartsNoRunner(): void
    {
        $this->stubWorkFolder();
        $synced = [];
        $this->libraryRepository->method('syncFromConfig')->willReturnCallback(
            static function (array $models) use (&$synced): Result {
                $synced = $models;

                return Result::successWithArray([]);
            },
        );
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());
        $supervisor = $this->createMock(BackgroundSupervisor::class);
        $supervisor->expects(self::never())->method('ensureRunning');
        $this->backgroundSupervisor = $supervisor;

        $result = $this->service()->removeWorkFolder('downloads');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['films:library'],
            self::describeEntries($synced, static fn(Library $library): string => $library->id . ':' . $library->kind->value),
        );
    }

    /** A library id is not removed through the work folder path, whose caller purges first. */
    public function testRemovingALibraryThroughTheWorkFolderPathIsRefused(): void
    {
        $this->stubWorkFolder();
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        $result = $this->service()->removeWorkFolder('films');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('No work folder has the ID films', $result->getMessage());
    }

    // addMediaServerToPaths: the Library paths step of a new media server

    /** Add names the server on exactly the checked paths, keeps every other list, and writes config.json once. */
    public function testAddingAMediaServerWritesExactlyTheCheckedPathsInOneWrite(): void
    {
        $this->stubMediaServerLibraries();
        $writes = 0;
        $this->versionedCache = self::createStub(VersionedCache::class);
        $this->versionedCache->method('bump')->willReturnCallback(static function (string $namespace) use (&$writes): Result {
            if ($namespace === CacheNamespace::CONFIG_GLOBAL) {
                $writes++;
            }

            return Result::success('', LogLevel::Debug);
        });
        $projected = [];
        $this->libraryRepository->expects(self::once())->method('syncFromConfig')->willReturnCallback(
            static function (array $models) use (&$projected): Result {
                $projected = $models;

                return Result::successWithArray([]);
            },
        );
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->addMediaServerToPaths('plex_new', [$this->tempDir . '/movies', $this->tempDir . '/series']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['added' => 2], $result->getValue());
        self::assertSame(1, $writes);
        $expected = [
            $this->tempDir . '/movies' => ['jellyfin_main', 'plex_new'],
            $this->tempDir . '/videos' => ['jellyfin_main'],
            $this->tempDir . '/series' => ['plex_new'],
        ];
        self::assertSame($expected, $this->writtenMediaServers());
        $fromProjection = [];
        foreach ($projected as $library) {
            self::assertInstanceOf(Library::class, $library);
            foreach ($library->paths as $path) {
                $fromProjection[$path->path] = $path->mediaServers;
            }
        }
        self::assertSame($expected, $fromProjection);
    }

    /** A path that left config.json while the step was open refuses the whole call and writes nothing. */
    public function testAddingAMediaServerToAPathNoLongerConfiguredWritesNothing(): void
    {
        $this->stubMediaServerLibraries();
        $before = (string) file_get_contents($this->configPath);
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        $result = $this->service()->addMediaServerToPaths('plex_new', [$this->tempDir . '/movies', $this->tempDir . '/gone']);

        self::assertTrue($result->isFailure());
        self::assertSame('This library path is no longer configured: ' . $this->tempDir . '/gone.', $result->getMessage());
        self::assertSame($before, file_get_contents($this->configPath));
    }

    /** Only a media server joins a path, and an empty list of checked paths is refused rather than read as Skip. */
    public function testAddingSomethingOtherThanAMediaServerOrNoPathIsRefused(): void
    {
        $this->stubMediaServerLibraries();
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        $manager = $this->service()->addMediaServerToPaths('sonarr_main', [$this->tempDir . '/series']);
        $none = $this->service()->addMediaServerToPaths('plex_new', []);

        self::assertTrue($manager->isFailure());
        self::assertTrue($none->isFailure());
        self::assertSame('No media server has the ID sonarr_main.', $manager->getMessage());
        self::assertSame('Check at least one library path.', $none->getMessage());
    }

    // A connection missing from config.json

    /** The unattended sync stops using it and clears nothing, whatever the guard then says. */
    public function testAnUnattendedSyncMarksAMissingConnectionBeforeTheGuardStopsTheLibraries(): void
    {
        $this->liveConnection('plex_main', 'plex');
        $this->dataPurges = [$this->countingPurge()];
        $result = $this->serviceRemoving(['/media/tv'], affected: 136787, liveTotal: 136994)->syncFromConfigIfNeeded();

        self::assertTrue($result->isNoOp());
        self::assertSame(['plex_main'], $this->missingKeys());
        self::assertSame(0, $this->owedCount());
    }

    /** A save that drops a connection nobody chose to delete, as an import or a restore does, clears nothing. */
    public function testASaveClearsOnlyTheConnectionsItNames(): void
    {
        $this->liveConnection('plex_main', 'plex');
        $this->liveConnection('emby_main', 'emby');
        $this->dataPurges = [$this->countingPurge()];
        $saved = $this->service()->saveConnections([], ['emby_main']);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame(['plex_main'], $this->missingKeys());
        self::assertSame(1, $this->owedCount());
        self::assertSame('emby_main', $this->connectionRepositoryDb->querySingle('SELECT c.config_key FROM connection_data_clears d JOIN connections c ON c.id = d.connection_id'));
    }

    /** A library save stamps config.json as synced, so it marks what an unsynced edit took out. */
    public function testALibrarySaveMarksAConnectionAnUnsyncedEditTookOut(): void
    {
        $this->storedSignature('another file');
        $this->liveConnection('plex_main', 'plex');
        $this->dataPurges = [$this->countingPurge()];
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $saved = $this->service()->saveLibraries([], requirePathsExist: false);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame(['plex_main'], $this->missingKeys());
        self::assertSame(0, $this->owedCount());
    }

    /** A library save of the file the last sync read leaves the connections alone. */
    public function testALibrarySaveOfASyncedFileSyncsNoConnection(): void
    {
        $this->storedSignature((string) sha1_file($this->configPath));
        $this->liveConnection('plex_main', 'plex');
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $saved = $this->service()->saveLibraries([], requirePathsExist: false);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame(1, $this->connectionRepositoryDb->querySingle('SELECT COUNT(*) FROM connections WHERE deleted_at IS NULL'));
    }

    /** A library save whose connection sync fails writes nothing. */
    public function testALibrarySaveWhoseConnectionSyncFailsIsRefused(): void
    {
        $this->storedSignature('another file');
        $before = file_get_contents($this->configPath);
        $this->connectionRepositoryDb->exec('DROP TABLE connections');
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        self::assertTrue($this->service()->saveLibraries([], requirePathsExist: false)->isFailure());
        self::assertSame($before, file_get_contents($this->configPath));
    }

    /** A library save the tables refuse puts the connections back. */
    public function testARefusedLibrarySavePutsTheConnectionsBack(): void
    {
        $this->storedSignature('another file');
        $this->liveConnection('plex_main', 'plex');
        $this->dataPurges = [$this->countingPurge()];
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::databaseFailure('refused'));

        self::assertTrue($this->service()->saveLibraries([], requirePathsExist: false)->isFailure());
        self::assertSame([], $this->missingKeys());
        self::assertSame(1, $this->connectionRepositoryDb->querySingle('SELECT COUNT(*) FROM connections WHERE deleted_at IS NULL'));
        self::assertSame(0, $this->owedCount());
    }

    /** One entry that cannot be read is no reason to call every connection missing. */
    public function testAConnectionsBlockThatCannotBeReadEndsTheSync(): void
    {
        file_put_contents($this->configPath, '{"libraries":{},"connections":{"plex_main":{"type":"plex","address":""}}}');
        $this->liveConnection('plex_main', 'plex');
        $this->dataPurges = [$this->countingPurge()];
        $this->libraryRepository->expects(self::never())->method('syncFromConfig');

        self::assertTrue($this->service()->syncFromConfigIfNeeded()->isFailure());
        self::assertTrue($this->service()->saveLibraries([], requirePathsExist: false)->isFailure());
        self::assertSame([], $this->missingKeys());
    }

    /** Deleting a connection a library path of config.json names is refused, projected or not. */
    public function testDeletingAConnectionAStoredPathNamesIsRefused(): void
    {
        $this->liveConnection('sonarr_main', 'sonarr');
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn([
            new Library('shows', 'Shows', '', [new LibraryPath($this->tempDir . '/series', 'series', 1, 'sonarr_main', false)]),
        ]);
        $refused = $this->service()->saveConnections([], ['sonarr_main']);

        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('still assigned', $refused->getMessage());
        self::assertSame(0, $this->owedCount());
    }

    /** A key that names another service now is projected by the next sync onto the paths that name it. */
    public function testARetypedKeyALibraryPathNamesLeavesThePathForTheNextSync(): void
    {
        $written = [];
        $this->appSettingsRepository->method('upsertRaw')->willReturnCallback(static function (string $key) use (&$written): Result {
            $written[] = $key;

            return Result::success('', LogLevel::Debug);
        });
        $this->storedSignature((string) sha1_file($this->configPath));
        $this->liveConnection('media', 'plex');
        $this->connectionRegistry = self::createStub(ConnectionRegistry::class);
        $this->connectionRegistry->method('getConnections')->willReturn([new Connection('media', 'media', 'plex', true, 'host', 1, false, '', '', '')]);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn([
            new Library('shows', 'Shows', '', [new LibraryPath($this->tempDir . '/series', 'series', 1, null, false, ['media'])]),
        ]);
        self::assertTrue($this->service()->saveConnections(['media' => ['type' => 'emby', 'name' => 'media', 'address' => 'host', 'port' => 1]])->isSuccess());

        self::assertSame([], $written);
    }

    /** A library save reads the connections the file has, not what the worker read before the edit. */
    public function testALibrarySaveReadsTheFilesConnections(): void
    {
        $this->storedSignature('another file');
        $this->liveConnection('plex_main', 'plex');
        $this->dataPurges = [$this->countingPurge()];
        $this->connectionRegistry = self::createStub(ConnectionRegistry::class);
        $this->connectionRegistry->method('getConnections')->willReturn([new Connection('plex_main', 'plex_main', 'plex', true, 'host', 1, false, '', '', '')]);
        $bumped = [];
        $this->versionedCache = self::createStub(VersionedCache::class);
        $this->versionedCache->method('bump')->willReturnCallback(static function (string $namespace) use (&$bumped): Result {
            $bumped[] = $namespace;

            return Result::success('', LogLevel::Debug);
        });
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        self::assertTrue($this->service()->saveLibraries([], requirePathsExist: false)->isSuccess());

        self::assertSame(['plex_main'], $this->missingKeys());
        self::assertSame(['config_connections', 'config_libraries'], array_slice($bumped, 0, 2));
    }

    /** A page sends back no connection it cannot show, so a save keeps the lost ones, and a manager that was chosen. */
    public function testAPageSaveKeepsTheConnectionsAPathLost(): void
    {
        file_put_contents($this->configPath, '{"libraries":{},"connections":{"sonarr_new":{"type":"sonarr","name":"New","address":"host","port":8989},"emby_main":{"type":"emby","name":"Emby","address":"host","port":8096}}}');
        mkdir($this->tempDir . '/series');
        mkdir($this->tempDir . '/anime');
        $stored = new Library('shows', 'Shows', '', [
            new LibraryPath($this->tempDir . '/series', 'series', 1, 'sonarr_gone', false, ['emby_main', 'plex_gone']),
            new LibraryPath($this->tempDir . '/anime', 'series', 1, 'sonarr_gone', false, ['plex_gone']),
        ]);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn([$stored]);
        $this->libraryRegistry->method('getLibraries')->willReturn([$stored]);
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $saved = $this->service()->saveLibraries([['id' => 'shows', 'name' => 'Renamed', 'paths' => [
            ['path' => $this->tempDir . '/series', 'media_type' => 'series', 'media_servers' => ['emby_main']],
            ['path' => $this->tempDir . '/anime', 'media_type' => 'series', 'connection_config_key' => 'sonarr_new', 'media_servers' => []],
        ]]]);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame([$this->tempDir . '/series' => ['emby_main', 'plex_gone'], $this->tempDir . '/anime' => ['plex_gone']], $this->writtenMediaServers());
        $written = (string) file_get_contents($this->configPath);
        self::assertSame(1, substr_count($written, '"sonarr_gone"'));
        self::assertSame(1, substr_count($written, '"connection_id": "sonarr_new"'));
    }

    /** A restore and an import bring paths that name a connection this file does not have. */
    public function testARestoreBringsPathsThatNameAMissingConnection(): void
    {
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $saved = $this->service()->saveLibraries([['id' => 'shows', 'name' => 'Shows', 'paths' => [
            ['path' => $this->tempDir . '/away', 'media_type' => 'series', 'connection_id' => 'sonarr_gone', 'media_servers' => ['plex_gone']],
        ]]], requirePathsExist: false, keepUnsubmittedWorkFolders: false);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame([$this->tempDir . '/away' => ['plex_gone']], $this->writtenMediaServers());
    }

    /** Saving connections beside an edit no sync has applied leaves the edit for the next sync. */
    public function testAConnectionSaveLeavesAnUnsyncedEditUnstamped(): void
    {
        $written = [];
        $this->appSettingsRepository->method('upsertRaw')->willReturnCallback(static function (string $key) use (&$written): Result {
            $written[] = $key;

            return Result::success('', LogLevel::Debug);
        });
        $this->storedSignature('another file');
        self::assertTrue($this->service()->saveConnections([])->isSuccess());
        self::assertSame([], $written);

        $this->storedSignature((string) sha1_file($this->configPath));
        self::assertTrue($this->service()->saveConnections([])->isSuccess());
        self::assertContains('config_sync.config_json_hash', $written);
    }

    /** A connection added under an id a library path names is projected by the next sync, so the file stays unstamped. */
    public function testAddingAConnectionALibraryPathNamesLeavesThePathForTheNextSync(): void
    {
        $written = [];
        $this->appSettingsRepository->method('upsertRaw')->willReturnCallback(static function (string $key) use (&$written): Result {
            $written[] = $key;

            return Result::success('', LogLevel::Debug);
        });
        $this->storedSignature((string) sha1_file($this->configPath));
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn([
            new Library('shows', 'Shows', '', [new LibraryPath($this->tempDir . '/series', 'series', 1, 'sonarr_main', false, ['plex_main'])]),
        ]);
        $sonarr = ['type' => 'sonarr', 'name' => 'Sonarr', 'address' => 'sonarr.test', 'port' => 8989];
        self::assertTrue($this->service()->saveConnections(['sonarr_main' => $sonarr])->isSuccess());
        self::assertSame([], $written);

        $this->storedSignature((string) sha1_file($this->configPath));
        self::assertTrue($this->service()->saveConnections(['sonarr_other' => $sonarr])->isSuccess());
        self::assertContains('config_sync.config_json_hash', $written, 'No path names this one.');
    }

    /** A library save keeps the connection config.json lost on the path that names it, and refuses it on a new one. */
    public function testALibrarySaveKeepsAStoredPathsMissingConnection(): void
    {
        mkdir($this->tempDir . '/series');
        mkdir($this->tempDir . '/more');
        $stored = new Library('shows', 'Shows', '', [new LibraryPath($this->tempDir . '/series', 'series', 1, 'sonarr_main', false, ['plex_main'])]);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn([$stored]);
        $this->libraryRegistry->method('getLibraries')->willReturn([$stored]);
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([]));
        $saved = $this->service()->saveLibraries([$stored->toConfigArray()]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame([$this->tempDir . '/series' => ['plex_main']], $this->writtenMediaServers());

        $other = ['id' => 'more', 'name' => 'More', 'paths' => [['path' => $this->tempDir . '/more', 'media_type' => 'series', 'media_servers' => ['emby_gone']]]];
        $refused = $this->service()->saveLibraries([$stored->toConfigArray(), $other]);
        self::assertTrue($refused->isFailure());
        self::assertSame('Unknown media_servers entry "emby_gone" in library more', $refused->getMessage());
    }

    private function liveConnection(string $key, string $type): void
    {
        $this->connectionRepositoryDb->exec("INSERT INTO connections (config_key, name, type) VALUES ('{$key}', '{$key}', '{$type}')");
    }

    /** A purge that counts three titles of any connection. */
    private function countingPurge(): ConnectionDataPurge
    {
        $purge = self::createStub(ConnectionDataPurge::class);
        $purge->method('countData')->willReturn(Result::successWithArray([
            new \App\Connections\Registry\ConnectionDataCount(\App\Connections\Registry\ConnectionDataKind::Titles, 3),
        ]));

        return $purge;
    }

    /** @return list<string> */
    private function missingKeys(): array
    {
        $listed = (new MissingConnections($this->connectionRepositoryMain, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new ConnectionDataPurges()))->list();
        self::assertTrue($listed->isSuccess(), $listed->getMessage());

        return array_column($listed->getValue(), 'configKey');
    }

    private function owedCount(): int
    {
        return Cast::toInt($this->connectionRepositoryDb->querySingle('SELECT COUNT(*) FROM connection_data_clears'));
    }

    private function storedSignature(string $hash): void
    {
        $this->storedSettings['config_sync.config_json_hash'] = $hash;
    }

    /** Stubs config.json and both registries: Movies and Videos in Films, Series in Shows, and three connections. */
    private function stubMediaServerLibraries(): void
    {
        foreach (['movies', 'videos', 'series'] as $folder) {
            if (!is_dir($this->tempDir . '/' . $folder)) {
                mkdir($this->tempDir . '/' . $folder);
            }
        }
        $connections = [
            new Connection('plex_new', 'Plex New', 'plex', true, 'plex.test', 32400, false, '', 'key', ''),
            new Connection('jellyfin_main', 'Jellyfin', 'jellyfin', true, 'jellyfin.test', 8096, false, '', 'key', ''),
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'sonarr.test', 8989, false, '', 'key', ''),
        ];
        $libraries = [
            new Library('films', 'Films', '', [
                new LibraryPath($this->tempDir . '/movies', 'movie', 1, null, false, ['jellyfin_main']),
                new LibraryPath($this->tempDir . '/videos', 'movie', 1, null, false, ['jellyfin_main']),
            ]),
            new Library('shows', 'Shows', '', [new LibraryPath($this->tempDir . '/series', 'series', 1, null, false)]),
        ];
        $byId = [];
        $document = ['connections' => [], 'libraries' => []];
        foreach ($connections as $connection) {
            $byId[$connection->id] = $connection;
            $document['connections'][$connection->id] = $connection->toConfigArray();
        }
        foreach ($libraries as $library) {
            $document['libraries'][] = $library->toConfigArray();
        }
        file_put_contents($this->configPath, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->connectionRegistry = self::createStub(ConnectionRegistry::class);
        $this->connectionRegistry->method('getConnections')->willReturn($connections);
        $this->connectionRegistry->method('getConnection')->willReturnCallback(static fn(?string $id): ?Connection => $byId[(string) $id] ?? null);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibraries')->willReturn($libraries);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn($libraries);
    }

    /**
     * Each path config.json holds now, with the media servers it names.
     *
     * @return array<string, mixed>
     */
    private function writtenMediaServers(): array
    {
        $written = $this->asArray(json_decode((string) file_get_contents($this->configPath), true));
        $servers = [];
        foreach ($this->asArray($written['libraries'] ?? []) as $library) {
            foreach ($this->asArray($this->asArray($library)['paths'] ?? []) as $path) {
                $path = $this->asArray($path);
                $servers[Cast::toString($path['path'] ?? '')] = $path['media_servers'] ?? null;
            }
        }

        return $servers;
    }

    /**
     * One line per entry the repository was handed.
     *
     * @param array<mixed> $models
     * @param callable(Library): string $describe
     * @return list<string>
     */
    private static function describeEntries(array $models, callable $describe): array
    {
        $lines = [];
        foreach ($models as $model) {
            self::assertInstanceOf(Library::class, $model);
            $lines[] = $describe($model);
        }

        return $lines;
    }

    /** Stubs config.json as one library, Films, and one work folder, Downloads. */
    private function stubWorkFolder(): void
    {
        foreach (['films', 'downloads'] as $folder) {
            if (!is_dir($this->tempDir . '/' . $folder)) {
                mkdir($this->tempDir . '/' . $folder);
            }
        }
        $library = new Library('films', 'Films', '', [new LibraryPath($this->tempDir . '/films', 'movie', 1, null, false)]);
        $workFolder = new Library(
            'downloads',
            'Downloads',
            '',
            [new LibraryPath($this->tempDir . '/downloads', 'unknown', 1, null, false)],
            LibraryKind::WorkFolder,
        );
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getLibraries')->willReturn([$library]);
        $this->libraryRegistry->method('getWorkFolders')->willReturn([$workFolder]);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn([$library, $workFolder]);
    }

    private function service(): LibraryConfigSyncService
    {
        $held = self::createStub(\App\Library\Cleanup\HeldLibraries::class);
        $held->method('isHeld')->willReturn(Result::successWithBool(false));
        $held->method('isStale')->willReturn(Result::successWithBool(false));

        return new LibraryConfigSyncService(
            $this->config,
            $this->appSettingsRepository,
            $this->libraryRepository,
            $this->connectionRepository,
            $this->deletionCleaner,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            new ConfigNormalizer(),
            new ConfigJsonStore(
                new ConfigDocumentLoader(),
                new ConfigNormalizer(),
                $this->versionedCache,
                self::createStub(ResultHandler::class),
            ),
            $this->connectionRegistry,
            $this->libraryRegistry,
            $this->versionedCache,
            new MountMapResolver($this->config, self::createStub(LoggerInterface::class)),
            $this->backgroundSupervisor,
            // Mocked: identity discovery is a best-effort HTTP probe fired after the save
            // has already committed, and no assertion here is about it.
            self::createStub(MediaServerIdentityRefresh::class),
            $this->eventRecorder ?? self::createStub(\App\Core\Events\EventRecorder::class),
            $this->mediaFileRepository,
            $this->bulkDeletionGuard,
            // Real, because verifyLibraryPath() is a measurement and a stub would make its
            // answer the test's own. The guard probes everything, so nothing here is skipped
            // for being slow.
            new \App\Core\Files\DirectoryWriteProbe(),
            ProbeGuardFactory::probesEverything(),
            new MediaLocationMoveJournal($this->tempDir . '/media-location-move.json'),
            $this->writePolicy ?? FixedWritePolicy::readAndWrite(),
            new MissingConnections($this->connectionRepositoryMain, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new ConnectionDataPurges(...$this->dataPurges)),
            $held,
            $this->owedScanMerges ?? self::createStub(ScanOwedMergeRepository::class),
            $this->appFolderPlaces ?? self::createStub(AppFolderPlaces::class),
            $this->publisher ?? new \Tests\Support\Realtime\RecordingMercurePublisher(),
            // No marker in the test's folders unless a test sets a hold, so the hold never applies.
            $this->sharedCopyHold ?? new \App\Core\Database\Migration\SharedCopyHold($this->tempDir, $this->tempDir, $this->tempDir . '/tabularr.db'),
        );
    }

    /** Stub getByKey so the stored config-signature metadata equals $path's real signature. */
    private function stubStoredSignature(string $path): void
    {
        $hash = (string) sha1_file($path);
        $mtime = (int) filemtime($path);

        $this->appSettingsRepository = $this->createMock(AppSettingsRepository::class);
        $this->appSettingsRepository->method('upsertRaw')->willReturn(Result::success('', LogLevel::Debug));
        $this->appSettingsRepository->method('getByKey')->willReturnCallback(
            fn(string $key): Result => Result::successWithArray(
                ['value' => match ($key) {
                    'config_sync.config_json_mtime' => $mtime,
                    'config_sync.config_json_hash'  => $hash,
                    default                         => '',
                }],
                '',
                LogLevel::Debug,
            ),
        );
        // Rebuilt from scratch above, so the base stubs from setUp() are gone with it.
        $this->appSettingsRepository->method('softDeleteKeys')
            ->willReturn(Result::successWithInt(0, '', LogLevel::Debug));
    }

    private function migratedDatabase(): MainDatabase
    {
        $db = new SqliteConnection($this->tempDir . '/library.db');

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached', LogLevel::Debug));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured', LogLevel::Debug));

        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $libraryDb, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();

        return $libraryDb;
    }

    /** @return array<mixed> */
    private function asArray(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /** A Config stub answering $percent for the bulk-deletion threshold and nothing else. */
    private function guardConfig(int $percent): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn($percent);

        return $config;
    }
}

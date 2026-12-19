<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Services;

use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\MissingConnectionSql;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Background\BackgroundSupervisor;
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
use App\Library\Cleanup\LibraryPathDeletionCleaner;
use App\Library\Exclusions\AppFolderPlaces;
use App\Library\Files\DeleteReason;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Library\Services\LibrariesAndConnectionsSave;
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
 * Covers {@see LibrariesAndConnectionsSave}, which saves the libraries and the connections into the
 * database, their one store. The library repository is a mock, so a test reads what a save handed
 * it, and the connection repository is real over a migrated temporary database, because it is
 * final.
 *
 *   - The saves of the libraries, the work folders, and the connections, and what each refuses.
 *   - {@see LibrariesAndConnectionsSave::verifyLibraryPath()} with empty and existing paths.
 */
#[AllowMockObjectsWithoutExpectations]
final class LibrariesAndConnectionsSaveTest extends TestCase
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
    private ?\App\Core\Events\EventRecorder $eventRecorder = null;
    private ?\Tests\Support\Realtime\RecordingMercurePublisher $publisher = null;

    /** @var list<list<Library>> the libraries each save handed the tables, in order */
    private array $savedLibraries = [];

    private ConnectionRepository $connectionRepository; // final. Built real
    /** The real connection repository's underlying database, so a test can break it on purpose. */
    private SqliteConnection $connectionRepositoryDb;
    private MainDatabase $connectionRepositoryMain;
    /** @var array<string, string> the settings rows a test stores */
    private array $storedSettings = [];
    /** @var array<string, string> the settings rows the service wrote, by key */
    private array $writtenSettings = [];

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
        $this->recordLibrarySaves();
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
        $this->recordLibrarySaves();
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
        $this->recordLibrarySaves();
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
        self::assertSame($submitted, array_map(static fn(LibraryPath $path): string => $path->path, $synced[0]->paths));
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
        $this->recordLibrarySaves();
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
        $this->recordLibrarySaves();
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
        $this->recordLibrarySaves();
        $this->libraryRepository->expects(self::never())->method('recomputeMediaFileLibraryAffinity');
        $this->libraryRepository->expects(self::once())->method('recomputeMediaFileLibraryAffinityUnder')
            ->with(['/media/Series/TV-MAIN'])->willReturn(Result::success());

        self::assertTrue($this->service()->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false)->isSuccess());
    }

    /** A follow-up whose rewrite failed leaves its paths owed, so the next start points the files. */
    public function testAFollowUpWhoseRewriteFailedLeavesItsPathsOwed(): void
    {
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinityUnder')->willReturn(Result::databaseFailure('database is locked')->withCategory('LibraryRepository'));

        self::assertTrue($this->service()->settleDeferredAffinity(['/media/Series/TV-MAIN'])->isFailure());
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

    /** A save writes the tables, and then the copy of the libraries and the connections. */
    public function testASuccessfulSaveWritesTheTablesAndTheCopy(): void
    {
        $this->recordLibrarySaves();
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());

        $result = $this->service()->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['films'], array_map(static fn(Library $library): string => $library->id, $this->savedLibraries[0]));
        self::assertFileExists($this->tempDir . '/' . LibrariesAndConnectionsCopy::FILE_NAME);
        self::assertSame('{"libraries":{},"connections":{}}', file_get_contents($this->configPath), 'config.json keeps no libraries.');
    }

    /**
     * The files under a path a save took out of a library leave with the reason the History
     * page shows for them, which tells a path taken out from a whole library deleted, and the
     * files under a removed path that is still a library path elsewhere stay.
     */
    public function testRemovedPathsAreRoutedToTheCleanerWithTheCorrectReason(): void
    {
        $this->libraryRepository->method('syncFromConfig')->willReturn(Result::successWithArray([
            'removed_paths' => [
                'library_path_deleted' => ['/media/movies/old', '/media/kept'],
                'library_deleted' => ['/media/tv/gone'],
            ],
        ]));
        $this->libraryRepository->method('recomputeMediaFileLibraryAffinity')->willReturn(Result::success());
        $this->affinityInputs = [
            Result::successWithArray([]),
            Result::successWithArray([['library_id' => 3, 'path' => '/media/kept']]),
        ];

        $seen = [];
        $this->deletionCleaner->expects(self::exactly(2))->method('softDeleteFilesForRemovedPath')
            ->willReturnCallback(function (string $path, string $now, string $reason) use (&$seen): Result {
                $seen[$path] = $reason;

                return Result::success();
            });

        $result = $this->service()->saveLibraries([
            'films' => ['name' => 'Films', 'paths' => []],
        ], requirePathsExist: false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            '/media/movies/old' => DeleteReason::LIBRARY_PATH_DELETED,
            '/media/tv/gone' => DeleteReason::LIBRARY_DELETED,
        ], $seen);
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

    /** The Events page names a work folder as one, so it does not read as a new library. */
    public function testAddingAWorkFolderIsRecordedAsAWorkFolder(): void
    {
        mkdir($this->tempDir . '/downloads');
        $this->recordLibrarySaves();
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

    /** Add names the server on exactly the checked paths, keeps every other list, and writes the tables once. */
    public function testAddingAMediaServerWritesExactlyTheCheckedPathsInOneWrite(): void
    {
        $this->stubMediaServerLibraries();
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
        $expected = [
            $this->tempDir . '/movies' => ['jellyfin_main', 'plex_new'],
            $this->tempDir . '/videos' => ['jellyfin_main'],
            $this->tempDir . '/series' => ['plex_new'],
        ];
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

    /** A save that leaves out a connection nobody chose to delete keeps it in use, and clears only the one it names. */
    public function testASaveClearsOnlyTheConnectionsItNames(): void
    {
        $this->liveConnection('plex_main', 'plex');
        $this->liveConnection('emby_main', 'emby');
        $saved = $this->service()->saveConnections([], ['emby_main']);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame([], $this->missingKeys());
        self::assertSame(1, $this->connectionRepositoryDb->querySingle("SELECT COUNT(*) FROM connections WHERE config_key = 'plex_main' AND deleted_at IS NULL"));
        self::assertSame(1, $this->owedCount());
        self::assertSame('emby_main', $this->connectionRepositoryDb->querySingle('SELECT c.config_key FROM connection_data_clears d JOIN connections c ON c.id = d.connection_id'));
    }

    /** A save of the libraries leaves the connections alone. */
    public function testALibrarySaveLeavesTheConnectionsAlone(): void
    {
        $this->liveConnection('plex_main', 'plex');
        $this->recordLibrarySaves();
        $saved = $this->service()->saveLibraries([], requirePathsExist: false);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame(1, $this->connectionRepositoryDb->querySingle('SELECT COUNT(*) FROM connections WHERE deleted_at IS NULL'));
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

    /** An import brings paths that name a connection the tables do not hold, as the document it came from did. */
    public function testAnImportBringsPathsThatNameAConnectionTheTablesDoNotHold(): void
    {
        $this->recordLibrarySaves();
        $saved = $this->service()->importLibraries([['id' => 'shows', 'name' => 'Shows', 'paths' => [
            ['path' => $this->tempDir . '/away', 'media_type' => 'series', 'connection_id' => 'sonarr_gone', 'media_servers' => ['plex_gone']],
        ]]]);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame([$this->tempDir . '/away' => ['plex_gone']], $this->writtenMediaServers());
    }

    private function liveConnection(string $key, string $type): void
    {
        $this->connectionRepositoryDb->exec("INSERT INTO connections (config_key, name, type) VALUES ('{$key}', '{$key}', '{$type}')");
    }

    /** @return list<string> */
    private function missingKeys(): array
    {
        $keys = [];
        $rows = $this->connectionRepositoryDb->query('SELECT config_key FROM connections c WHERE ' . MissingConnectionSql::isMissing('c') . ' ORDER BY config_key');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $keys[] = Cast::toString($row['config_key']);
        }

        return $keys;
    }

    private function owedCount(): int
    {
        return Cast::toInt($this->connectionRepositoryDb->querySingle('SELECT COUNT(*) FROM connection_data_clears'));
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

    /** Has the tables take every save of the libraries, and keeps what each save handed them. */
    private function recordLibrarySaves(): void
    {
        $this->libraryRepository->method('syncFromConfig')->willReturnCallback(function (array $models): Result {
            $this->savedLibraries[] = array_values(array_filter($models, static fn(mixed $model): bool => $model instanceof Library));

            return Result::successWithArray([]);
        });
    }

    /**
     * Each path the last save handed the tables, with the media servers it names.
     *
     * @return array<string, list<string>>
     */
    private function writtenMediaServers(): array
    {
        $servers = [];
        foreach ($this->savedLibraries[array_key_last($this->savedLibraries) ?? 0] ?? [] as $library) {
            foreach ($library->paths as $path) {
                $servers[$path->path] = $path->mediaServers;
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

    private function service(): LibrariesAndConnectionsSave
    {
        return new LibrariesAndConnectionsSave(
            $this->config,
            $this->appSettingsRepository,
            $this->libraryRepository,
            $this->connectionRepository,
            $this->deletionCleaner,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            new ConfigNormalizer(),
            $this->connectionRegistry,
            $this->libraryRegistry,
            $this->versionedCache,
            new MountMapResolver($this->config, self::createStub(LoggerInterface::class)),
            $this->backgroundSupervisor,
            // Mocked: identity discovery is a best-effort HTTP probe fired after the save
            // has already committed, and no assertion here is about it.
            self::createStub(MediaServerIdentityRefresh::class),
            $this->eventRecorder ?? self::createStub(\App\Core\Events\EventRecorder::class),
            // Real, because verifyLibraryPath() is a measurement and a stub would make its
            // answer the test's own. The guard probes everything, so nothing here is skipped
            // for being slow.
            new \App\Core\Files\DirectoryWriteProbe(),
            ProbeGuardFactory::probesEverything(),
            $this->writePolicy ?? FixedWritePolicy::readAndWrite(),
            $this->owedScanMerges ?? self::createStub(ScanOwedMergeRepository::class),
            $this->appFolderPlaces ?? self::createStub(AppFolderPlaces::class),
            $this->publisher ?? new \Tests\Support\Realtime\RecordingMercurePublisher(),
            new LibrariesAndConnectionsCopy($this->config, new StoredLibrariesAndConnections($this->connectionRepositoryMain, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class)),
        );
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

}

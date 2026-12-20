<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\Config;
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
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\FilePlace;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Integration coverage for the live-file snapshot queries that replaced the
 * per-file fast-path DB round-trip.  These exercise the real SQL (LEFT JOIN to
 * media_items/media_titles, scope filtering, deleted_at guard) against an
 * in-memory-style temp SQLite DB.
 *
 * The snapshot reads live in {@see LiveFileSnapshotRepository}; the rows they
 * report are seeded through the sibling {@see MediaFileRepository} /
 * {@see MediaIdentityRepository}, all sharing the one {@see MainDatabase}
 * connection exactly as production wires them.
 */
final class LiveFileSnapshotRepositoryTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-07-04T10:00:00Z';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('repo-snapshot');
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testSnapshotReportsLinkedFileAsUnchangedWhenSizeMtimeMatch(): void
    {
        $this->insertLinkedFile('/lib/Show', '/lib/Show/ep.mkv', 100, 200);

        $snapshot = $this->createLiveFileSnapshotRepository()->getLiveFileSnapshot();

        self::assertTrue($snapshot->isUnchanged('/lib/Show/ep.mkv', 100, 200, '/lib/Show'));
        self::assertFalse($snapshot->isUnchanged('/lib/Show/ep.mkv', 100, 999, '/lib/Show'), 'mtime change → not a fast-path hit');
    }

    public function testSnapshotExcludesSoftDeletedRows(): void
    {
        $fileId = $this->insertLinkedFile('/lib/Show', '/lib/Show/gone.mkv', 10, 20);
        self::assertSucceeded($this->createMediaFileLifecycleRepository()->softDeleteFile($fileId, $this->now, 'missing'));

        $snapshot = $this->createLiveFileSnapshotRepository()->getLiveFileSnapshot();

        self::assertArrayNotHasKey('/lib/Show/gone.mkv', $snapshot->pathToIdMap());
        self::assertFalse($snapshot->isUnchanged('/lib/Show/gone.mkv', 10, 20, '/lib/Show'));
    }

    public function testNullMediaItemRowIsInMapButNeverUnchanged(): void
    {
        $fileId = $this->insertLinkedFile('/lib/Show', '/lib/Show/orphan.mkv', 30, 40);
        // Simulate a Tier-2 purge that nulled the identity link.
        $this->createDatabaseConnection()->exec("UPDATE media_files SET media_item_id = NULL WHERE id = {$fileId}");

        $snapshot = $this->createLiveFileSnapshotRepository()->getLiveFileSnapshot();

        self::assertSame($fileId, $snapshot->pathToIdMap()['/lib/Show/orphan.mkv'] ?? null, 'orphan must still be tracked for missing-file detection');
        self::assertFalse($snapshot->isUnchanged('/lib/Show/orphan.mkv', 30, 40, '/lib/Show'), 'a NULL-linked row is never a fast-path hit');
    }

    public function testScopeFilterRestrictsToDirectoryPrefix(): void
    {
        $this->insertLinkedFile('/lib/ShowA', '/lib/ShowA/ep.mkv', 1, 2);
        $this->insertLinkedFile('/lib/ShowB', '/lib/ShowB/ep.mkv', 3, 4);

        $snapshot = $this->createLiveFileSnapshotRepository()->getLiveFileSnapshotForScope(['/lib/ShowA'], []);

        self::assertSame(['/lib/ShowA/ep.mkv'], array_keys($snapshot->pathToIdMap()));
        self::assertTrue($snapshot->isUnchanged('/lib/ShowA/ep.mkv', 1, 2, '/lib/ShowA'));
    }

    /**
     * The half-open range replaced `replace(mf.file_path,'\','/') LIKE :d0`. A
     * function-wrapped column matched with LIKE, which no `file_path` index can
     * answer, so snapshotting one directory walked all 137k live rows (about 53 ms).
     * A sibling folder sharing a name prefix is the corner the range has to keep
     * out; `LIKE 'dir%'` would have swept it in.
     */
    public function testScopeStopsAtTheFolderBoundaryAndMatchesTheFolderItself(): void
    {
        $this->insertLinkedFile('/lib/Show', '/lib/Show/ep.mkv', 1, 2);
        $this->insertLinkedFile('/lib/Show', '/lib/Show/Season 01/ep.mkv', 5, 6);
        $this->insertLinkedFile('/lib/Show Extras', '/lib/Show Extras/bonus.mkv', 3, 4);

        $snapshot = $this->createLiveFileSnapshotRepository()->getLiveFileSnapshotForScope(['/lib/Show'], []);

        self::assertSame(
            ['/lib/Show/Season 01/ep.mkv', '/lib/Show/ep.mkv'],
            $this->sortedPaths($snapshot->pathToIdMap()),
        );
    }

    /**
     * The scope is chunked at {@see \App\Config\SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES}
     * because a scope is one OR-branch per entry and SQLite caps expression depth
     * at 1000. This read used to build the whole thing as one statement, so a
     * scope past that cap failed `prepare()` and the scan silently snapshotted
     * nothing. The failure mode round 2 found in the cleanup deletes, still
     * present here. A full library scan scopes itself by one directory per
     * distinct folder, which on a real library is tens of thousands.
     */
    public function testAScopeLargerThanSqlitesExpressionDepthCapStillResolves(): void
    {
        $directories = [];
        for ($i = 0; $i < 1200; $i++) {
            $directories[] = '/lib/Show' . $i;
        }
        // Two real rows, at opposite ends of the scope, so a chunking bug that
        // dropped either the first or the last chunk shows up.
        $this->insertLinkedFile('/lib/Show0', '/lib/Show0/ep.mkv', 1, 2);
        $this->insertLinkedFile('/lib/Show1199', '/lib/Show1199/ep.mkv', 3, 4);
        $this->insertLinkedFile('/lib/Unscoped', '/lib/Unscoped/ep.mkv', 5, 6);

        $snapshot = $this->createLiveFileSnapshotRepository()->getLiveFileSnapshotForScope($directories, []);

        self::assertSame(
            ['/lib/Show0/ep.mkv', '/lib/Show1199/ep.mkv'],
            $this->sortedPaths($snapshot->pathToIdMap()),
        );
    }

    /**
     * Chunks are OR-branches of one predicate, so a file under two nested scopes
     * comes back from more than one of them. The builder is path-keyed, which is
     * what collapses the repeat. Pinned here because the accumulate-across-chunks
     * shape is new.
     */
    public function testAFileCoveredByTwoNestedScopesIsReportedOnce(): void
    {
        $this->insertLinkedFile('/lib/Show', '/lib/Show/Season 01/ep.mkv', 1, 2);

        $snapshot = $this->createLiveFileSnapshotRepository()
            ->getLiveFileSnapshotForScope(['/lib/Show', '/lib/Show/Season 01'], []);

        self::assertSame(['/lib/Show/Season 01/ep.mkv'], $this->sortedPaths($snapshot->pathToIdMap()));
    }

    public function testLiveFileCountIncludesOnlyNonDeletedRows(): void
    {
        $this->insertLinkedFile('/lib/ShowA', '/lib/ShowA/ep.mkv', 1, 2);
        $deletedId = $this->insertLinkedFile('/lib/ShowB', '/lib/ShowB/gone.mkv', 3, 4);
        self::assertSucceeded($this->createMediaFileLifecycleRepository()->softDeleteFile($deletedId, $this->now, 'missing'));

        self::assertSame(1, $this->createLiveFileSnapshotRepository()->getLiveFileCount());
    }

    // Helpers

    /**
     * @param array<string, int> $pathToIdMap
     * @return list<string>
     */
    private function sortedPaths(array $pathToIdMap): array
    {
        $paths = array_keys($pathToIdMap);
        sort($paths);

        return $paths;
    }

    // Slice-planner probes

    // Real SQL against the real schema, because both queries are hand-written range reads
    // whose failure mode is silence: a probe that returns nothing reads exactly like a
    // directory with no children, and the planner would happily build slices covering less
    // than the scope.

    public function testCountUnderDirectoryCountsLiveDescendantsOnly(): void
    {
        // One title per file: the helper creates a title per call, and these queries read
        // media_files.file_path only, so the identity shape is irrelevant here.
        $this->insertLinkedFile('/lib/Show/t1', '/lib/Show/a.mkv', 1, 2);
        $this->insertLinkedFile('/lib/Show/t2', '/lib/Show/season/b.mkv', 3, 4);
        $goneId = $this->insertLinkedFile('/lib/Show/t3', '/lib/Show/gone.mkv', 5, 6);
        self::assertSucceeded($this->createMediaFileLifecycleRepository()->softDeleteFile($goneId, $this->now, 'missing'));
        // A sibling sharing the name prefix: the half-open range must keep it out, where a
        // LIKE 'dir%' scope would sweep it in and inflate every slice estimate.
        $this->insertLinkedFile('/lib/Show2/t4', '/lib/Show2/c.mkv', 7, 8);

        self::assertSame(2, $this->createLiveFileSnapshotRepository()->countLiveFilesUnderDirectory('/lib/Show'));
    }

    /**
     * The media files under a folder are its video and audio files in any case of extension,
     * which is what a media server counts, and not the NFO files and images beside them.
     */
    public function testCountMediaUnderDirectoryCountsLiveVideoAndAudioOnly(): void
    {
        $this->insertLinkedFile('/lib/Show/t1', '/lib/Show/a.mkv', 1, 2);
        $this->insertLinkedFile('/lib/Show/t2', '/lib/Show/b.FLAC', 3, 4, 'FLAC');
        $this->insertLinkedFile('/lib/Show/t1', '/lib/Show/a.nfo', 5, 6, 'nfo');
        $this->insertLinkedFile('/lib/Show/t1', '/lib/Show/a-thumb.jpg', 7, 8, 'jpg');
        $goneId = $this->insertLinkedFile('/lib/Show/t3', '/lib/Show/gone.mkv', 9, 10);
        self::assertSucceeded($this->createMediaFileLifecycleRepository()->softDeleteFile($goneId, $this->now, 'missing'));
        $this->insertLinkedFile('/lib/Show2/t4', '/lib/Show2/c.mkv', 11, 12);

        self::assertSame(2, $this->createLiveFileSnapshotRepository()->countLiveMediaFilesUnderDirectory('/lib/Show'));
    }

    public function testChildEntriesReturnsImmediateChildrenAndLooseFiles(): void
    {
        $this->insertLinkedFile('/lib/Show/t1', '/lib/Show/loose.mkv', 1, 2);
        $this->insertLinkedFile('/lib/Show/t2', '/lib/Show/s1/a.mkv', 3, 4);
        $this->insertLinkedFile('/lib/Show/t3', '/lib/Show/s1/b.mkv', 5, 6);
        $this->insertLinkedFile('/lib/Show/t4', '/lib/Show/s2/deep/c.mkv', 7, 8);
        $this->insertLinkedFile('/lib/Show2/t5', '/lib/Show2/c.mkv', 9, 10);

        $children = $this->createLiveFileSnapshotRepository()
            ->liveChildEntriesUnderDirectory('/lib/Show', 100);

        // One entry per child directory however many files it holds. The scan is "loose",
        // jumping each child's whole subtree rather than reading every row in the range.
        // '/lib/Show2' must not appear: it is a sibling, not a child.
        self::assertSame(['/lib/Show/s1', '/lib/Show/s2'], $children['directories']);
        self::assertSame(['/lib/Show/loose.mkv'], $children['files']);
        self::assertFalse($children['truncated']);
    }

    public function testChildEntriesIncludesALiveRowStoredAtTheDirectorysOwnPath(): void
    {
        // A directory scope matches its exact path too (PathScopeCondition), but the child
        // range starts below it. So this row is in the scope while being in no child
        // subtree. If the enumeration missed it, splitting the directory would leave it in
        // no slice's snapshot and it could never be marked missing.
        $this->insertLinkedFile('/lib/Show/t1', '/lib/Show', 1, 2);
        $this->insertLinkedFile('/lib/Show/t2', '/lib/Show/s1/a.mkv', 3, 4);

        $children = $this->createLiveFileSnapshotRepository()
            ->liveChildEntriesUnderDirectory('/lib/Show', 100);

        self::assertContains('/lib/Show', $children['files']);
        self::assertSame(['/lib/Show/s1'], $children['directories']);
    }

    public function testChildEntriesIgnoresSoftDeletedRows(): void
    {
        $this->insertLinkedFile('/lib/Show/t1', '/lib/Show/s1/a.mkv', 1, 2);
        $goneId = $this->insertLinkedFile('/lib/Show/t2', '/lib/Show/s2/b.mkv', 3, 4);
        self::assertSucceeded($this->createMediaFileLifecycleRepository()->softDeleteFile($goneId, $this->now, 'missing'));

        $children = $this->createLiveFileSnapshotRepository()
            ->liveChildEntriesUnderDirectory('/lib/Show', 100);

        self::assertSame(['/lib/Show/s1'], $children['directories']);
    }

    public function testChildEntriesReportsTruncationRatherThanAShortList(): void
    {
        // Past the cap the list is no longer the whole story, and a caller that split on it
        // would leave rows in no slice at all. Saying so is the difference between "keep this
        // directory whole" and a silent under-scan.
        $this->insertLinkedFile('/lib/Show/t1', '/lib/Show/one.mkv', 1, 2);
        $this->insertLinkedFile('/lib/Show/t2', '/lib/Show/two.mkv', 3, 4);

        $children = $this->createLiveFileSnapshotRepository()
            ->liveChildEntriesUnderDirectory('/lib/Show', 1);

        self::assertTrue($children['truncated']);
        self::assertSame([], $children['directories']);
    }

    public function testChildEntriesOfAnUnknownDirectoryIsEmptyButNotTruncated(): void
    {
        $children = $this->createLiveFileSnapshotRepository()
            ->liveChildEntriesUnderDirectory('/lib/Nothing', 100);

        self::assertSame([], $children['directories']);
        self::assertSame([], $children['files']);
        self::assertFalse($children['truncated'], 'an empty directory is a real answer, not a failed probe');
    }

    /**
     * A whole library going missing at once still reports every row it marked, and
     * still leaves the identity chain standing.
     *
     * `markMissingLivePathsDeleted()` chunks its paths at 500 and accumulates with `+=`;
     * `$updated = $this->db->changes()` (`:535` Assignment) reports the last chunk only,
     * which below 501 paths is indistinguishable. The count is what the scan reports as
     * "files removed", and this is the exact path AGENTS.md's durability invariant runs
     * through: the files go soft-deleted, the `media_item_id` link and every identity row
     * above it stay.
     */
    public function testMarkingMoreThanOneChunkOfMissingPathsCountsThemAllAndKeepsIdentity(): void
    {
        $identityRepo = $this->createMediaIdentityRepository();
        $titleId = self::assertSucceeded($identityRepo->createTitle(new TitleMetadata('/lib/Bulk', 'Bulk', null, null, null), $this->now));
        $lifecycleFileRepo = $this->createMediaFileLifecycleRepository();
        $paths = [];
        for ($i = 0; $i < 501; $i++) {
            $itemResult = self::assertSucceeded($identityRepo->lineOf(FilePlace::unidentified($titleId), $this->now));
            self::assertGreaterThan(0, $itemResult);
            $path = '/lib/Bulk/ep' . $i . '.mkv';
            self::assertSucceeded($lifecycleFileRepo->insertMediaFile($itemResult, $path, basename($path), 'mkv', 100 + $i, null, 200 + $i, $this->now));
            $paths[] = $path;
        }
        $db = $this->createDatabaseConnection();
        $itemsBefore = (int) $db->querySingle('SELECT COUNT(*) FROM media_items');
        $titlesBefore = (int) $db->querySingle('SELECT COUNT(*) FROM media_titles');
        self::assertSame(501, $itemsBefore);

        $updated = self::assertSucceeded($this->createLiveFileSnapshotRepository()->markMissingLivePathsDeleted($paths, $this->now));

        self::assertSame(501, $updated, 'Every chunk counts.');
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM media_files WHERE media_item_id IS NULL'), 'The item link survives the soft-delete.');
        self::assertSame($itemsBefore, (int) $db->querySingle('SELECT COUNT(*) FROM media_items'), 'No item is deleted by files going missing.');
        self::assertSame($titlesBefore, (int) $db->querySingle('SELECT COUNT(*) FROM media_titles'), 'No title is deleted by files going missing.');
    }

    /** A second pass over the same paths marks nothing: the UPDATE is scoped to live rows. */
    public function testMarkingPathsThatAreAlreadyDeletedReportsNothingUpdated(): void
    {
        $this->insertLinkedFile('/lib/Show', '/lib/Show/ep.mkv', 100, 200);
        $repository = $this->createLiveFileSnapshotRepository();

        self::assertSame(1, self::assertSucceeded($repository->markMissingLivePathsDeleted(['/lib/Show/ep.mkv'], $this->now)));
        self::assertSame(0, self::assertSucceeded($repository->markMissingLivePathsDeleted(['/lib/Show/ep.mkv'], $this->now)), 'An already-deleted row is not re-marked.');
        self::assertSame(0, self::assertSucceeded($repository->markMissingLivePathsDeleted([], $this->now)), 'An empty path list is a no-op.');
    }

    /**
     * An empty scope means the WHOLE library, and it takes both halves being empty.
     *
     * `if ($directories === [] && $files === [])` (`:90`) delegates to the unscoped
     * snapshot. Turning either operand around hands a caller that named only files. The
     * `--file` entry shape the scan uses for a single missing path. A snapshot of the
     * entire library instead of the one row it asked about.
     */
    public function testAScopeOfFilesAloneIsAScopeAndNotTheWholeLibrary(): void
    {
        $this->insertLinkedFile('/lib/Show', '/lib/Show/ep.mkv', 100, 200);
        $this->insertLinkedFile('/lib/Other', '/lib/Other/other.mkv', 300, 400);
        $repository = $this->createLiveFileSnapshotRepository();

        self::assertSame(
            ['/lib/Show/ep.mkv'],
            $this->sortedPaths($repository->getLiveFileSnapshotForScope([], ['/lib/Show/ep.mkv'])->pathToIdMap()),
            'A file-only scope is still a scope.',
        );
        self::assertSame(
            ['/lib/Show/ep.mkv'],
            $this->sortedPaths($repository->getLiveFileSnapshotForScope(['/lib/Show'], [])->pathToIdMap()),
            'A directory-only scope is still a scope.',
        );
        self::assertSame(
            ['/lib/Other/other.mkv', '/lib/Show/ep.mkv'],
            $this->sortedPaths($repository->getLiveFileSnapshotForScope([], [])->pathToIdMap()),
            'Only an empty scope on BOTH halves means the whole library.',
        );
    }

    private function insertLinkedFile(
        string $titlePath,
        string $filePath,
        int    $size,
        int    $mtime,
        string $extension = 'mkv',
    ): int {
        $identityRepo = $this->createMediaIdentityRepository();
        $existing = $identityRepo->findTitleByPath($titlePath)->getValue();
        $titleId = $existing !== null
            ? \App\Core\Utils\RowCast::int($existing['id'])
            : self::assertSucceeded($identityRepo->createTitle(new TitleMetadata($titlePath, basename($titlePath), null, null, null), $this->now));
        $itemResult = $identityRepo->lineOf(FilePlace::unidentified($titleId), $this->now);
        self::assertTrue($itemResult->isSuccess());
        $itemId = $itemResult->getValue();

        return self::assertSucceeded($this->createMediaFileLifecycleRepository()->insertMediaFile($itemId, $filePath, basename($filePath), $extension, $size, null, $mtime, $this->now));
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        $migrator = new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();
    }

    private function createMediaFileLifecycleRepository(): MediaFileLifecycleRepository
    {
        $mainDatabase = $this->mainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileLifecycleRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
            $this->createWriteTransaction($mainDatabase, $logger, $runnerFactory),
            new MediaFileRepository($mainDatabase, $logger, $runnerFactory),
        );
    }

    /**
     * Every commit bumps FIELD_POPULATION; a mock whose bump() always succeeds is
     * enough here (the bump behavior is pinned by MediaWriteTransactionTest).
     */
    private function createWriteTransaction(MainDatabase $db, LoggerInterface $logger, SqliteRunnerFactory $factory): MediaWriteTransaction
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        return new MediaWriteTransaction($db, $logger, $factory);
    }

    private function createMediaIdentityRepository(): MediaIdentityRepository
    {
        return new MediaIdentityRepository(
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function createLiveFileSnapshotRepository(): LiveFileSnapshotRepository
    {
        return new LiveFileSnapshotRepository(
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function createDatabaseConnection(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        return $this->mainDatabase;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\UnreadableScanPathRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record behind Settings → Status' unreadable-library-path row.
 *
 * Integration rather than unit because this class is a table that has
 * to exist in the ATTACHed `runtime` schema: a repository asserted against a mock proves
 * nothing about `CREATE TABLE IF NOT EXISTS "runtime"."scan_unreadable_paths"` having
 * actually run, and that DDL is the half a fresh install depends on.
 *
 * The behaviors under test are the two that decide whether the Status row tells the
 * truth: it clears itself when the fault is fixed, and a scan of one folder does not
 * speak for the libraries it never visited.
 */
final class UnreadableScanPathRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;
    private ?RuntimeDatabase $runtimeDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('unreadable-paths') . '/unreadable-paths';
        if (!mkdir($this->tempDir, 0777, true) && !is_dir($this->tempDir)) {
            self::fail('Could not create the temporary database directory.');
        }

        $this->runtimeDatabase = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        $attached = $this->runtimeDatabase->ensureAttached($this->mainDatabase()->getDb());
        self::assertTrue($attached->isSuccess(), 'runtime.db must attach: ' . $attached->getMessage());
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
        $this->runtimeDatabase = null;
    }

    public function testTheTableIsCreatedByTheRuntimeSchema(): void
    {
        $result = $this->repository()->listPaths();

        self::assertTrue($result->isSuccess(), 'reading the record must not fail on a fresh install');
        self::assertSame([], $result->getValue());
    }

    public function testAScanRecordsWhatItCouldNotOpen(): void
    {
        $repository = $this->repository();
        $this->record($repository, ['/mnt/tank/media'], ['/mnt/tank/media/Movies']);

        self::assertSame(['/mnt/tank/media/Movies'], array_keys($repository->listPaths()->getValue()));
    }

    /**
     * The behavior the whole design is for: `--group-add 3000`, scan again, and the
     * Status row is gone without anyone dismissing it. A record that only ever grew would
     * need an acknowledgment, which is how a status page starts lying in the other
     * direction.
     */
    public function testTheNextSuccessfulScanClearsThePath(): void
    {
        $repository = $this->repository();
        $this->record($repository, ['/mnt/tank/media'], ['/mnt/tank/media/Movies']);
        $this->record($repository, ['/mnt/tank/media'], []);

        self::assertSame([], $repository->listPaths()->getValue());
    }

    /**
     * A path-scoped scan speaks only for its own scope. The watcher enqueues one of
     * these for a single touched folder every time a file lands
     * ({@see \App\Library\Watch\WatchDuty}), and such a run has no opinion at all
     * about the share it did not visit. Clearing it would make the warning flicker off
     * on the first unrelated file copy.
     */
    public function testAScanOfOneLibraryLeavesAnotherLibrarysRecordAlone(): void
    {
        $repository = $this->repository();
        $this->record(
            $repository,
            ['/mnt/tank/movies', '/mnt/tank/music'],
            ['/mnt/tank/movies/Locked', '/mnt/tank/music/Locked'],
        );

        // A later run that walked only the movies root.
        $this->record($repository, ['/mnt/tank/movies'], []);

        self::assertSame(['/mnt/tank/music/Locked'], array_keys($repository->listPaths()->getValue()));
    }

    /** A run that walked nothing learned nothing, and must not clear what it did not re-test. */
    public function testARunWithNoWalkedScopeChangesNothing(): void
    {
        $repository = $this->repository();
        $this->record($repository, ['/mnt/tank/media'], ['/mnt/tank/media/Movies']);
        $this->record($repository, [], []);

        self::assertSame(['/mnt/tank/media/Movies'], array_keys($repository->listPaths()->getValue()));
    }

    /**
     * The same fault continuing is not a new fault: `first_seen_at` survives, so a row can
     * say how long this has been true rather than only that it is.
     */
    public function testAPathStillUnreadableKeepsItsFirstSeenAt(): void
    {
        $repository = $this->repository();
        $this->record($repository, ['/mnt/tank/media'], ['/mnt/tank/media/Movies']);
        $first = $repository->listPaths()->getValue()['/mnt/tank/media/Movies'];

        $this->record($repository, ['/mnt/tank/media'], ['/mnt/tank/media/Movies']);

        self::assertSame($first, $repository->listPaths()->getValue()['/mnt/tank/media/Movies']);
    }

    /**
     * The shape itself: the library ROOT is the thing that cannot be opened, so the
     * unreadable path and the walked root are the same string. A scope test that only
     * matched strict descendants would drop the one case this exists for.
     */
    public function testAnUnreadableRootIsWithinItsOwnScope(): void
    {
        $repository = $this->repository();
        $this->record($repository, ['/mnt/tank/media'], ['/mnt/tank/media']);
        self::assertSame(['/mnt/tank/media'], array_keys($repository->listPaths()->getValue()));

        $this->record($repository, ['/mnt/tank/media'], []);
        self::assertSame([], $repository->listPaths()->getValue());
    }

    /** Windows spellings are stored in the one convention everything else compares in. */
    public function testPathsAreStoredNormalized(): void
    {
        $repository = $this->repository();
        $this->record($repository, ['Z:\\Videos'], ['Z:\\Videos\\Anime\\']);

        self::assertSame(['Z:/Videos/Anime'], array_keys($repository->listPaths()->getValue()));
    }

    /**
     * A run with no walked scope stores nothing either, not just "deletes nothing".
     *
     * The early return's own comment is "it has learned nothing about readability", and
     * removing the `return` (`:95` ReturnRemoval) still deletes nothing, because a run
     * with no roots is within nobody's scope. What it does instead is UPSERT the
     * unreadable list it was handed, so a rootless run starts writing records, which
     * `testARunWithNoWalkedScopeChangesNothing` cannot see, because it hands the run an
     * empty list.
     */
    public function testARunWithNoWalkedScopeRecordsNothingEitherWhenItWasHandedPaths(): void
    {
        $repository = $this->repository();

        $this->record($repository, [], ['/mnt/tank/media/Movies']);

        self::assertSame([], $repository->listPaths()->getValue(), 'No walked scope means no record, in either direction.');
    }

    /**
     * A sibling directory that merely shares a name prefix is outside the scope.
     *
     * `str_starts_with($path, rtrim($root, '/'). '/')` is a half-open range: dropping
     * the `. '/'` (`:201` ConcatOperandRemoval) makes `/mnt/tank/media-extra` a
     * descendant of `/mnt/tank/media`, so a scan of one share silently clears the
     * warning belonging to another one next to it.
     */
    public function testASiblingSharingANamePrefixIsNotWithinTheScope(): void
    {
        $repository = $this->repository();
        $this->record($repository, ['/mnt/tank/media-extra'], ['/mnt/tank/media-extra/Locked']);

        // A clean scan of the neighboring share must leave that record alone.
        $this->record($repository, ['/mnt/tank/media'], []);

        self::assertSame(['/mnt/tank/media-extra/Locked'], array_keys($repository->listPaths()->getValue()));
    }

    /**
     * The stored list is capped, and the cap is applied to what is STORED.
     *
     * A scan of a share whose every directory is unreadable reports thousands of paths;
     * the record exists to explain a Status row, not to mirror the filesystem. Removing
     * the `array_slice` (`:102` UnwrapArraySlice) turns one bad mount into an unbounded
     * table, and nothing held it because no fixture had more than a handful.
     */
    public function testTheStoredListIsCappedAtFiftyPaths(): void
    {
        $repository = $this->repository();
        $unreadable = [];
        for ($i = 0; $i < 60; $i++) {
            $unreadable[] = sprintf('/mnt/tank/media/Dir %02d', $i);
        }

        $this->record($repository, ['/mnt/tank/media'], $unreadable);

        $stored = array_keys($repository->listPaths()->getValue());
        self::assertCount(50, $stored, 'The cap is 50 stored paths.');
        self::assertContains('/mnt/tank/media/Dir 00', $stored, 'The cap keeps the FIRST paths reported.');
        self::assertNotContains('/mnt/tank/media/Dir 59', $stored);
    }

    /**
     * Every write goes through here: the Result carries the only signal a failed write
     * gives, and a test that dropped it would assert against a table nothing reached.
     *
     * @param list<string> $scopeRoots
     * @param list<string> $unreadable
     */
    private function record(UnreadableScanPathRepository $repository, array $scopeRoots, array $unreadable): void
    {
        $result = $repository->recordScanResult($scopeRoots, $unreadable);
        self::assertTrue($result->isSuccess(), 'recording the scan result failed: ' . $result->getMessage());
    }

    /** A refused clear preserves the warning until a readable scan can store its verdict. */
    public function testARefusedClearCanBeRetriedWhenThePathIsReadable(): void
    {
        $repository = $this->repository();
        $this->record($repository, ['/media'], ['/media/Locked']);
        $db = $this->mainDatabase()->getDb();
        $db->exec("CREATE TRIGGER runtime.refuse_path_clear BEFORE DELETE ON scan_unreadable_paths BEGIN SELECT RAISE(FAIL, 'clear refused'); END");

        $failed = $repository->recordScanResult(['/media'], []);
        self::assertSame([true, 'Failed to clear an unreadable scan path.', ['/media/Locked']], [
            $failed->isDatabaseFailure(), $failed->getMessage(), array_keys($repository->listPaths()->getValue()),
        ]);

        $db->exec('DROP TRIGGER runtime.refuse_path_clear');
        $this->record($repository, ['/media'], []);

        self::assertSame([], $repository->listPaths()->getValue());
    }

    private function repository(): UnreadableScanPathRepository
    {
        return new UnreadableScanPathRepository(
            $this->mainDatabase(),
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
        );
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        $this->mainDatabase = new MainDatabase(
            new \App\Core\Utils\SystemMonotonicClock(),
            $config,
            self::createStub(LoggerInterface::class),
        );

        return $this->mainDatabase;
    }
}

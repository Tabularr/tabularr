<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DirectoryTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplFileInfo;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The shared filesystem primitives, and the two properties that are easy to get wrong.
 *
 *  1. Empty-parent pruning climbs, and stops. It has to remove the folder chain a
 *     trash backup lived in, and it must never remove the trash root or anything that
 *     still holds a file.
 *  2. A walk survives what it is walking changing underneath it. The trash is written
 *     by Sonarr and Radarr while this app measures it, so an entry can vanish between
 *     being listed and being stat'ed. `SplFileInfo::getSize()` throws for that. It does
 *     not return false. So `@` does nothing and the pass has to catch.
 */
final class DirectoryToolsTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private string $root = '';
    private DirectoryTools $tools;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = $this->createTemporaryDirectory('dirtools');
        $this->tools = new DirectoryTools(self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    public function testMeasureCountsEveryFileBeneathTheDirectory(): void
    {
        $this->makeFile('a/b/one.txt', '12345');
        $this->makeFile('a/two.txt', '123');

        $stats = $this->tools->measure($this->root);

        self::assertSame(8, $stats['bytes']);
        self::assertSame(2, $stats['files']);
        self::assertTrue($stats['complete']);
    }

    /** A directory that is not there is 0/0/complete, not a failure. */
    public function testMeasureOfAMissingDirectoryIsEmptyAndComplete(): void
    {
        $stats = $this->tools->measure($this->root . '/nope');

        self::assertSame(['bytes' => 0, 'files' => 0, 'complete' => true], $stats);
    }

    public function testPruneEmptyParentsClimbsToButNeverRemovesTheStopDirectory(): void
    {
        $file = $this->makeFile('SubCleaner/Show (2020)/Season 01/a.ORIGINAL.srt', 'x');
        unlink($file);

        $removed = $this->tools->pruneEmptyParents($file, $this->root);

        self::assertSame(3, $removed);
        self::assertDirectoryDoesNotExist($this->root . '/SubCleaner');
        self::assertDirectoryExists($this->root, 'The stop directory is structure, never garbage.');
    }

    public function testPruneEmptyParentsStopsAtTheFirstFolderThatStillHoldsSomething(): void
    {
        $file = $this->makeFile('SubCleaner/Show (2020)/Season 01/a.ORIGINAL.srt', 'x');
        $this->makeFile('SubCleaner/Show (2020)/keep-me.srt', 'x');
        unlink($file);

        $removed = $this->tools->pruneEmptyParents($file, $this->root);

        self::assertSame(1, $removed, 'Only the season folder was empty.');
        self::assertDirectoryDoesNotExist($this->root . '/SubCleaner/Show (2020)/Season 01');
        self::assertDirectoryExists($this->root . '/SubCleaner/Show (2020)');
    }

    /** A path outside the stop directory is refused outright rather than climbed. */
    public function testPruneEmptyParentsRefusesAPathOutsideTheStopDirectory(): void
    {
        $outside = dirname($this->root) . '/dirtools-outside-' . bin2hex(random_bytes(4));
        mkdir($outside, 0777, true);

        $removed = $this->tools->pruneEmptyParents($outside . '/whatever.txt', $this->root);

        self::assertSame(0, $removed);
        self::assertDirectoryExists($outside);

        @rmdir($outside);
    }

    /** An empty stop directory would make every path "inside" it. Refuse instead. */
    public function testPruneEmptyParentsDoesNothingWithoutAStopDirectory(): void
    {
        $file = $this->makeFile('a/b.txt', 'x');
        unlink($file);

        self::assertSame(0, $this->tools->pruneEmptyParents($file, ''));
        self::assertDirectoryExists($this->root . '/a');
    }

    /**
     * The premise behind the per-entry `catch (RuntimeException)` in measure() and
     * newestMtime(), pinned here because it is the opposite of what the code used to
     * assume.
     *
     * A vanished entry makes `SplFileInfo::getSize()` throw; it does not return false.
     * `@` suppresses diagnostics, not exceptions, so the old `@$entry->getSize()` with a
     * `!== false` test was a dead branch wrapped around an uncaught throw. And one file
     * disappearing mid-walk aborted the whole measurement. The trash is written by Sonarr
     * and Radarr while this app measures it, so that is a real Tuesday, not a rare race.
     *
     * The mid-walk timing itself is not reproducible from a unit test (nothing can run
     * between the iterator listing an entry and this stat'ing it), which is exactly why
     * the behavior it depends on is asserted directly.
     */
    public function testAVanishedEntryThrowsRatherThanReturningFalse(): void
    {
        $path = $this->makeFile('doomed.txt', '12345');
        $info = new SplFileInfo($path);
        self::assertSame(5, $info->getSize());

        unlink($path);

        $this->expectException(RuntimeException::class);
        $info->getSize();
    }

    /** And a tree that lost a file between two passes still measures the rest correctly. */
    public function testMeasureCountsWhatRemainsAfterAFileIsRemoved(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $this->makeFile('bulk/file' . $i . '.txt', '1234567890');
        }
        self::assertSame(400, $this->tools->measure($this->root)['bytes']);

        unlink($this->root . '/bulk/file0.txt');
        $after = $this->tools->measure($this->root);

        self::assertSame(390, $after['bytes']);
        self::assertSame(39, $after['files']);
        self::assertTrue($after['complete']);
    }

    public function testNewestMtimeAnswersTheDeepestEntryNotTheTopDirectory(): void
    {
        $deep = $this->makeFile('a/b/c/new.txt', 'x');
        touch($this->root . '/a', time() - 86400);
        touch($deep, time() - 60);

        $newest = $this->tools->newestMtime($this->root . '/a');

        self::assertNotNull($newest);
        self::assertGreaterThan(time() - 120, $newest);
    }

    public function testDeleteTreeRemovesEverythingAndReportsTheFileCount(): void
    {
        $this->makeFile('gone/a.txt', 'x');
        $this->makeFile('gone/deep/b.txt', 'x');

        $result = $this->tools->deleteTree($this->root . '/gone');

        self::assertSame(2, $result['files']);
        self::assertTrue($result['removed']);
        self::assertDirectoryDoesNotExist($this->root . '/gone');
    }

    /**
     * The entry budget, and the `complete: false` answer that exists to report it. Neither
     * had ever run: production's budget is two million entries, so the branch was reachable
     * only from a tree nobody can build in a test. The count is of ENTRIES WALKED, not of
     * files found, and the comparison is strict. A tree that exactly fills the budget is
     * complete.
     */
    public function testTheEntryBudgetStopsTheWalkAndSaysSoWithoutLosingWhatItCounted(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->makeFile('bulk/file' . $i . '.txt', 'x');
        }

        $bounded = new DirectoryTools(self::createStub(LoggerInterface::class), 3);
        $stats = $bounded->measure($this->root);

        self::assertFalse($stats['complete'], 'the walk ran out of budget and must say so');
        self::assertSame(3, $stats['files'], 'what was measured before the budget ran out is still reported');
        self::assertSame(3, $stats['bytes']);

        // Exactly at the budget: five entries, budget five, nothing dropped.
        $exact = new DirectoryTools(self::createStub(LoggerInterface::class), 5);
        self::assertSame(['bytes' => 5, 'files' => 5, 'complete' => true], $exact->measure($this->root));
    }

    /**
     * An empty directory contributes nothing and interrupts nothing. The trash is full of
     * them once a title's last backup expires, and measured 2026-09-02 on a Windows host a
     * `LEAVES_ONLY` walk does not yield one at all. It descends into it and comes back
     * with nothing. So the count is of files and the empty folder is simply absent.
     */
    public function testAnEmptyDirectoryContributesNothingToAMeasurement(): void
    {
        mkdir($this->root . '/0_empty', 0777, true);
        $this->makeFile('sub/one.txt', '12345');
        $this->makeFile('sub/two.txt', '123');

        $stats = $this->tools->measure($this->root);

        self::assertSame(2, $stats['files']);
        self::assertSame(8, $stats['bytes']);
        self::assertTrue($stats['complete']);
    }

    /** Deleting what is already gone is the outcome the caller wanted, not a failure. */
    /** A folder that is a link leads somewhere this delete was never asked about. */
    #[DataProvider('directoryLinkKinds')]
    public function testDeleteTreeNeverFollowsALinkedFolder(string $kind): void
    {
        $elsewhere = $this->createTemporaryDirectory('dirtools-elsewhere');
        file_put_contents($elsewhere . '/keep.txt', 'not ours');
        $this->createDirectoryLink($kind, $elsewhere, $this->root . '/linked');

        $result = $this->tools->deleteTree($this->root . '/linked');

        self::assertSame(['files' => 0, 'removed' => false], $result);
        self::assertFileExists($elsewhere . '/keep.txt');
    }

    /** An empty folder a link leads to is a person's link, and the climb stops at it. */
    #[DataProvider('directoryLinkKinds')]
    public function testPruneEmptyParentsStopsAtALinkedFolder(string $kind): void
    {
        $elsewhere = $this->createTemporaryDirectory('dirtools-empty-target');
        mkdir($this->root . '/Task');
        $this->createDirectoryLink($kind, $elsewhere, $this->root . '/Task/Linked');

        $removed = $this->tools->pruneEmptyParents($this->root . '/Task/Linked/gone.srt', $this->root);

        self::assertSame(0, $removed);
        clearstatcache();
        self::assertTrue(is_dir($this->root . '/Task/Linked') || is_link($this->root . '/Task/Linked'), 'the link stays');
    }

    public function testDeleteTreeOfAMissingDirectoryReportsSuccess(): void
    {
        self::assertSame(
            ['files' => 0, 'removed' => true],
            $this->tools->deleteTree($this->root . '/never-existed'),
        );
    }

    /**
     * `newestMtime()` answers about a DIRECTORY. Handed a file it says nothing, rather than
     * reporting that file's own mtime as if it were a tree's. The sweepers read this to
     * decide whether a session folder is abandoned.
     */
    public function testNewestMtimeOfSomethingThatIsNotADirectoryIsNull(): void
    {
        $file = $this->makeFile('a-file.txt', 'x');

        self::assertNull($this->tools->newestMtime($file));
        self::assertNull($this->tools->newestMtime($this->root . '/missing'));
        self::assertNull($this->tools->newestMtime(''));
    }

    /** With nothing inside it, a directory's answer is its own mtime. */
    public function testNewestMtimeOfAnEmptyDirectoryIsItsOwnMtime(): void
    {
        $empty = $this->root . '/empty';
        mkdir($empty, 0777, true);
        touch($empty, time() - 5000);

        self::assertSame(filemtime($empty), $this->tools->newestMtime($empty));
    }

    /**
     * The newest entry wins wherever it sits in the walk. Nothing asserted that the
     * comparison was a comparison at all: with a single deep file, "the newest" and "the
     * last one seen" are the same entry.
     */
    public function testNewestMtimeIsTheMaximumNotTheLastEntrySeen(): void
    {
        $now = time();
        touch($this->makeFile('tree/a.txt', 'x'), $now - 4000);
        touch($this->makeFile('tree/b.txt', 'x'), $now - 1000); // the newest, in the middle
        touch($this->makeFile('tree/c.txt', 'x'), $now - 3000);
        touch($this->root . '/tree', $now - 5000);

        self::assertSame($now - 1000, $this->tools->newestMtime($this->root . '/tree'));
    }

    /**
     * The walk never leaves the directory it was given, and never counts a directory
     * between the root and a file. Both are one step away by accident: including the dot
     * entries pulls in the PARENT's mtime, and walking children-first yields the
     * intermediate directories themselves. Either of which makes an actively-written
     * neighbor look like activity inside this tree.
     */
    public function testNewestMtimeLooksAtFilesInsideTheTreeAndNothingElse(): void
    {
        $now = time();
        $file = $this->makeFile('outer/inner/deep.txt', 'x');

        touch($file, $now - 100);
        touch($this->root . '/outer/inner', $now + 10_000);  // an intermediate directory
        touch($this->root . '/outer', $now - 200);
        touch($this->root, $now + 20_000);                   // the parent, i.e. '..'

        self::assertSame($now - 100, $this->tools->newestMtime($this->root . '/outer'));
    }

    /**
     * A sibling whose name merely starts with the stop directory's is outside it. The
     * prefix test compares on a separator boundary for exactly this reason: `{trash}/Task`
     * must not make `{trash}/Task2` its child and prune a live task's folders.
     */
    public function testPruneEmptyParentsRefusesASiblingThatMerelySharesThePrefix(): void
    {
        mkdir($this->root . '/Task', 0777, true);
        mkdir($this->root . '/Task2/Title', 0777, true);

        $removed = $this->tools->pruneEmptyParents($this->root . '/Task2/Title/gone.srt', $this->root . '/Task');

        self::assertSame(0, $removed);
        self::assertDirectoryExists($this->root . '/Task2/Title');
    }

    private function makeFile(string $relative, string $contents): string
    {
        $path = $this->root . '/' . $relative;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, $contents);

        return $path;
    }
}

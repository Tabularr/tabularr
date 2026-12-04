<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Library\Watch\ChildProcessWatchScopeCounter;
use App\Library\Watch\InProcessWatchScopeCounter;
use App\Library\Watch\WatchScopeCount;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Both counters count every directory once, roots included, without following a symlinked
 * directory below a root, and stop at the cap. A root that is itself a link is counted
 * through the link. The child counter also stops when its child goes quiet or
 * its budget runs out, and a stopped count is a lower bound.
 *
 * A held walk is a stand-in `find` that prints some directories and then sleeps, because a
 * test cannot hold a real mount. The child half runs on Linux.
 */
final class WatchScopeCounterTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    public function testTheInProcessCounterCountsEveryDirectoryOnce(): void
    {
        $root = $this->tree();

        self::assertEquals(new WatchScopeCount(5, true), (new InProcessWatchScopeCounter())->count([$root], 100));
        self::assertEquals(new WatchScopeCount(3, false), (new InProcessWatchScopeCounter())->count([$root], 3));
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testTheChildCounterAgreesWithTheInProcessOne(): void
    {
        $root = $this->tree();
        symlink($root . '/a', $root . '/link-to-a');
        $other = $this->createTemporaryDirectory('scope-other');

        self::assertEquals(
            (new InProcessWatchScopeCounter())->count([$root, $other], 100),
            (new ChildProcessWatchScopeCounter())->count([$root, $other], 100),
        );
        self::assertEquals(new WatchScopeCount(6, true), (new ChildProcessWatchScopeCounter())->count([$root, $other], 100));
        self::assertEquals(new WatchScopeCount(3, false), (new ChildProcessWatchScopeCounter())->count([$root, $other], 3));
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAChildThatGoesQuietStopsTheCountAsALowerBound(): void
    {
        $find = $this->standInFind('printf "a\0b\0c\0"; sleep 30');
        $startedAt = hrtime(true);

        $count = (new ChildProcessWatchScopeCounter($find, 0.3, 20.0))->count(['/media/silent'], 100);

        self::assertEquals(new WatchScopeCount(3, false), $count);
        self::assertSame('≥3', $count->label());
        self::assertLessThan(3.0, (hrtime(true) - $startedAt) / 1e9);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testTheBudgetStopsACountThatKeepsGoing(): void
    {
        $find = $this->standInFind('while true; do printf "d\0"; sleep 0.05; done');
        $startedAt = hrtime(true);

        $count = (new ChildProcessWatchScopeCounter($find, 5.0, 0.5))->count(['/media/large'], 1_000_000);

        self::assertFalse($count->complete);
        self::assertGreaterThan(0, $count->directories);
        self::assertLessThan(3.0, (hrtime(true) - $startedAt) / 1e9);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAFindThatCannotStartCountsNothing(): void
    {
        self::assertEquals(new WatchScopeCount(0, false), (new ChildProcessWatchScopeCounter('/nonexistent/find'))->count(['/media'], 10));
    }

    public function testNoPathsCountNothing(): void
    {
        self::assertEquals(new WatchScopeCount(0, true), (new ChildProcessWatchScopeCounter('/nonexistent/find'))->count([], 10));
        self::assertSame('~0', (new WatchScopeCount(0, true))->label());
    }

    /** A linked folder handed over as a root is counted through the link, as the backend watches it. */
    public function testTheInProcessCounterCountsALinkRootThroughTheLink(): void
    {
        $root = $this->tree();
        $link = $this->createTemporaryDirectory('scope-library') . '/Linked';
        $this->createDirectoryLink('symlink', $root, $link);

        self::assertEquals(new WatchScopeCount(5, true), (new InProcessWatchScopeCounter())->count([$link], 100));
    }

    /** `find` follows a root that is a link and still no link below a root. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testTheChildCounterCountsALinkRootThroughTheLink(): void
    {
        $root = $this->tree();
        $library = $this->createTemporaryDirectory('scope-library');
        symlink($root, $library . '/Linked');

        self::assertEquals(new WatchScopeCount(1, true), (new ChildProcessWatchScopeCounter())->count([$library], 100));
        self::assertEquals(new WatchScopeCount(6, true), (new ChildProcessWatchScopeCounter())->count([$library, $library . '/Linked'], 100));
    }

    /** A root holding a, a/deep, b and c: five directories with the root. */
    private function tree(): string
    {
        $root = $this->createTemporaryDirectory('scope');
        mkdir($root . '/a/deep', 0777, true);
        mkdir($root . '/b');
        mkdir($root . '/c');
        file_put_contents($root . '/a/file.mkv', 'x');

        return $root;
    }

    /** An executable that stands in for `find` and runs `$body` whatever it is given. */
    private function standInFind(string $body): string
    {
        $path = $this->createTemporaryDirectory('scope-find') . '/find';
        file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0755);

        return $path;
    }
}

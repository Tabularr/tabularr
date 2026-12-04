<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Database\NaturalCollation;
use App\Web\Services\TreeExpansionPlan;
use PHPUnit\Framework\TestCase;

/**
 * Expand All's plan opens a folder's tree top down while its rows fit. It is the same as
 * opening the folders one at a time in the order the tree shows them until the next one's
 * rows do not fit, which the random trees below check against.
 */
final class TreeExpansionPlanTest extends TestCase
{
    public function testEverythingOpensWhenItFits(): void
    {
        $plan = new TreeExpansionPlan('/lib', 1, [
            ['directory' => '/lib/Show/Season 01', 'count' => 2],
            ['directory' => '/lib/Show/Season 02', 'count' => 1],
            ['directory' => '/lib/Show', 'count' => 1],
            ['directory' => '/lib/Movie', 'count' => 1],
        ], false, 100);

        self::assertFalse($plan->stopped());
        // The library: Show, Movie, its file. Show: two seasons and a file. Three episodes, one movie.
        self::assertSame(10, $plan->totalRows());
        self::assertSame(10, $plan->plannedRows());
        self::assertSame(['/lib', '/lib/Show', '/lib/Show/Season 01', '/lib/Show/Season 02', '/lib/Movie'], $plan->openFolders());
        self::assertSame(['/lib', '/lib/Show', '/lib/Show/Season 01', '/lib/Show/Season 02', '/lib/Movie'], $plan->foldersWithFiles());
        self::assertSame(6, $plan->plannedFiles());
    }

    public function testTheLayoutListsEachFoldersFoldersBeforeItsFiles(): void
    {
        $plan = new TreeExpansionPlan('/lib', 1, [
            ['directory' => '/lib/Show/Season 01', 'count' => 2],
            ['directory' => '/lib/Show', 'count' => 1],
        ], false, 100);

        self::assertSame([
            ['kind' => 'folder', 'path' => '/lib/Show', 'name' => 'Show', 'parent' => '/lib', 'level' => 1, 'open' => true],
            ['kind' => 'folder', 'path' => '/lib/Show/Season 01', 'name' => 'Season 01', 'parent' => '/lib/Show', 'level' => 2, 'open' => true],
            ['kind' => 'files', 'path' => '/lib/Show/Season 01', 'level' => 3],
            ['kind' => 'files', 'path' => '/lib/Show', 'level' => 2],
            ['kind' => 'files', 'path' => '/lib', 'level' => 1],
        ], $plan->layout());
    }

    public function testAFolderThatHoldsOnlyFoldersComesFromThePathsBelowIt(): void
    {
        $plan = new TreeExpansionPlan('/lib', 0, [['directory' => '/lib/A/B/C', 'count' => 1]], false, 100);

        self::assertSame(['/lib', '/lib/A', '/lib/A/B', '/lib/A/B/C'], $plan->openFolders());
        self::assertSame(['/lib/A/B/C'], $plan->foldersWithFiles());
        self::assertSame(4, $plan->totalRows());
    }

    public function testFoldersKeepTheStructuresOrderOrTakeTheNaturalOne(): void
    {
        $structure = [
            ['directory' => '/lib/Season 1', 'count' => 1],
            ['directory' => '/lib/Season 10', 'count' => 1],
            ['directory' => '/lib/Season 2', 'count' => 1],
        ];
        $names = static fn(TreeExpansionPlan $plan): array => array_column(array_filter($plan->layout(), static fn(array $entry): bool => $entry['kind'] === 'folder'), 'name');

        self::assertSame(['Season 1', 'Season 10', 'Season 2'], $names(new TreeExpansionPlan('/lib', 0, $structure, false, 100)));
        self::assertSame(['Season 1', 'Season 2', 'Season 10'], $names(new TreeExpansionPlan('/lib', 0, $structure, true, 100)));
    }

    public function testRowsOutsideTheFolderAndTheFolderItselfAreIgnored(): void
    {
        $plan = new TreeExpansionPlan('/lib', 0, [
            ['directory' => '/library/Other', 'count' => 5],
            ['directory' => '/lib/', 'count' => 5],
            ['directory' => '/lib/A', 'count' => 1],
        ], false, 100);

        self::assertSame(['/lib', '/lib/A'], $plan->openFolders());
        self::assertSame(2, $plan->totalRows());
    }

    public function testTheFolderItselfOpensWhateverItsRowsAndNothingElseDoes(): void
    {
        $plan = new TreeExpansionPlan('/lib', 50, [['directory' => '/lib/A', 'count' => 1]], false, 10);

        self::assertTrue($plan->stopped());
        self::assertSame(['/lib'], $plan->openFolders());
        self::assertSame(51, $plan->plannedRows());
    }

    public function testTheFirstFolderThatDoesNotFitOpensAsFarAsItFitsAndNothingAfterIt(): void
    {
        $plan = new TreeExpansionPlan('/lib', 0, [
            ['directory' => '/lib/A', 'count' => 2],
            ['directory' => '/lib/B/x', 'count' => 5],
            ['directory' => '/lib/B', 'count' => 1],
            ['directory' => '/lib/C', 'count' => 1],
        ], false, 8);

        // The library's 3 rows leave 5. A's 2 fit and leave 3. B's 8 do not fit, its own 2 do,
        // and leave 1, where x's 5 do not fit. C, which would fit, stays closed.
        self::assertTrue($plan->stopped());
        self::assertSame(['/lib', '/lib/A', '/lib/B'], $plan->openFolders());
        self::assertSame(7, $plan->plannedRows());
        self::assertFalse($plan->isOpen('/lib/C'));
    }

    public function testRandomTreesOpenAsFoldersOpenedOneAtATimeInTheTreesOrder(): void
    {
        mt_srand(20261126);
        for ($round = 0; $round < 400; $round++) {
            [$structure, $rootFiles] = self::randomTree();
            $room = mt_rand(0, 60);
            $naturalSort = mt_rand(0, 1) === 1;
            $plan = new TreeExpansionPlan('/r', $rootFiles, $structure, $naturalSort, $room);

            [$order, $listing, $total] = self::reference('/r', $rootFiles, $structure, $naturalSort);
            $open = [];
            $used = 0;
            foreach ($order as $index => $folder) {
                if ($index > 0 && $used + $listing[$folder] > $room) {
                    break;
                }
                $used += $listing[$folder];
                $open[] = $folder;
            }

            $message = 'round ' . $round . ' room ' . $room . ' ' . json_encode($structure);
            self::assertSame($open, $plan->openFolders(), $message);
            self::assertSame(count($open) < count($order), $plan->stopped(), $message);
            self::assertSame($used, $plan->plannedRows(), $message);
            self::assertSame($total, $plan->totalRows(), $message);
        }
    }

    public function testThePartsCutTheLayoutWhereThePartRowsWouldBePassed(): void
    {
        $plan = new TreeExpansionPlan('/lib', 0, [
            ['directory' => '/lib/A', 'count' => 3000],
            ['directory' => '/lib/B', 'count' => 3000],
            ['directory' => '/lib/C', 'count' => 1000],
        ], false, 50000);

        // A's folder row and 3,000 files and B's folder row are 3,002 rows, and B's 3,000 files
        // would pass 5,000, so the second part starts with them.
        $parts = $plan->parts();
        self::assertSame([
            [['folder', '/lib/A'], ['files', '/lib/A'], ['folder', '/lib/B']],
            [['files', '/lib/B'], ['folder', '/lib/C'], ['files', '/lib/C']],
        ], array_map(static fn(array $part): array => array_map(static fn(array $entry): array => [$entry['kind'], $entry['path']], $part), $parts));
        self::assertSame([3002, 4001], array_map(fn(array $part): int => self::rowsOf($plan, $part), $parts));
        self::assertFalse($plan->stopped());
    }

    public function testAPlanThatShowsNothingHasOneEmptyPart(): void
    {
        self::assertSame([[]], (new TreeExpansionPlan('/lib', 0, [], false, 5000))->parts());
    }

    public function testAFolderWithMoreFilesOfItsOwnThanOnePartHoldsNeverOpens(): void
    {
        $structure = [
            ['directory' => '/lib/A', 'count' => 10],
            ['directory' => '/lib/Big/Disc 1', 'count' => TreeExpansionPlan::PART_ROWS + 1],
            ['directory' => '/lib/Big', 'count' => 2],
            ['directory' => '/lib/C', 'count' => 1],
        ];

        foreach ([TreeExpansionPlan::PART_ROWS, 50000] as $room) {
            $plan = new TreeExpansionPlan('/lib', 0, $structure, false, $room);

            // Big opens, because its own rows fit, and Disc 1 inside it stays closed. C, after
            // it, stays closed too, as after any folder the expansion stops at.
            self::assertTrue($plan->stopped(), (string) $room);
            self::assertTrue($plan->stoppedAtLargeFolder(), (string) $room);
            self::assertSame('/lib/Big/Disc 1', $plan->stoppedAt());
            self::assertSame(['/lib', '/lib/A', '/lib/Big'], $plan->openFolders());
            self::assertFalse($plan->isOpen('/lib/C'));
        }
    }

    public function testAnExpansionThatStopsAtItsRoomDidNotStopAtALargeFolder(): void
    {
        $plan = new TreeExpansionPlan('/lib', 0, [['directory' => '/lib/A', 'count' => 10], ['directory' => '/lib/B', 'count' => 10]], false, 15);

        self::assertTrue($plan->stopped());
        self::assertFalse($plan->stoppedAtLargeFolder());
        self::assertSame('/lib/B', $plan->stoppedAt());
    }

    public function testRandomLargeTreesSplitIntoPartsThatHoldTheLayoutInOrderAndNoMoreThanAPart(): void
    {
        mt_srand(20261128);
        for ($round = 0; $round < 300; $round++) {
            $structure = [];
            $folders = ['/r'];
            for ($i = 0, $count = mt_rand(0, 30); $i < $count; $i++) {
                $path = $folders[mt_rand(0, count($folders) - 1)] . '/f' . $i;
                $folders[] = $path;
                $files = [0, mt_rand(1, 40), mt_rand(100, 4000), mt_rand(4000, 6000)][mt_rand(0, 3)];
                if ($files > 0) {
                    $structure[] = ['directory' => $path, 'count' => $files];
                }
            }
            usort($structure, static fn(array $a, array $b): int => strcmp($a['directory'], $b['directory']));
            $room = [5000, 10000, 25000, 50000][mt_rand(0, 3)];
            $plan = new TreeExpansionPlan('/r', mt_rand(0, 2000), $structure, false, $room);

            $message = 'round ' . $round . ' room ' . $room;
            $parts = $plan->parts();
            self::assertSame($plan->layout(), array_merge(...$parts), $message);
            foreach ($parts as $part) {
                self::assertLessThanOrEqual(TreeExpansionPlan::PART_ROWS, self::rowsOf($plan, $part), $message);
            }
            // The folder rows of the open folders are what the plan shows, with their files.
            self::assertSame($plan->plannedRows(), array_sum(array_map(fn(array $part): int => self::rowsOf($plan, $part), $parts)), $message);
            foreach ($plan->foldersWithFiles() as $folder) {
                if ($folder !== '/r') {
                    self::assertLessThanOrEqual(TreeExpansionPlan::PART_ROWS, $plan->filesOf($folder), $message);
                }
            }
        }
    }

    /**
     * How many rows a part of the layout shows: one for each folder and the files of each
     * files entry.
     *
     * @param list<array{kind: string, path: string}> $part
     */
    private static function rowsOf(TreeExpansionPlan $plan, array $part): int
    {
        $rows = 0;
        foreach ($part as $entry) {
            $rows += $entry['kind'] === 'folder' ? 1 : $plan->filesOf($entry['path']);
        }

        return $rows;
    }

    /**
     * A random folder tree under /r, as the structure query lists it, and the files of /r.
     *
     * @return array{list<array{directory: string, count: int}>, int}
     */
    private static function randomTree(): array
    {
        $folders = ['/r'];
        $structure = [];
        $count = mt_rand(0, 12);
        for ($i = 0; $i < $count; $i++) {
            $parent = $folders[mt_rand(0, count($folders) - 1)];
            $path = $parent . '/' . ['a', 'B', 'c 2', 'c 10', 'Ä', 'd%_'][mt_rand(0, 5)] . $i;
            $folders[] = $path;
            // A folder with no files of its own is listed only through the folders below it.
            $files = mt_rand(0, 4);
            if ($files > 0) {
                $structure[] = ['directory' => $path, 'count' => $files];
            }
        }
        usort($structure, static fn(array $a, array $b): int => strcasecmp($a['directory'], $b['directory']));

        return [$structure, mt_rand(0, 3)];
    }

    /**
     * The folders of the tree in the order the tree shows them, each folder's rows when it
     * opens, and every row below /r, worked out the slow way: every path's parents named
     * again, siblings in the order the structure first names them, or by natural order.
     *
     * @param list<array{directory: string, count: int}> $structure
     * @return array{list<string>, array<string, int>, int}
     */
    private static function reference(string $root, int $rootFiles, array $structure, bool $naturalSort): array
    {
        $files = [$root => $rootFiles];
        $children = [$root => []];
        foreach ($structure as $folder) {
            $parts = explode('/', substr($folder['directory'], strlen($root) + 1));
            for ($depth = 1; $depth <= count($parts); $depth++) {
                $path = $root . '/' . implode('/', array_slice($parts, 0, $depth));
                $parent = $depth === 1 ? $root : $root . '/' . implode('/', array_slice($parts, 0, $depth - 1));
                if (!array_key_exists($path, $files)) {
                    $files[$path] = 0;
                    $children[$path] = [];
                    $children[$parent][] = $path;
                }
            }
            $files[$folder['directory']] += $folder['count'];
        }
        if ($naturalSort) {
            foreach ($children as $path => $list) {
                usort($list, static fn(string $a, string $b): int => NaturalCollation::compare(basename($a), basename($b)));
                $children[$path] = $list;
            }
        }
        $order = [];
        $walk = static function (string $folder) use (&$walk, &$order, $children): void {
            $order[] = $folder;
            foreach ($children[$folder] as $child) {
                $walk($child);
            }
        };
        $walk($root);
        $listing = [];
        foreach ($order as $folder) {
            $listing[$folder] = count($children[$folder]) + $files[$folder];
        }

        return [$order, $listing, array_sum($listing)];
    }
}

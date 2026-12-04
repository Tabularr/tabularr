<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Config\SettingsRegistry;
use App\Library\Watch\WatchSettleCheck;
use App\Library\Watch\WatchSettleOutcome;
use PHPUnit\Framework\TestCase;

/**
 * Proves the looks that follow a watch scan. A wrong answer here ends a check early and leaves
 * the size a scan read mid-write in the library until the next scheduled scan.
 */
final class WatchSettleCheckTest extends TestCase
{
    private const string FOLDER = '/media/TV/Show';
    private const string FILE = '/media/TV/Show/episode.mkv';

    public function testACheckOnFilesThatDoNotChangeEndsAtTheFirstLook(): void
    {
        $check = $this->checkFor(self::FILE, 100);

        self::assertSame([], $check->dueLooks(1014));
        self::assertSame([self::FOLDER], $check->dueLooks(1015));
        self::assertSame(WatchSettleOutcome::Unchanged, $check->look(self::FOLDER, [self::FILE => self::value(100)], 1015));
        self::assertSame([], $check->dueLooks(9999));
        self::assertSame([], $check->awaitingPaths(self::FOLDER), 'a check that ends asks for no scan');
    }

    public function testAGrowingFileIsLookedAtAgainAndScansOnceItSettles(): void
    {
        $check = $this->checkFor(self::FILE, 100);

        self::assertSame(WatchSettleOutcome::Changing, $check->look(self::FOLDER, [self::FILE => self::value(200)], 1015));
        self::assertSame([], $check->dueLooks(1029));
        self::assertSame(WatchSettleOutcome::Changing, $check->look(self::FOLDER, [self::FILE => self::value(300)], 1030));
        self::assertSame(WatchSettleOutcome::Settled, $check->look(self::FOLDER, [self::FILE => self::value(300)], 1045));

        self::assertSame([], $check->dueLooks(9999));
        self::assertSame([self::FILE], $check->awaitingPaths(self::FOLDER), 'the rescan records the file again');
    }

    public function testAChangedModificationTimeAloneIsAChange(): void
    {
        $check = $this->checkFor(self::FILE, 100);

        self::assertSame(
            WatchSettleOutcome::Changing,
            $check->look(self::FOLDER, [self::FILE => ['size' => 100, 'mtime' => 1_700_000_001]], 1015),
        );
    }

    /** A pause longer than a gap gets a scan in the pause, and the rescan's look sees the write resume. */
    public function testAWriteThatPausesLongerThanAGapIsCheckedAgainAfterItsRescan(): void
    {
        $check = $this->checkFor(self::FILE, 100);
        $check->look(self::FOLDER, [self::FILE => self::value(200)], 1015);
        self::assertSame(WatchSettleOutcome::Settled, $check->look(self::FOLDER, [self::FILE => self::value(200)], 1030));

        $check->begin(self::FOLDER, [self::FILE => self::value(200)], 1030);
        self::assertSame(WatchSettleOutcome::Changing, $check->look(self::FOLDER, [self::FILE => self::value(500)], 1045));
        self::assertSame(WatchSettleOutcome::Settled, $check->look(self::FOLDER, [self::FILE => self::value(500)], 1060));
    }

    /** The looks after a settle rescan come at 15, 45, 105, 225 and 465 s, and the last ends the check. */
    public function testARescanWhoseFilesStayUnchangedTakesFourMoreLooksAtDoublingGaps(): void
    {
        $check = $this->rescanCheckAt(2000);

        $lookAt = 2000;
        foreach ([15, 30, 60, 120] as $gap) {
            self::assertSame([], $check->dueLooks($lookAt + $gap - 1));
            $lookAt += $gap;
            self::assertSame([self::FOLDER], $check->dueLooks($lookAt));
            self::assertSame(WatchSettleOutcome::UnchangedInTail, $check->look(self::FOLDER, [self::FILE => self::value(200)], $lookAt));
        }
        self::assertSame(2225, $lookAt);
        self::assertSame([], $check->dueLooks(2464));
        self::assertSame(WatchSettleOutcome::UnchangedThroughTail, $check->look(self::FOLDER, [self::FILE => self::value(200)], 2465));

        self::assertSame([], $check->dueLooks(99_999));
        self::assertSame([], $check->awaitingPaths(self::FOLDER), 'a tail that ends asks for no scan');
    }

    /** A write that resumes in the tail is followed at the ordinary gap, and its settle owes a new tail. */
    public function testAChangeInTheTailReturnsToTheOrdinaryGapAndItsRescanGetsANewTail(): void
    {
        $check = $this->rescanCheckAt(2000);
        $check->look(self::FOLDER, [self::FILE => self::value(200)], 2015);
        $check->look(self::FOLDER, [self::FILE => self::value(200)], 2045);

        self::assertSame(WatchSettleOutcome::Changing, $check->look(self::FOLDER, [self::FILE => self::value(400)], 2105));
        self::assertSame([], $check->dueLooks(2119));
        self::assertSame([self::FOLDER], $check->dueLooks(2120), 'the ordinary gap, not the doubled one');
        self::assertSame(WatchSettleOutcome::Settled, $check->look(self::FOLDER, [self::FILE => self::value(400)], 2120));

        $check->begin(self::FOLDER, [self::FILE => self::value(400)], 2120);
        self::assertSame(WatchSettleOutcome::UnchangedInTail, $check->look(self::FOLDER, [self::FILE => self::value(400)], 2135));
        self::assertSame([], $check->dueLooks(2164));
        self::assertSame([self::FOLDER], $check->dueLooks(2165), 'the new tail starts its doubling from the first gap');
    }

    /** A stop on a silent share waits out the current tail gap and takes no tail look. */
    public function testAPostponedTailLookKeepsItsPlaceInTheTail(): void
    {
        $check = $this->rescanCheckAt(2000);
        $check->look(self::FOLDER, [self::FILE => self::value(200)], 2015);
        $check->look(self::FOLDER, [self::FILE => self::value(200)], 2045);

        $check->postpone(self::FOLDER, 2105);
        self::assertSame([], $check->dueLooks(2164));
        self::assertSame([self::FOLDER], $check->dueLooks(2165), 'the stop waits the current gap of 60 s');

        self::assertSame(WatchSettleOutcome::UnchangedInTail, $check->look(self::FOLDER, [self::FILE => self::value(200)], 2165));
        self::assertSame(WatchSettleOutcome::UnchangedInTail, $check->look(self::FOLDER, [self::FILE => self::value(200)], 2285));
        self::assertSame([], $check->dueLooks(2524));
        self::assertSame(WatchSettleOutcome::UnchangedThroughTail, $check->look(self::FOLDER, [self::FILE => self::value(200)], 2525));
    }

    /** An event after a settle is new evidence, so the scan it causes starts an ordinary check. */
    public function testANewEventDropsTheTailItsFolderWasOwed(): void
    {
        $check = $this->settledCheck();
        $check->noteEvent(self::FOLDER, self::FILE);
        $check->begin(self::FOLDER, [self::FILE => self::value(200)], 2000);

        self::assertSame(WatchSettleOutcome::Unchanged, $check->look(self::FOLDER, [self::FILE => self::value(200)], 2015));
        self::assertSame([], $check->dueLooks(99_999));
    }

    /** An event in the tail ends the check, and the next scan's check has no tail. */
    public function testANewEventEndsATailCheckAndTheNextScanHasNoTail(): void
    {
        $check = $this->rescanCheckAt(2000);
        $check->look(self::FOLDER, [self::FILE => self::value(200)], 2015);

        $check->noteEvent(self::FOLDER, self::FILE);
        self::assertSame([], $check->dueLooks(99_999));
        $check->begin(self::FOLDER, [self::FILE => self::value(200)], 2020);

        self::assertSame(WatchSettleOutcome::Unchanged, $check->look(self::FOLDER, [self::FILE => self::value(200)], 2035));
    }

    public function testAFoldCarriesTheTailToTheRoot(): void
    {
        $check = $this->settledCheck();
        $check->noteEvent('/media/TV/Other', '/media/TV/Other/other.mkv');

        $check->foldInto([self::FOLDER, '/media/TV/Other'], '/media/TV');
        $check->begin('/media/TV', [self::FILE => self::value(200), '/media/TV/Other/other.mkv' => self::value(5)], 2000);

        self::assertSame(
            WatchSettleOutcome::UnchangedInTail,
            $check->look('/media/TV', [self::FILE => self::value(200), '/media/TV/Other/other.mkv' => self::value(5)], 2015),
        );
    }

    public function testAFoldWithNoOwedTailGivesTheRootNone(): void
    {
        $check = new WatchSettleCheck();
        $check->noteEvent(self::FOLDER, self::FILE);

        $check->foldInto([self::FOLDER], '/media/TV');
        $check->begin('/media/TV', [self::FILE => self::value(100)], 2000);

        self::assertSame(WatchSettleOutcome::Unchanged, $check->look('/media/TV', [self::FILE => self::value(100)], 2015));
    }

    /** A root whose rescan went nowhere and that later scans for a fold starts an ordinary check. */
    public function testAFolderWhoseRescanWentNowhereForgetsItsTail(): void
    {
        $check = $this->checkFor('/media/TV/root.mkv', 100, '/media/TV');
        $check->look('/media/TV', ['/media/TV/root.mkv' => self::value(200)], 1015);
        self::assertSame(WatchSettleOutcome::Settled, $check->look('/media/TV', ['/media/TV/root.mkv' => self::value(200)], 1030));
        $check->forget(['/media/TV']);

        $check->noteEvent('/media/TV/A', '/media/TV/A/a.mkv');
        $check->foldInto(['/media/TV/A'], '/media/TV');
        $check->begin('/media/TV', ['/media/TV/A/a.mkv' => self::value(5)], 2000);

        self::assertSame(WatchSettleOutcome::Unchanged, $check->look('/media/TV', ['/media/TV/A/a.mkv' => self::value(5)], 2015));
    }

    /** The tail doubles from the look gap, so a quiet period of 60 s puts its looks at 60, 180, 420, 900 and 1860 s. */
    public function testAQuietPeriodAboveTheFloorStretchesTheTailGaps(): void
    {
        $check = new WatchSettleCheck(60);
        $check->noteEvent(self::FOLDER, self::FILE);
        $check->begin(self::FOLDER, [self::FILE => self::value(100)], 1000);
        $check->look(self::FOLDER, [self::FILE => self::value(200)], 1060);
        self::assertSame(WatchSettleOutcome::Settled, $check->look(self::FOLDER, [self::FILE => self::value(200)], 1120));
        $check->begin(self::FOLDER, [self::FILE => self::value(200)], 2000);

        $looks = [];
        $now = 2000;
        while (($due = $this->nextDue($check, $now)) !== null) {
            $now = $due;
            $looks[] = $now - 2000;
            $check->look(self::FOLDER, [self::FILE => self::value(200)], $now);
        }

        self::assertSame([60, 180, 420, 900, 1860], $looks);
    }

    public function testANewEventEndsTheCheckAndItsPathsWaitForTheNextScan(): void
    {
        $check = $this->checkFor(self::FILE, 100);

        $check->noteEvent(self::FOLDER, self::FOLDER . '/other.mkv');

        self::assertSame([], $check->dueLooks(9999));
        self::assertSame([], $check->pathsOf(self::FOLDER));
        self::assertSame([self::FILE, self::FOLDER . '/other.mkv'], $check->awaitingPaths(self::FOLDER));
    }

    public function testAFolderKeepsItsLatestPathsUpToTheCap(): void
    {
        $check = new WatchSettleCheck();
        $cap = SettingsRegistry::WATCHER_SETTLE_PATHS_PER_FOLDER;
        for ($index = 0; $index <= $cap; $index++) {
            $check->noteEvent(self::FOLDER, self::FOLDER . '/file-' . $index . '.mkv');
        }
        $check->noteEvent(self::FOLDER, self::FOLDER . '/file-1.mkv');

        $paths = $check->awaitingPaths(self::FOLDER);
        self::assertCount($cap, $paths);
        self::assertNotContains(self::FOLDER . '/file-0.mkv', $paths, 'the oldest path is dropped');
        self::assertSame(self::FOLDER . '/file-1.mkv', $paths[$cap - 1], 'a repeated path moves to the newest place');
    }

    public function testAPathThatStaysAbsentIsUnchangedAndOneThatAppearsIsAChange(): void
    {
        $check = new WatchSettleCheck();
        $check->noteEvent(self::FOLDER, self::FILE);
        $check->begin(self::FOLDER, [self::FILE => null], 1000);

        self::assertSame(WatchSettleOutcome::Unchanged, $check->look(self::FOLDER, [self::FILE => null], 1015));

        $check->noteEvent(self::FOLDER, self::FILE);
        $check->begin(self::FOLDER, [self::FILE => null], 1100);
        self::assertSame(WatchSettleOutcome::Changing, $check->look(self::FOLDER, [self::FILE => self::value(100)], 1115));
    }

    public function testAPathNotReadWhenTheCheckBeganCountsAsAChangeAtItsFirstLook(): void
    {
        $check = new WatchSettleCheck();
        $check->noteEvent(self::FOLDER, self::FILE);
        $check->begin(self::FOLDER, [], 1000);

        self::assertSame(WatchSettleOutcome::Changing, $check->look(self::FOLDER, [self::FILE => self::value(100)], 1015));
        self::assertSame(WatchSettleOutcome::Settled, $check->look(self::FOLDER, [self::FILE => self::value(100)], 1030));
    }

    /** A look that stopped on a silent share neither ends the check nor fires a scan. */
    public function testAStoppedLookKeepsItsRecordedValuesAndComesBackOneGapLater(): void
    {
        $check = $this->checkFor(self::FILE, 100);

        $check->postpone(self::FOLDER, 1015);

        self::assertSame([], $check->dueLooks(1029));
        self::assertSame([self::FOLDER], $check->dueLooks(1030));
        self::assertSame([], $check->awaitingPaths(self::FOLDER));
        self::assertSame(
            WatchSettleOutcome::Changing,
            $check->look(self::FOLDER, [self::FILE => self::value(200)], 1030),
            'the look compares with the values recorded before the stop',
        );
    }

    public function testTheGapIsHeldAtTheConstantWhenTheQuietPeriodIsShorter(): void
    {
        $check = new WatchSettleCheck(5);
        self::assertSame(SettingsRegistry::WATCHER_SETTLE_MIN_GAP_SECONDS, $check->gapSeconds());

        $check->setQuietSeconds(60);
        self::assertSame(60, $check->gapSeconds());

        $check->setQuietSeconds(1);
        self::assertSame(SettingsRegistry::WATCHER_SETTLE_MIN_GAP_SECONDS, $check->gapSeconds());
    }

    public function testFoldingMovesThePathsToTheRootAndEndsTheRootCheck(): void
    {
        $check = $this->checkFor('/media/TV/root.mkv', 100, '/media/TV');
        $check->noteEvent('/media/TV/A', '/media/TV/A/a.mkv');
        $check->noteEvent('/media/TV/B', '/media/TV/B/b.mkv');

        $check->foldInto(['/media/TV/A', '/media/TV/B'], '/media/TV');

        self::assertSame([], $check->awaitingPaths('/media/TV/A'));
        self::assertSame([], $check->dueLooks(9999), 'the root check ends');
        self::assertSame(
            ['/media/TV/root.mkv', '/media/TV/A/a.mkv', '/media/TV/B/b.mkv'],
            $check->awaitingPaths('/media/TV'),
        );
    }

    public function testAFolderWhoseScanWentNowhereForgetsItsPaths(): void
    {
        $check = new WatchSettleCheck();
        $check->noteEvent(self::FOLDER, self::FILE);

        $check->forget([self::FOLDER]);
        $check->begin(self::FOLDER, [self::FILE => self::value(100)], 1000);

        self::assertSame([], $check->dueLooks(9999), 'no paths, so no check');
    }

    /** A check whose file grew from 100 to 200 bytes and settled at 1030, so its folder's next scan owes a tail. */
    private function settledCheck(): WatchSettleCheck
    {
        $check = $this->checkFor(self::FILE, 100);
        $check->look(self::FOLDER, [self::FILE => self::value(200)], 1015);
        self::assertSame(WatchSettleOutcome::Settled, $check->look(self::FOLDER, [self::FILE => self::value(200)], 1030));

        return $check;
    }

    /** The check of the rescan that followed a settle, begun at `$now` with the file at 200 bytes. */
    private function rescanCheckAt(int $now): WatchSettleCheck
    {
        $check = $this->settledCheck();
        $check->begin(self::FOLDER, [self::FILE => self::value(200)], $now);

        return $check;
    }

    /** The first whole second after `$after` at which a look is due, and null when none is within a day. */
    private function nextDue(WatchSettleCheck $check, int $after): ?int
    {
        for ($second = $after + 1; $second <= $after + 86_400; $second++) {
            if ($check->dueLooks($second) !== []) {
                return $second;
            }
        }

        return null;
    }

    /** A check begun at 1000 on one path that read `$size` bytes. */
    private function checkFor(string $path, int $size, string $folder = self::FOLDER): WatchSettleCheck
    {
        $check = new WatchSettleCheck();
        $check->noteEvent($folder, $path);
        $check->begin($folder, [$path => self::value($size)], 1000);

        return $check;
    }

    /** @return array{size: int, mtime: int} */
    private static function value(int $size): array
    {
        return ['size' => $size, 'mtime' => 1_700_000_000];
    }
}

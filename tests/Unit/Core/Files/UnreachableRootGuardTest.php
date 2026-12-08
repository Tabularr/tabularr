<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\AwayShares;
use App\Core\Files\DiskOps;
use App\Core\Files\MountTable;
use App\Core\Files\SilentShares;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\FixedAwayShares;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingUnreachableRootGuard;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The bound on filesystem probes, which is what keeps a page of rows on a dead share to
 * one network timeout instead of one per row.
 *
 * The mount-table half is fixture-driven because the development host is Windows and has
 * no `/proc/self/mounts`, and because the shape that matters is the Linux one: the live
 * library is one directory tree, so first-segment roots would give it a single key.
 */
final class UnreachableRootGuardTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SettableMonotonicClock $clock;

    private InProcessDiskQuestions $disk;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
        $this->disk = new InProcessDiskQuestions();
    }

    private function guard(SpyLogger $logger = new SpyLogger(), ?MountTable $mounts = null, ?AwayShares $away = null): UnreachableRootGuard
    {
        return new UnreachableRootGuard($logger, $this->clock, $this->disk, $mounts ?? $this->noMountTable(), away: $away);
    }

    /** A mount table this host has no file for, which is every Windows box. */
    private function noMountTable(): MountTable
    {
        return new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file');
    }

    /** A mount table over a fixture, written to a path this test owns. */
    private function mountTable(string ...$lines): MountTable
    {
        $path = $this->createTemporaryDirectory('tabularr-guard-mounts') . '/tabularr-guard-mounts';
        file_put_contents($path, implode("\n", $lines) . "\n");

        return new MountTable($path);
    }

    /** @return list<array{string, string}> */
    public static function roots(): array
    {
        return [
            ['//nas/media/test/a.mkv', '//nas/media'],
            ['\\\\nas\\media\\test\\a.mkv', '//nas/media'],
            ['//NAS-Upstairs/Media/Videos/a.mkv', '//nas-upstairs/media'],
            ['Z:/Videos/Anime/a.mkv', 'Z:'],
            ['t:\\test\\a.mkv', 'T:'],
            ['/srv/library/Series/a.mkv', '/srv'],
            // A Mac has no mount table and mounts each volume under /Volumes by its own name.
            ['/Volumes/Media/Movies/a.mkv', '/Volumes/Media'],
            ['/Volumes/Backup Disk/a.mkv', '/Volumes/Backup Disk'],
            ['/Volumes', '/Volumes'],
        ];
    }

    /**
     * One slow share under /Volumes marked every disk there when the root was the first
     * segment, measured on macOS 27 while a privacy prompt held the first read of a share.
     */
    public function testEachMacVolumeIsItsOwnRoot(): void
    {
        $guard = $this->guard();

        self::assertNotSame($guard->rootOf('/Volumes/Media/a.mkv'), $guard->rootOf('/Volumes/Archive/a.mkv'));
    }

    #[DataProvider('roots')]
    public function testAPathResolvesToTheRootThatCanBeUnreachableOnItsOwn(string $path, string $expected): void
    {
        self::assertSame($expected, $this->guard()->rootOf($path));
    }

    /**
     * Two paths on one share must share a root, or marking the share buys nothing.
     */
    public function testEveryPathOnOneShareSharesItsRoot(): void
    {
        $guard = $this->guard();

        self::assertSame(
            $guard->rootOf('//nas/media/one/a.mkv'),
            $guard->rootOf('//nas/media/two/b.mkv'),
        );
        self::assertNotSame(
            $guard->rootOf('//nas/media/a.mkv'),
            $guard->rootOf('//nas/downloads/a.mkv'),
        );
    }

    /**
     * The mount is the unit that goes away on Linux, and the library is one directory tree.
     * Every row of one install is under `/srv/library`, so a first-segment root there
     * is one key for 138,000 rows and one slow probe marks all of them.
     */
    public function testAPosixPathResolvesToItsMountRatherThanItsFirstSegment(): void
    {
        $guard = $this->guard(new SpyLogger(), $this->mountTable(
            '/dev/sda1 / ext4 rw 0 0',
            '//nas/media /srv/library cifs rw 0 0',
        ));

        self::assertSame('/srv/library', $guard->rootOf('/srv/library/Series/Show/a.mkv'));
        self::assertSame('/', $guard->rootOf('/var/lib/thing.db'));
    }

    public function testTwoPathsUnderOneMountShareARoot(): void
    {
        $guard = $this->guard(new SpyLogger(), $this->mountTable(
            '/dev/sda1 / ext4 rw 0 0',
            '//nas/media /mnt/nas1 cifs rw 0 0',
        ));

        self::assertSame(
            $guard->rootOf('/mnt/nas1/Movies/a.mkv'),
            $guard->rootOf('/mnt/nas1/Series/b.mkv'),
        );
    }

    /**
     * Two shares mounted side by side must not share a key, or one going down stops the
     * check for the other. This is the separation `provedFast` cannot make on its own.
     */
    public function testTwoMountsUnderOneParentDoNotShareARoot(): void
    {
        $guard = $this->guard(new SpyLogger(), $this->mountTable(
            '/dev/sda1 / ext4 rw 0 0',
            '//nas1/media /mnt/nas1 cifs rw 0 0',
            '//nas2/media /mnt/nas2 cifs rw 0 0',
        ));

        self::assertSame('/mnt/nas1', $guard->rootOf('/mnt/nas1/a.mkv'));
        self::assertSame('/mnt/nas2', $guard->rootOf('/mnt/nas2/a.mkv'));
    }

    /**
     * The root mount covers every path once it is normalized, including a UNC one, so a
     * Windows path that consulted the table would come back as `/`.
     */
    public function testAWindowsPathNeverConsultsTheMountTable(): void
    {
        $guard = $this->guard(new SpyLogger(), $this->mountTable('/dev/sda1 / ext4 rw 0 0'));

        self::assertSame('//nas/media', $guard->rootOf('//nas/media/a.mkv'));
        self::assertSame('Z:', $guard->rootOf('Z:/Videos/a.mkv'));
    }

    /** A host with no mount table falls back to the first segment rather than failing. */
    public function testAPosixPathWithNoMountTableFallsBackToItsFirstSegment(): void
    {
        self::assertSame('/srv', $this->guard()->rootOf('/srv/library/Series/a.mkv'));
    }

    /**
     * The table is read once per budget window, because MountTable rereads the file on
     * every call and this asks it once per row. The window is also the refresh, so a mount
     * that appears is seen without restarting the worker.
     */
    public function testTheMountTableIsReadOncePerWindowAndRefreshedWhenItReopens(): void
    {
        $path = $this->createTemporaryDirectory('tabularr-guard-mounts') . '/tabularr-guard-mounts';
        file_put_contents($path, "/dev/sda1 / ext4 rw 0 0\n");
        $guard = $this->guard(new SpyLogger(), new MountTable($path));

        self::assertSame('/', $guard->rootOf('/srv/library/a.mkv'));

        file_put_contents($path, "/dev/sda1 / ext4 rw 0 0\n//nas/media /srv/library cifs rw 0 0\n");
        self::assertSame('/', $guard->rootOf('/srv/library/a.mkv'), 'The window has not turned yet.');

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_BUDGET_WINDOW_SECONDS + 1);

        self::assertSame('/srv/library', $guard->rootOf('/srv/library/a.mkv'));
    }

    public function testAnUnprobedRootIsWorthProbing(): void
    {
        self::assertTrue($this->guard()->shouldProbe('//nas/media/a.mkv'));
    }

    public function testAFastProbeLeavesItsRootAlone(): void
    {
        $guard = $this->guard();
        $guard->recordProbe('//nas/media/a.mkv', 1.0);

        self::assertTrue($guard->shouldProbe('//nas/media/b.mkv'));
    }

    /**
     * A disk that answered is busy, not silent. On a server whose library pool was busy with a
     * scan and three subtitle tasks, one stat took 311 ms, and the mark that followed refused every
     * file of the library to Edit Subtitles and to playback for five minutes.
     *
     * @return list<array{string}>
     */
    public static function slowlyAnsweredPaths(): array
    {
        return [['/media/media/Movies/Dark of the Sun (1968)/a.en.sdh.srt'], ['//nas/media/Movies/a.en.sdh.srt']];
    }

    #[DataProvider('slowlyAnsweredPaths')]
    public function testARootThatAnsweredSlowlyIsNotMarked(string $path): void
    {
        $logger = new SpyLogger();
        $guard = $this->guard($logger);
        $guard->recordProbe($path, 311.0);

        self::assertTrue($guard->shouldProbe(dirname($path) . '/b.mkv'));
        self::assertFalse($guard->isMarked($path));
        self::assertSame([], $guard->markedRoots());
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /** The disk's own answers, asked in this process, each taking 311 ms, mark nothing either. */
    public function testALocalDiskThatAnswersEachQuestionSlowlyKeepsAnswering(): void
    {
        $folder = $this->createTemporaryDirectory('tabularr-guard-busy');
        file_put_contents($folder . '/a.srt', 'abc');
        $clock = new class implements \App\Core\Utils\MonotonicClock {
            private float $now = 1_000.0;

            public function now(): float
            {
                return $this->now += 0.311;
            }
        };
        $logger = new SpyLogger();
        $guard = new UnreachableRootGuard($logger, $clock, $this->disk, $this->noMountTable(), null, static fn(): int => 3);

        for ($request = 0; $request < 3; $request++) {
            self::assertSame([0 => true, 1 => true], $guard->ask([[DiskOps::IS_FILE, $folder . '/a.srt'], [DiskOps::READABLE, $folder . '/a.srt']]));
        }
        self::assertSame([], $guard->markedRoots());
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    public function testASlowProbeSkipsEveryOtherPathOnTheSameRoot(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);

        self::assertFalse($guard->shouldProbe('//nas/media/b.mkv'));
        self::assertFalse($guard->shouldProbe('//nas/media/deep/c.mkv'));
    }

    /**
     * A root is marked only when a question about it got no answer in time, so its warning says
     * so, where on guest 1088 on 2026-12-08 it said a stalled share answered in 3003 ms.
     */
    public function testTheWarningOfAMarkSaysTheRootGaveNoAnswer(): void
    {
        $logger = new SpyLogger();
        $this->guard($logger)->recordChildProbe('//nas/media/a.mkv', 3_003.0);

        self::assertSame(
            ['Storage root //nas/media gave no answer in 3003 ms, so its files are reported without checking the disk for the next '
                . SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS . ' seconds.'],
            $logger->messagesAt(LogLevel::Warning),
        );
    }

    public function testAnExplicitRetryBypassesTheCooldownOnce(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);

        $guard->retryNow(['//nas/media/library']);

        self::assertTrue($guard->shouldProbe('//nas/media/library'));
        $guard->recordChildProbe('//nas/media/library', 2_301.0);
        self::assertFalse(
            $guard->shouldProbe('//nas/media/another-library'),
            'The bypass is one probe for the root, not a permanent removal of its bound.',
        );
    }

    public function testAnExplicitRetryBypassesAnExhaustedWindowBudget(): void
    {
        $guard = $this->guard();
        $guard->recordProbe('//other/share/a.mkv', SettingsRegistry::UNREACHABLE_ROOT_BUDGET_MS + 1);
        self::assertFalse($guard->shouldProbe('//nas/media/a.mkv'));

        $guard->retryNow(['//nas/media/a.mkv']);

        self::assertTrue($guard->shouldProbe('//nas/media/a.mkv'));
    }

    /**
     * A marked root must not take proven storage with it, or one dead share stops the
     * existence check for the whole library. A root that has answered fast is exempt from
     * the window budget for exactly this reason.
     */
    public function testASlowRootDoesNotStopProbingAProvenRoot(): void
    {
        $guard = $this->guard();
        $guard->recordProbe('F:/Youtube/a.mkv', 0.2);
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);

        self::assertTrue($guard->shouldProbe('F:/Youtube/b.mkv'));
        self::assertFalse($guard->shouldProbe('//nas/media/b.mkv'));
    }

    /**
     * The exemption is the last answer rather than a permanent grant. A share that was up
     * when the page loaded and stops answering afterwards would otherwise keep its bypass of
     * the window budget and cost a timeout on every later row.
     */
    public function testARootThatProvedFastLosesItsExemptionOnceItStopsAnswering(): void
    {
        $guard = $this->guard();
        $guard->recordProbe('//nas/media/a.mkv', 1.0);
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);
        $guard->recordProbe('//other/share/a.mkv', SettingsRegistry::UNREACHABLE_ROOT_BUDGET_MS + 1);

        self::assertFalse(
            $guard->shouldProbe('//nas/media/b.mkv'),
            'Its mark has expired, so only the dropped exemption can hold it behind the budget.',
        );
    }

    /**
     * A root nobody has probed yet waits out the window instead, which is the budget
     * bounding how many unknown roots one window may spend a timeout on.
     */
    public function testAnUnknownRootWaitsForTheNextWindowAfterTheBudgetIsSpent(): void
    {
        $guard = $this->guard();
        $guard->recordProbe('//nas/media/a.mkv', 2_301.0);
        self::assertFalse($guard->shouldProbe('F:/Youtube/a.mkv'));

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_BUDGET_WINDOW_SECONDS + 1);

        self::assertTrue($guard->shouldProbe('F:/Youtube/a.mkv'));
    }

    /**
     * A mark with no watch expires, so a disk that answered slowly once is asked again. Only a
     * share gets a watch.
     */
    public function testAMarkedRootIsProbedAgainOnceItsRetryWindowPasses(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('/srv/media/a.mkv', 2_301.0);
        self::assertFalse($guard->shouldProbe('/srv/media/b.mkv'));

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);

        self::assertTrue(
            $guard->shouldProbe('/srv/media/b.mkv'),
            'A disk that wakes up has to be noticed, so the mark expires rather than sticking.',
        );
        self::assertSame([], $this->disk->watched);
    }

    /**
     * A child that started late and asked its share for less than the slow-probe threshold does
     * not mark the share either, and its notice says it started rather than that it did not.
     */
    public function testAShareWhoseChildStartedLateIsNotMarkedAndSaysSo(): void
    {
        $logger = new SpyLogger();
        $guard = $this->guard($logger);
        $this->disk->lateStart('//nas/media', 0.1);

        self::assertNull($guard->fileExists('//nas/media/a.mkv'));

        self::assertSame([], $guard->markedRoots());
        self::assertSame(
            ['The disk question child for //nas/media started late and asked it for only 100 ms, so //nas/media is not marked as not answering.'],
            $logger->messagesAt(LogLevel::Notice),
        );
    }

    /**
     * A share that answered some questions before the patience ran out is busy rather than
     * silent. Its answers come back, the rest have no entry, the share is not marked, its child
     * is ended rather than kept as a watch, and the next request asks again.
     */
    public function testAShareThatAnsweredSomeQuestionsIsNotMarked(): void
    {
        $logger = new SpyLogger();
        $guard = $this->guard($logger);
        $this->disk->answers = ['//nas/media/a.mkv' => true, '//nas/media/b.mkv' => false, '//nas/media/c.mkv' => true];
        $this->disk->answerFirst('//nas/media', 2);

        $answers = $guard->ask([
            [DiskOps::IS_FILE, '//nas/media/a.mkv'],
            [DiskOps::IS_FILE, '//nas/media/b.mkv'],
            [DiskOps::IS_FILE, '//nas/media/c.mkv'],
        ], 1.0);

        self::assertSame([0 => true, 1 => false], $answers);
        self::assertSame([], $guard->markedRoots());
        self::assertSame([1.0], $this->disk->patiences, 'The patience reaches the child.');
        self::assertTrue($this->disk->watchesOf('//nas/media')[0]->ended, 'The child is ended rather than kept.');
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertSame(
            ['The disk question child for //nas/media answered 2 of 3 questions in time, so the rest are not checked and //nas/media is not marked as not answering.'],
            $logger->messagesAt(LogLevel::Debug),
        );
        self::assertTrue($guard->fileExists('//nas/media/c.mkv'), 'The next request asks again.');
        self::assertSame(['//nas/media', '//nas/media'], $this->disk->asked);
        self::assertSame([1.0, null], $this->disk->patiences, 'A caller that names no patience gets the default.');
    }

    /**
     * A share whose child answered every stat and then waited on a read is marked, because a
     * Mac's SMB client answers a stat from its cache after the server goes silent. The child
     * stays as the watch, the record names the read, and the mark clears once the read answers.
     */
    public function testAShareThatAnswersStatsButHoldsAReadIsMarked(): void
    {
        $logger = new SpyLogger();
        $shared = $this->sharedRecords();
        $guard = new UnreachableRootGuard($logger, $this->clock, $this->disk, $this->noMountTable(), shared: $shared);
        $this->disk->holdReads('//nas/media', [DiskOps::IS_FILE => true, DiskOps::READABLE => true]);
        $questions = [
            [DiskOps::IS_FILE, '//nas/media/a.mkv'],
            [DiskOps::READABLE, '//nas/media/a.mkv'],
            [DiskOps::READ, '//nas/media/a.mkv', 1],
        ];

        self::assertSame([0 => true, 1 => true], $guard->ask($questions));
        self::assertSame(['//nas/media'], array_keys($guard->markedRoots()));
        self::assertFalse($this->disk->watchesOf('//nas/media')[0]->ended, 'The child waiting on the read is the watch.');
        self::assertSame([DiskOps::READ, '//nas/media/a.mkv', 1], $shared->read('//nas/media')['question'] ?? null);
        self::assertSame(
            ['The disk question child for //nas/media answered 2 of 3 questions and waits on a read, so //nas/media is marked as not answering.'],
            $logger->messagesAt(LogLevel::Debug),
        );

        self::assertSame([], $guard->ask($questions), 'The next play is refused without asking.');
        self::assertSame(['//nas/media'], $this->disk->asked);

        $this->disk->release('//nas/media');
        $this->disk->answers['//nas/media/a.mkv'] = true;
        self::assertSame([0 => true, 1 => true, 2 => true], $guard->ask($questions));
        self::assertSame([], $guard->markedRoots());
    }

    /**
     * A share whose child had not started by the end of the patience is not marked, because a
     * slow start is not a silent share. The child is ended rather than kept as a watch, and the
     * next request asks again.
     */
    public function testAShareWhoseChildDidNotStartInTimeIsNotMarked(): void
    {
        $logger = new SpyLogger();
        $guard = $this->guard($logger);
        $this->disk->slowStart('//nas/media');

        self::assertNull($guard->fileExists('//nas/media/a.mkv'));

        self::assertSame([], $guard->markedRoots());
        self::assertTrue($this->disk->watchesOf('//nas/media')[0]->ended, 'The child is ended.');
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertSame(
            ['The disk question child for //nas/media did not start in time, so //nas/media is not marked as not answering.'],
            $logger->messagesAt(LogLevel::Notice),
        );
        self::assertNull($guard->fileExists('//nas/media/a.mkv'));
        self::assertSame(['//nas/media', '//nas/media'], $this->disk->asked, 'The next request asks again.');
    }

    /**
     * A share no child could be started for is not marked either, and the guard adds no notice
     * to the warning DiskQuestions writes for it. The next request asks again.
     */
    public function testAShareWhoseChildCouldNotStartIsNotMarkedAndAddsNoNotice(): void
    {
        $logger = new SpyLogger();
        $guard = $this->guard($logger);
        $this->disk->cannotStart('//nas/media');

        self::assertNull($guard->fileExists('//nas/media/a.mkv'));

        self::assertSame([], $guard->markedRoots());
        self::assertSame([], $this->disk->watchesOf('//nas/media'));
        self::assertSame([], $logger->messagesAt(LogLevel::Notice));
        self::assertNull($guard->fileExists('//nas/media/a.mkv'));
        self::assertSame(['//nas/media', '//nas/media'], $this->disk->asked, 'The next request asks again.');
    }

    /**
     * A watch that gave up waited a whole mark on the share and heard nothing, so the mark is
     * renewed and a new watch starts. The next request does not wait the patience again.
     */
    public function testAWatchThatGaveUpAfterTheWholeMarkRenewsIt(): void
    {
        $this->disk->hold('//nas/media');
        $guard = $this->guard();
        self::assertNull($guard->fileExists('//nas/media/a.mkv'));
        $this->disk->watchesOf('//nas/media')[0]->giveUp();

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);

        self::assertNull($guard->fileExists('//nas/media/a.mkv'));
        self::assertSame(['//nas/media'], $this->disk->asked, 'The question is not asked again.');
        self::assertSame(['//nas/media'], $this->disk->watched, 'A new watch takes over.');
        self::assertSame(['//nas/media'], array_keys($guard->markedRoots()));
    }

    /**
     * While the watch of a silent share still waits, the share has not answered, so an expired
     * mark is renewed rather than asked again: no request waits the patience a second time and
     * one child stays on the share. The watch then clears the mark the moment the share answers.
     */
    public function testAnExpiredMarkWhoseWatchStillWaitsIsRenewedRatherThanAskedAgain(): void
    {
        $guard = $this->guard();
        $this->disk->hold('//nas/media');
        self::assertNull($guard->fileExists('//nas/media/a.mkv'));
        self::assertSame(['//nas/media'], $this->disk->asked);

        for ($minutes = 1; $minutes <= 30; $minutes++) {
            $this->clock->advance(60);
            self::assertNull($guard->fileExists('//nas/media/b.mkv'), 'Minute ' . $minutes);
            self::assertArrayHasKey('//nas/media', $guard->markedRoots());
        }

        self::assertSame(['//nas/media'], $this->disk->asked, 'A share whose watch waits is not asked again.');
        self::assertCount(1, $this->disk->watchesOf('//nas/media'));
        self::assertFalse($this->disk->watchesOf('//nas/media')[0]->ended);
        $this->disk->release('//nas/media');
        $this->disk->answers['//nas/media/b.mkv'] = true;
        self::assertTrue($guard->fileExists('//nas/media/b.mkv'));
    }

    /**
     * Several dead roots in one page would still cost one timeout each, so the window
     * budget is the second bound.
     */
    public function testTheWindowBudgetStopsProbingOnceItIsSpent(): void
    {
        $guard = $this->guard();
        $guard->recordProbe('//host-a/share/a.mkv', SettingsRegistry::UNREACHABLE_ROOT_BUDGET_MS + 1);

        self::assertFalse($guard->shouldProbe('//host-b/share/a.mkv'));
        self::assertFalse($guard->shouldProbe('F:/Youtube/a.mkv'));
    }

    public function testTheBudgetRefillsWhenItsWindowAgesOut(): void
    {
        $guard = $this->guard();
        $guard->recordProbe('//host-a/share/a.mkv', SettingsRegistry::UNREACHABLE_ROOT_BUDGET_MS + 1);
        self::assertFalse($guard->shouldProbe('F:/Youtube/a.mkv'));

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_BUDGET_WINDOW_SECONDS + 1);

        self::assertTrue($guard->shouldProbe('F:/Youtube/a.mkv'));
    }

    /**
     * The warning names the root and says what the rows now show, so a user reading the
     * log can tell a skipped check from a missing file.
     */
    public function testMarkingARootIsLoggedOnceForThatRoot(): void
    {
        $logger = new SpyLogger();
        $guard = $this->guard($logger);

        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);
        $guard->recordChildProbe('//nas/media/b.mkv', 2_301.0);

        $warnings = $logger->messagesAt(LogLevel::Warning);

        self::assertCount(1, $warnings, 'A marked root must not log once per row.');
        self::assertStringContainsString('//nas/media', $warnings[0]);
    }

    /**
     * The mark expires every minute, so a share that is off for a day re-marks about 1,440
     * times per worker. Only the first is worth a warning.
     *
     * The sequence is the one a page walks: the mark expires inside `shouldProbe()`, the
     * probe runs, and it blocks again.
     */
    public function testReMarkingARootAfterItsWindowExpiresDropsToDebug(): void
    {
        $logger = new SpyLogger();
        $guard = $this->guard($logger);

        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);
        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);
        self::assertTrue($guard->shouldProbe('//nas/media/a.mkv'));
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);

        self::assertCount(1, $logger->messagesAt(LogLevel::Warning));
        self::assertCount(1, $logger->messagesAt(LogLevel::Debug));
    }

    /** The share coming back is worth one line, because the log said it had gone. */
    public function testARootThatAnswersAgainIsLoggedOnceAtInfo(): void
    {
        $logger = new SpyLogger();
        $guard = $this->guard($logger);

        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);
        $guard->recordProbe('//nas/media/a.mkv', 1.0);
        $guard->recordProbe('//nas/media/b.mkv', 1.0);

        $recoveries = $logger->messagesAt(LogLevel::Info);

        self::assertCount(1, $recoveries);
        self::assertStringContainsString('//nas/media', $recoveries[0]);
    }

    /** A root that was never marked has nothing to recover from, so it stays quiet. */
    public function testAHealthyRootLogsNothing(): void
    {
        $logger = new SpyLogger();
        $this->guard($logger)->recordProbe('F:/Youtube/a.mkv', 0.2);

        self::assertSame([], $logger->entries);
    }

    /**
     * A skipped probe reports nothing about the path, which is what lets a caller show the
     * row as present rather than inventing a missing file.
     */
    public function testASkippedDirectoryProbeAnswersNull(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);

        self::assertNull($guard->directoryExists('//nas/media/somewhere'));
    }

    public function testADirectoryProbeThatRunsAnswersWhatTheDiskSays(): void
    {
        $guard = $this->guard();

        self::assertTrue($guard->directoryExists(sys_get_temp_dir()));
        self::assertFalse($guard->directoryExists(sys_get_temp_dir() . '/tabularr-no-such-directory-here'));
    }

    public function testAFileProbeThatRunsAnswersWhatTheDiskSays(): void
    {
        $guard = $this->guard();
        $path = $this->createTemporaryFile('urg', 'urg.tmp');

        try {
            self::assertTrue($guard->fileExists($path));
            self::assertFalse($guard->fileExists($path . '-gone'));
        } finally {
            @unlink($path);
        }
    }

    public function testASkippedFileProbeAnswersNull(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);

        self::assertNull($guard->fileExists('//nas/media/b.mkv'));
    }

    /**
     * A probe that answers and never reports leaves the root unmarked, so the next row on
     * a dead share pays the timeout again and the bound does nothing.
     */
    public function testAProbeThatRunsReportsWhatItCost(): void
    {
        $guard = new RecordingUnreachableRootGuard(new SpyLogger(), $this->clock, $this->noMountTable());

        $guard->directoryExists(sys_get_temp_dir());
        $guard->fileExists(sys_get_temp_dir() . '/tabularr-no-such-file.mkv');

        self::assertSame(
            [sys_get_temp_dir(), sys_get_temp_dir() . '/tabularr-no-such-file.mkv'],
            $guard->recordedPaths(),
        );
    }

    /** A probe the guard refused never happened, so there is nothing to report about it. */
    public function testASkippedProbeReportsNothing(): void
    {
        $guard = new RecordingUnreachableRootGuard(new SpyLogger(), $this->clock, $this->noMountTable());
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);
        $guard->recorded = [];

        $guard->fileExists('//nas/media/b.mkv');

        self::assertSame([], $guard->recorded);
    }

    /** The health check reads this, so a mark has to be visible and an expiry has to clear it. */
    public function testMarkedRootsListsWhatIsCurrentlySkippedAndNothingElse(): void
    {
        $guard = $this->guard();
        self::assertSame([], $guard->markedRoots());

        $guard->recordChildProbe('/srv/media/a.mkv', 2_301.0);
        $guard->recordProbe('/data/a.mkv', 0.2);

        self::assertSame(['/srv'], array_keys($guard->markedRoots()));

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);

        self::assertSame([], $guard->markedRoots(), 'An expired mark is not a fault to report.');
    }

    /**
     * A share path is never asked in this process. It goes to a child, here held silent, and the
     * request learns nothing, the share is marked, and the next question about it is not asked
     * until the mark expires.
     */
    public function testASilentShareIsAskedFromAChildAndMarked(): void
    {
        $this->disk->hold('//nas/media');
        $guard = $this->guard();

        self::assertNull($guard->fileExists('//nas/media/a.mkv'));
        self::assertNull($guard->stat('//nas/media/b.mkv'));
        self::assertSame(['//nas/media'], $this->disk->asked, 'A marked share is not asked again.');
        self::assertSame(['//nas/media'], array_keys($guard->markedRoots()));
        self::assertTrue($guard->isOnShare('//nas/media/a.mkv'));
    }

    /**
     * A share mounted inside a library on a Mac is a root of its own, read from the `mount`
     * listing, so a request about one of its files is asked from a child and a silent share
     * answers nothing at once. Measured on macOS 27 on 2026-11-11, such a request waited past
     * 150 s in this process while macOS kept the dropped share mounted.
     */
    public function testAMacShareMountedInsideALibraryIsAskedFromAChild(): void
    {
        $listing = "/dev/disk3s1s1 on / (apfs, sealed, local, read-only, journaled)\n"
            . "//lab@nas/films on /Users/me/Films/share (smbfs, nodev, nosuid, mounted by me)\n";
        $this->disk->hold('/Users/me/Films/share');
        $guard = new UnreachableRootGuard(
            new SpyLogger(),
            $this->clock,
            $this->disk,
            new MountTable('/nonexistent/mounts', static fn(): string => $listing),
            \App\Core\Platform\HostPlatform::MacOs,
        );

        self::assertSame('/Users/me/Films/share', $guard->rootOf('/Users/me/Films/share/Film (2006)/a.mkv'));
        self::assertNull($guard->fileExists('/Users/me/Films/share/Film (2006)/a.mkv'));
        self::assertSame(['/Users/me/Films/share'], $this->disk->asked);
        self::assertTrue($guard->isOnShare('/Users/me/Films/share/Film (2006)/a.mkv'));
        self::assertFalse($guard->isOnShare('/Users/me/Films/Local (2001)/a.mkv'));
    }

    /** A disk the listing names under /Volumes stays a volume asked from a child, whatever its type. */
    public function testAMacVolumeOfALocalTypeIsStillAskedFromAChild(): void
    {
        $guard = new UnreachableRootGuard(
            new SpyLogger(),
            $this->clock,
            $this->disk,
            new MountTable('/nonexistent/mounts', static fn(): string => "/dev/disk5s1 on /Volumes/USB (exfat, local, nodev, nosuid)\n"),
            \App\Core\Platform\HostPlatform::MacOs,
        );

        self::assertTrue($guard->isOnShare('/Volumes/USB/Films/a.mkv'));
    }

    /**
     * A mapped network drive is a share too, so its questions go to a child, which answers them
     * all in one go, by question index.
     */
    public function testAMappedNetworkDriveIsAskedFromAChildInOneGo(): void
    {
        $folder = $this->createTemporaryDirectory('tabularr-guard-share');
        file_put_contents($folder . '/a.mkv', 'abc');
        $windows = str_contains($folder, ':');
        if (!$windows) {
            self::markTestSkipped('A drive letter names a mapped drive on Windows only.');
        }
        $guard = new UnreachableRootGuard(new SpyLogger(), $this->clock, $this->disk, $this->noMountTable(), \App\Core\Platform\HostPlatform::Windows, static fn(): int => 4);

        $answers = $guard->ask([
            [\App\Core\Files\DiskOps::IS_FILE, $folder . '/a.mkv'],
            [\App\Core\Files\DiskOps::READ, $folder . '/a.mkv', 2],
            [\App\Core\Files\DiskOps::LIST, $folder],
            [\App\Core\Files\DiskOps::IS_FILE, $folder . '/missing.mkv'],
        ]);

        self::assertSame([0 => true, 1 => 'ab', 2 => ['a.mkv'], 3 => false], $answers);
        self::assertCount(1, $this->disk->asked, 'One child answers every question about one share.');
    }

    /**
     * A share behind a systemd automount is asked from a child, idle or mounted. The
     * automounter's line comes first at the point, and reading it alone took the share for a
     * local disk, so a request opened it in its own process and waited out the mount.
     */
    public function testAnAutomountedShareIsAskedFromAChildIdleOrMounted(): void
    {
        $automount = 'systemd-1 /mnt/nas autofs rw,relatime,fd=55,pgrp=1,timeout=0,minproto=5,maxproto=5,direct 0 0';
        $idle = $this->guard(new SpyLogger(), $this->mountTable('/dev/sda1 / ext4 rw 0 0', $automount));
        $mounted = $this->guard(new SpyLogger(), $this->mountTable(
            '/dev/sda1 / ext4 rw 0 0',
            $automount,
            '//nas.local/media /mnt/nas cifs rw,relatime,vers=3.1.1 0 0',
        ));

        self::assertTrue($idle->isOnShare('/mnt/nas/Movies/a.mkv'));
        self::assertTrue($mounted->isOnShare('/mnt/nas/Movies/a.mkv'));
        self::assertFalse($mounted->isOnShare('/var/lib/tabularr/a.db'), 'The root filesystem stays local.');
    }

    /** A local mount on its own point is asked in this process, whatever covers the paths above it. */
    public function testALocalMountOnAPointOfItsOwnIsNotAShare(): void
    {
        $guard = $this->guard(new SpyLogger(), $this->mountTable(
            '//nas/media /mnt cifs rw 0 0',
            '/dev/sdb1 /mnt/usb ext4 rw 0 0',
        ));

        self::assertFalse($guard->isOnShare('/mnt/usb/a.mkv'));
        self::assertTrue($guard->isOnShare('/mnt/other/a.mkv'));
    }

    /** A local disk is asked in this process, and no child starts. */
    public function testALocalDiskIsAskedInThisProcess(): void
    {
        $folder = $this->createTemporaryDirectory('tabularr-guard-local');
        file_put_contents($folder . '/a.mkv', 'abc');
        $guard = new UnreachableRootGuard(new SpyLogger(), $this->clock, $this->disk, $this->noMountTable(), null, static fn(): int => 3);

        self::assertSame(['type' => 'file', 'size' => 3, 'mtime' => (int) filemtime($folder . '/a.mkv')], $guard->stat($folder . '/a.mkv'));
        self::assertFalse($guard->stat($folder . '/missing.mkv'));
        self::assertSame([], $this->disk->asked);
    }

    /**
     * The child that ran out of patience stays as the share's watch, so the first question after
     * a drop starts nothing more and waits no longer.
     */
    public function testTheChildThatRanOutOfPatienceStaysAsTheWatch(): void
    {
        $this->disk->hold('//nas/media');
        $guard = $this->guard();

        self::assertNull($guard->fileExists('//nas/media/a.mkv'));

        $watches = $this->disk->watchesOf('//nas/media');
        self::assertCount(1, $watches);
        self::assertFalse($watches[0]->ended);
        self::assertSame([], $this->disk->watched, 'No second child starts.');
    }

    /**
     * A share that answers again is asked at the next question, long before its mark would
     * expire, and its return is logged once.
     */
    public function testAShareThatAnswersAgainIsAskedAtTheNextQuestion(): void
    {
        $logger = new SpyLogger();
        $this->disk->hold('//nas/media');
        $guard = $this->guard($logger);
        self::assertNull($guard->fileExists('//nas/media/a.mkv'));
        self::assertNull($guard->fileExists('//nas/media/a.mkv'));
        self::assertSame(['//nas/media'], $this->disk->asked, 'A silent share stays marked while its watch waits.');

        $this->clock->advance(5);
        $this->disk->release('//nas/media');
        $this->disk->answers['//nas/media/a.mkv'] = true;

        self::assertTrue($guard->fileExists('//nas/media/a.mkv'));
        self::assertSame(['//nas/media', '//nas/media'], $this->disk->asked);
        self::assertSame([], $guard->markedRoots());
        self::assertTrue($this->disk->watchesOf('//nas/media')[0]->ended);
        self::assertCount(1, $logger->messagesAt(LogLevel::Info));
    }

    /** Reading the marks clears one whose share answered, so the health check sees it at once. */
    public function testReadingTheMarksClearsAShareThatAnsweredAgain(): void
    {
        $this->disk->hold('//nas/media');
        $guard = $this->guard();
        $guard->fileExists('//nas/media/a.mkv');
        self::assertTrue($guard->isMarked('//nas/media/b.mkv'));

        $this->disk->release('//nas/media');

        self::assertFalse($guard->isMarked('//nas/media/b.mkv'));
        self::assertSame([], $guard->markedRoots());
    }

    /**
     * A watch that gave up is replaced by a new one at the next question, which that question
     * does not wait for, and the new one asks the question that went unanswered.
     */
    public function testAWatchThatGaveUpIsReplacedAtTheNextQuestion(): void
    {
        $this->disk->hold('//nas/media');
        $guard = $this->guard();
        $guard->fileExists('//nas/media/a.mkv');
        $first = $this->disk->watchesOf('//nas/media')[0];
        $first->giveUp();

        self::assertNull($guard->fileExists('//nas/media/b.mkv'));
        self::assertTrue($first->ended);
        self::assertSame(['//nas/media'], $this->disk->watched);
        self::assertSame(['//nas/media'], $this->disk->asked, 'The question itself is not asked.');

        $this->disk->release('//nas/media');
        $this->disk->answers['//nas/media/b.mkv'] = false;
        self::assertFalse($guard->fileExists('//nas/media/b.mkv'));
    }

    /** A second unanswered child replaces the watch, so one child watches a share. */
    public function testOneChildWatchesAShare(): void
    {
        $this->disk->hold('//nas/media');
        $guard = $this->guard();
        $guard->fileExists('//nas/media/a.mkv');
        $guard->retryNow(['//nas/media/a.mkv']);

        self::assertNull($guard->fileExists('//nas/media/a.mkv'));

        $watches = $this->disk->watchesOf('//nas/media');
        self::assertCount(2, $watches);
        self::assertTrue($watches[0]->ended);
        self::assertFalse($watches[1]->ended);
    }

    /** A share marked by a question that got no answer gets a watch at the next question about it. */
    public function testAShareMarkedByAProbeIsWatchedFromTheNextQuestion(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media', 5_000.0);

        self::assertFalse($guard->shouldProbe('//nas/media/a.mkv'));
        self::assertSame(['//nas/media'], $this->disk->watched);

        $this->disk->release('//nas/media');
        self::assertTrue($guard->shouldProbe('//nas/media/a.mkv'));
    }

    /** A share that answers ends its watch, so no child outlives the silence. */
    public function testAFastAnswerEndsTheWatch(): void
    {
        $this->disk->hold('//nas/media');
        $guard = $this->guard();
        $guard->fileExists('//nas/media/a.mkv');

        $guard->recordProbe('//nas/media/a.mkv', 1.0);

        self::assertTrue($this->disk->watchesOf('//nas/media')[0]->ended);
    }

    /**
     * A file under a folder where a share is away is not known to be gone, so its false answer
     * is no answer and the folder's empty listing too, while a path beside it still reads false
     * and the root is not marked.
     */
    public function testAFalseAnswerUnderAnAwayShareIsNoAnswer(): void
    {
        $folder = $this->createTemporaryDirectory('tabularr-guard-away');
        mkdir($folder . '/share');
        $away = new FixedAwayShares([$folder . '/share']);
        $guard = $this->guard(away: $away);

        self::assertNull($guard->fileExists($folder . '/share/a.mkv'));
        self::assertNull($guard->stat($folder . '/share/Season 1/b.mkv'));
        self::assertNull($guard->listFolder($folder . '/share'));
        self::assertFalse($guard->fileExists($folder . '/other.mkv'));
        self::assertTrue($guard->directoryExists($folder . '/share'));
        self::assertSame([], $guard->markedRoots());
    }

    /**
     * A missing library folder is away because it is missing, so the folder itself still
     * reads as not there while a file under it is no answer. The Libraries page names such a
     * path as one that cannot be opened.
     */
    public function testAMissingAwayFolderItselfStillReadsAsNotThere(): void
    {
        $folder = $this->createTemporaryDirectory('tabularr-guard-away-missing');
        $away = new FixedAwayShares([$folder . '/library']);
        $guard = $this->guard(away: $away);

        self::assertFalse($guard->directoryExists($folder . '/library'));
        self::assertFalse($guard->stat($folder . '/library'));
        self::assertNull($guard->fileExists($folder . '/library/a.mkv'));
        self::assertNull($guard->directoryExists($folder . '/library/Season 1'));
    }

    /** A file that is there answers as it is, and a batch asks the judgment once. */
    public function testAnAnswerThatFindsAFileIsKeptAndABatchAsksOnce(): void
    {
        $folder = $this->createTemporaryDirectory('tabularr-guard-away-batch');
        mkdir($folder . '/share');
        file_put_contents($folder . '/share/a.mkv', 'abc');
        $away = new FixedAwayShares([$folder . '/share']);
        $guard = $this->guard(away: $away);

        $answers = $guard->ask([
            [DiskOps::IS_FILE, $folder . '/share/a.mkv'],
            [DiskOps::IS_FILE, $folder . '/share/b.mkv'],
            [DiskOps::IS_FILE, $folder . '/c.mkv'],
        ]);

        self::assertSame([0 => true, 2 => false], $answers);
        self::assertCount(1, $away->asked);
    }

    /** With every answer found, nothing is judged. */
    public function testNoFalseAnswerAsksNothing(): void
    {
        $folder = $this->createTemporaryDirectory('tabularr-guard-away-none');
        $away = new FixedAwayShares([]);
        $guard = $this->guard(away: $away);

        self::assertTrue($guard->directoryExists($folder));
        self::assertSame([], $away->asked);
    }

    /**
     * A child's wait is not spent from the window budget, so a local disk not yet proven fast
     * is still asked right after two shares went silent. Seen on Debian 13 on 2026-11-11: a
     * fresh worker read a local file as not answering for 5 s after two silent shares.
     */
    public function testSilentSharesDoNotSpendTheBudgetOfALocalDisk(): void
    {
        $mounts = $this->createTemporaryDirectory('tabularr-guard-budget') . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\n//h/a /mnt/a cifs rw 0 0\n//h/b /mnt/b cifs rw 0 0\n");
        $this->disk->hold('/mnt/a');
        $this->disk->hold('/mnt/b');
        $guard = new UnreachableRootGuard(new SpyLogger(), $this->clock, $this->disk, new MountTable($mounts), \App\Core\Platform\HostPlatform::Linux);

        self::assertNull($guard->fileExists('/mnt/a/x.mkv'));
        self::assertNull($guard->fileExists('/mnt/b/x.mkv'));

        self::assertFalse($guard->fileExists('/srv/no-such-folder/x.mkv'), 'The local disk is asked.');
    }

    /**
     * A share marked from outside, as the Trash page's survey marks one, gets a watch at the next
     * read of the marks, so a page that only reads them still sees the share come back.
     */
    public function testReadingTheMarksWatchesAShareMarkedFromOutside(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media', 3_000.0);

        self::assertTrue($guard->isMarked('//nas/media/a.mkv'));
        self::assertSame(['//nas/media'], $this->disk->watched);

        $this->disk->release('//nas/media');
        self::assertFalse($guard->isMarked('//nas/media/a.mkv'));
    }

    /** A guard over the record two threads share, whose watches run until a test ends them. */
    private function threadGuard(SilentShares $shared, SpyLogger $logger = new SpyLogger()): UnreachableRootGuard
    {
        return new UnreachableRootGuard($logger, $this->clock, $this->disk, $this->noMountTable(), shared: $shared);
    }

    private function sharedRecords(): SilentShares
    {
        return new SilentShares(
            $this->createTemporaryDirectory('tabularr-guard-shared'),
            fn(): float => 1_000_000.0 + $this->clock->now(),
            fn(int $pid): bool => $this->disk->watchWithPid($pid)?->running() ?? false,
            static fn(int $pid): ?string => null,
        );
    }

    /**
     * Each PHP thread holds its own guard. A share one thread found silent is not asked by
     * another, which neither waits the patience nor starts a child of its own.
     */
    public function testAThreadFollowsTheMarkAnotherThreadMade(): void
    {
        $shared = $this->sharedRecords();
        $this->disk->hold('//nas/media');
        $first = $this->threadGuard($shared);
        $second = $this->threadGuard($shared);

        self::assertNull($first->fileExists('//nas/media/a.mkv'));
        self::assertNull($second->fileExists('//nas/media/b.mkv'));
        self::assertTrue($second->isMarked('//nas/media/c.mkv'));
        self::assertSame(['//nas/media'], array_keys($second->markedRoots()));

        self::assertSame(['//nas/media'], $this->disk->asked);
        self::assertCount(1, $this->disk->watchesOf('//nas/media'));
        self::assertSame([], $this->disk->watched);
    }

    /** While the watch still waits, a thread renews an expired record rather than asking. */
    public function testAThreadRenewsAnExpiredRecordWhoseWatchStillWaits(): void
    {
        $shared = $this->sharedRecords();
        $this->disk->hold('//nas/media');
        $this->threadGuard($shared)->fileExists('//nas/media/a.mkv');
        $second = $this->threadGuard($shared);

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);

        self::assertNull($second->fileExists('//nas/media/a.mkv'));
        self::assertSame(['//nas/media'], $this->disk->asked);
        self::assertGreaterThan(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS - 1, $shared->read('//nas/media')['left'] ?? 0.0);
    }

    /**
     * A share that answers again reads as answering at once in a thread that did not watch it:
     * the ended watch has it asked briefly, and the record is cleared for every thread.
     */
    public function testAShareThatAnswersAgainReadsSoInEveryThreadAtOnce(): void
    {
        $shared = $this->sharedRecords();
        $this->disk->hold('//nas/media');
        $first = $this->threadGuard($shared);
        $second = $this->threadGuard($shared);
        $first->fileExists('//nas/media/a.mkv');
        $second->fileExists('//nas/media/a.mkv');

        $this->disk->release('//nas/media');
        $this->disk->answers['//nas/media/a.mkv'] = true;

        self::assertTrue($second->fileExists('//nas/media/a.mkv'));
        self::assertNull($shared->read('//nas/media'));
        self::assertTrue($first->fileExists('//nas/media/a.mkv'));
        self::assertSame([], $first->markedRoots());
    }

    /**
     * When the watch a thread kept ends while the share stays silent, the next thread to ask
     * keeps the child it asked with as the watch, and the thread whose watch ended defers to it,
     * so one child watches the share.
     */
    public function testAThreadTakesOverAWatchThatEndedAndOneChildWatches(): void
    {
        $shared = $this->sharedRecords();
        $this->disk->hold('//nas/media');
        $first = $this->threadGuard($shared);
        $second = $this->threadGuard($shared);
        $first->fileExists('//nas/media/a.mkv');
        $this->disk->watchesOf('//nas/media')[0]->giveUp();

        self::assertNull($second->fileExists('//nas/media/a.mkv'));
        $watches = $this->disk->watchesOf('//nas/media');
        self::assertCount(2, $watches, 'The brief question left its child as the watch.');
        self::assertSame($watches[1]->pid, $shared->read('//nas/media')['watch'] ?? null);

        self::assertNull($first->fileExists('//nas/media/a.mkv'));
        self::assertCount(2, $this->disk->watchesOf('//nas/media'), 'The first thread starts no child of its own.');
        self::assertSame([], $this->disk->watched);
    }

    /**
     * A record left by a server that stopped, whose watch's pid another process took since, is
     * not watched: the next thread asks the share, and a share that answers is answering.
     */
    public function testARecordWhosePidAnotherProcessTookDoesNotHoldTheShare(): void
    {
        /** @var array<int, string> $starts */
        $starts = [];
        $shared = new SilentShares(
            $this->createTemporaryDirectory('tabularr-guard-shared-reused'),
            fn(): float => 1_000_000.0 + $this->clock->now(),
            static fn(int $pid): bool => true,
            static function (int $pid) use (&$starts): string {
                return $starts[$pid] ?? 'started-' . $pid;
            },
        );
        // Windows asks the network for a share's host, and gives this one up within seconds.
        $this->disk->hold('//0.0.0.0/media');
        $this->threadGuard($shared)->fileExists('//0.0.0.0/media/a.mkv');
        $record = $shared->read('//0.0.0.0/media');
        self::assertNotNull($record);
        $this->disk->release('//0.0.0.0/media');
        $starts[$record['watch']] = 'a process started later';
        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);

        self::assertNotNull($this->threadGuard($shared)->fileExists('//0.0.0.0/media/a.mkv'), 'The share is asked, and it answers.');
        self::assertNull($shared->read('//0.0.0.0/media'), 'The share answered, so its record is gone.');
    }

    /**
     * The run that gives a share up names it in its own warning, so its record adds no warning
     * of its own, which on guest 802 said the share answered in 120000 ms when it never answered
     * and put a second row on the Events page for each run.
     */
    public function testRecordingAShareARunGaveUpAddsNoWarning(): void
    {
        $logger = new SpyLogger();
        $this->disk->hold('//nas/media');

        $this->threadGuard($this->sharedRecords(), $logger)->recordSilentShare('//nas/media', SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS);

        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /**
     * A run that gave a share up records it with a watch, as a question that waited would. When
     * that run's process ends, its watch ends with it, and a process that asks about the share
     * much later, as the schedule does 15 minutes on, asks it briefly and keeps the share held
     * with a watch of its own while it stays silent, and finds it answering once it is back.
     */
    public function testAShareARunGaveUpStaysRecordedUntilItAnswersAgain(): void
    {
        $shared = $this->sharedRecords();
        $this->disk->hold('//nas/media');
        $this->threadGuard($shared)->recordSilentShare('//nas/media', SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS);
        $record = $shared->read('//nas/media');
        self::assertNotNull($record);
        self::assertGreaterThan(0, $record['watch'], 'The record names a watch.');
        $this->disk->watchesOf('//nas/media')[0]->giveUp();
        $this->clock->advance(15 * 60);
        $runner = $this->threadGuard($shared);

        self::assertFalse($runner->shouldProbe('//nas/media'), 'The share is still held.');
        self::assertSame(['//nas/media'], $this->disk->asked, 'It was asked once, briefly.');

        $this->disk->release('//nas/media');
        self::assertTrue($runner->shouldProbe('//nas/media'));
        self::assertNull($shared->read('//nas/media'));
    }

    /** A share marked with no watch, as the Trash page's survey marks one, is watched by the next thread to ask. */
    public function testAThreadWatchesAShareMarkedWithoutAWatch(): void
    {
        $shared = $this->sharedRecords();
        $this->disk->hold('//nas/media');
        $this->threadGuard($shared)->recordChildProbe('//nas/media/.trash', 5_000.0);
        $second = $this->threadGuard($shared);

        self::assertNull($second->fileExists('//nas/media/a.mkv'));
        self::assertSame([], $this->disk->asked);
        self::assertSame(['//nas/media'], $this->disk->watched);
        self::assertSame($this->disk->watchesOf('//nas/media')[0]->pid, $shared->read('//nas/media')['watch'] ?? null);
    }

    /**
     * Where the host cannot tell whether the watch runs, a thread holds the record until it
     * expires and neither renews it nor starts a child, then asks the share itself.
     */
    public function testARecordWhoseWatchCannotBeSeenHoldsUntilItExpires(): void
    {
        $directory = $this->createTemporaryDirectory('tabularr-guard-shared-blind');
        $shared = new SilentShares($directory, fn(): float => 1_000_000.0 + $this->clock->now(), static fn(int $pid): ?bool => null, static fn(int $pid): ?string => null);
        $this->disk->hold('//nas/media');
        $this->threadGuard($shared)->fileExists('//nas/media/a.mkv');
        $second = $this->threadGuard($shared);

        self::assertNull($second->fileExists('//nas/media/a.mkv'));
        self::assertSame(['//nas/media'], $this->disk->asked);
        self::assertCount(1, $this->disk->watchesOf('//nas/media'));

        $this->clock->advance(SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS + 1);

        self::assertNull($second->fileExists('//nas/media/a.mkv'));
        self::assertSame(['//nas/media', '//nas/media'], $this->disk->asked, 'Once expired, the share is asked.');
    }

    /** A person asking again reaches a share another thread marked. */
    public function testRetryNowAsksASharedMarkAgain(): void
    {
        $shared = $this->sharedRecords();
        $this->disk->hold('//nas/media');
        $this->threadGuard($shared)->fileExists('//nas/media/a.mkv');
        $second = $this->threadGuard($shared);

        $second->retryNow(['//nas/media/a.mkv']);

        self::assertNull($second->fileExists('//nas/media/a.mkv'));
        self::assertSame(['//nas/media', '//nas/media'], $this->disk->asked);
        self::assertSame($this->disk->watchesOf('//nas/media')[1]->pid, $shared->read('//nas/media')['watch'] ?? null);
    }

    public function testAStatAskedBesideOtherQuestionsReadsAsAStatAskedAlone(): void
    {
        $file = $this->createTemporaryDirectory('tabularr-guard-stat') . '/a.srt';
        file_put_contents($file, 'abc');
        $guard = $this->guard();

        $answers = $guard->ask([[DiskOps::REALPATH, $file], [DiskOps::STAT, $file], [DiskOps::STAT, $file . '.gone']]);
        $this->disk->hold('//nas/media');

        self::assertSame($guard->stat($file), UnreachableRootGuard::statAnswer($answers, 1));
        self::assertSame(3, UnreachableRootGuard::statAnswer($answers, 1)['size'] ?? null);
        self::assertFalse(UnreachableRootGuard::statAnswer($answers, 2), 'Nothing there is false.');
        self::assertNull(UnreachableRootGuard::statAnswer($guard->ask([[DiskOps::STAT, '//nas/media/a.srt']]), 0), 'No answer is null.');
    }

    /**
     * A stored path with a NUL byte names no file, and PHP 8.6 throws when a stat call is
     * handed one, so the guard answers what a missing path gets, never asks the disk, and logs
     * the refusal once for each path.
     */
    public function testAStoredPathWithANulByteIsAnsweredAsMissingAndLogged(): void
    {
        $logger = new SpyLogger();
        $folder = $this->createTemporaryDirectory('nul-byte');
        $path = $folder . '/a' . chr(0) . 'b.mkv';

        $answers = $this->guard($logger)->ask([[DiskOps::IS_FILE, $path], [DiskOps::STAT, $path], [DiskOps::IS_DIR, $folder]]);

        self::assertFalse($answers[0]);
        self::assertFalse($answers[1]);
        self::assertTrue($answers[2]);
        $warnings = $logger->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('holds a NUL byte', $warnings[0]);
    }
}

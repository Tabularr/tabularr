<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\MediaManagerRescanLauncher;
use App\Tasks\System\RescanAsks;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\RescanHoldsFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins the rescan a scan asks for while the task handler remains a fake. A title whose file is
 * still arriving is held until the file settles, because a media manager that rescans a copy
 * in progress records the partial size.
 */
final class MediaManagerRescanLauncherTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int NOW = 1_800_000_000;

    private string $dir;

    /** @var array<string, FileUseVerdict> The verdict for each path the inspector is asked about. */
    private array $verdicts = [];

    private RescanHoldsFactory $holds;

    protected function setUp(): void
    {
        $this->holds = new RescanHoldsFactory();
        $this->dir = $this->createTemporaryDirectory('mm-rescan-launcher');
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function outcomes(): iterable
    {
        yield 'queued, check off' => [true, false];
        yield 'refused, check off' => [false, false];
        yield 'queued, check on' => [true, true];
    }

    /**
     * The rescan starts as soon as a worker is free. With the file use check on, the run has
     * Skip Files in Use on, so it holds a title whose file is still arriving.
     */
    #[DataProvider('outcomes')]
    public function testTheRescanNamesItsTitlesAndStartsAsSoonAsAWorkerIsFree(bool $success, bool $checkFileUse): void
    {
        $expected = $success ? Result::successWithInt(8) : Result::databaseFailure('Queue unavailable.');
        $input = [
            'task_key' => TaskKeys::of(AskConnectionsToRescan::class),
            'target_paths' => ['C:/library/One 100%!', 'C:/library/Two'],
            'trigger_source' => 'auto',
            'options' => ['ask_media_servers' => false, 'asked_by_tabularr' => true] + ($checkFileUse ? ['check_file_use' => true] : []),
        ];
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launchDelayed');
        $handler->expects(self::once())->method('launch')->with($input)->willReturn($expected);

        self::assertSame($expected, $this->launcher($handler, $checkFileUse)->queueRescan(['C:/library/One 100%!', 'C:/library/Two']));
    }

    /**
     * Radarr moving a film to another filesystem copies it, and a scan reads it mid-copy. The
     * held title waits until the file leaves the hot window.
     */
    public function testAHeldTitleWhoseFileIsStillBeingWrittenWaitsUntilItSettles(): void
    {
        $copying = $this->file('Copying.mkv', self::NOW - 20);
        $this->verdicts[$copying] = FileUseVerdict::inUse('mtime', 'modified 20 s ago', FileUseCause::RecentModification);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $handler->expects(self::once())->method('launchDelayed')->with([
            'task_key' => TaskKeys::of(AskConnectionsToRescan::class),
            'target_paths' => ['/m/Copying (2004)', '/m/Settled (2009)'],
            'trigger_source' => 'auto',
            'options' => ['ask_media_servers' => false, 'asked_by_tabularr' => true, 'check_file_use' => true],
        ], SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS - 20 + 2)->willReturn(Result::successWithInt(5));

        $result = $this->launcher($handler)->queueHeld([
            '/m/Copying (2004)' => [$copying],
            '/m/Settled (2009)' => [$this->file('Settled.mkv', self::NOW - 4000)],
        ], self::NOW);

        self::assertTrue($result->isSuccess());
    }

    /**
     * The copy keeps writing while the inspector looks, so the file can be stamped after the
     * launch read the clock. On the lab that write read as settled and the title waited the
     * 30 minute step. It waits one hot window from now.
     */
    public function testAFileStampedJustAfterNowWaitsOneHotWindow(): void
    {
        $copying = $this->file('Copying.mkv', self::NOW + 3);
        $this->verdicts[$copying] = FileUseVerdict::inUse('mtime', 'modified 0 s ago', FileUseCause::IncompleteTail);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $handler->expects(self::once())->method('launchDelayed')
            ->with(self::anything(), SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS + 2)
            ->willReturn(Result::successWithInt(5));

        self::assertTrue($this->launcher($handler)->queueHeld(['/m/Copying (2004)' => [$copying]], self::NOW)->isSuccess());
    }

    /** A file in use for a reason other than a recent write, such as playback, waits the longer step. */
    public function testAFileInUseForAnotherReasonWaitsTheLongerStep(): void
    {
        $playing = $this->file('Playing.mkv', self::NOW - 4000);
        $this->verdicts[$playing] = FileUseVerdict::inUse('playback', 'playing in Plex', FileUseCause::Playback, 'plex');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $handler->expects(self::once())->method('launchDelayed')
            ->with(self::anything(), MediaManagerRescanLauncher::OTHER_USE_WAIT_SECONDS)
            ->willReturn(Result::successWithInt(6));

        self::assertTrue($this->launcher($handler)->queueHeld(['/m/Playing (2004)' => [$playing]], self::NOW)->isSuccess());
    }

    /**
     * A title held by a copy and one held by playback go in separate runs, so the copied title
     * is rescanned two minutes later rather than waiting half an hour behind the film being
     * played.
     */
    public function testATitleHeldByAWriteNeverWaitsBehindOneHeldByPlayback(): void
    {
        $playing = $this->file('Playing.mkv', self::NOW - 4000);
        $this->verdicts[$playing] = FileUseVerdict::inUse('playback', 'playing in Plex', FileUseCause::Playback, 'plex');
        $copying = $this->file('Copying.mkv', self::NOW - 20);
        $this->verdicts[$copying] = FileUseVerdict::inUse('mtime', 'modified 20 s ago', FileUseCause::RecentModification);
        $launched = [];
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $handler->expects(self::exactly(2))->method('launchDelayed')->willReturnCallback(
            static function (array $input, int $delay) use (&$launched): Result {
                $launched[] = [$input['target_paths'], $delay];
                return Result::successWithInt(count($launched));
            },
        );

        $result = $this->launcher($handler)->queueHeld([
            '/m/Playing (2004)' => [$playing],
            '/m/Copying (2009)' => [$copying],
            '/m/Settled (2010)' => [$this->file('Settled.mkv', self::NOW - 4000)],
        ], self::NOW);

        self::assertTrue($result->isSuccess());
        self::assertSame([
            [['/m/Playing (2004)'], MediaManagerRescanLauncher::OTHER_USE_WAIT_SECONDS],
            [['/m/Copying (2009)', '/m/Settled (2010)'], SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS - 20 + 2],
        ], $launched);
    }

    /**
     * A file that settled while the run worked, or that is gone, holds nothing, yet the title
     * still waits the floor. A run that requeued at once and held the title again looped.
     */
    public function testAHeldTitleWhoseFilesSettledStillWaitsTheFloor(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $handler->expects(self::once())->method('launchDelayed')
            ->with(self::anything(), MediaManagerRescanLauncher::HELD_MIN_WAIT_SECONDS)
            ->willReturn(Result::successWithInt(7));

        $result = $this->launcher($handler)->queueHeld([
            '/m/Done (2004)' => [$this->file('Done.mkv', self::NOW - 4000), $this->dir . '/Gone.mkv'],
        ], self::NOW);

        self::assertTrue($result->isSuccess());
    }

    /** A hold reaches its limit 12 hours after it began, not a second before, and each title on its own. */
    public function testAHoldReachesItsLimitTwelveHoursAfterItBegan(): void
    {
        $launcher = $this->launcher($this->createStub(TaskHandler::class));

        self::assertNull($launcher->hold('/m/busy', RescanAsks::MediaManagersByTabularr, self::NOW)->pastLimit);
        self::assertNull($launcher->hold('/m/Moving', RescanAsks::MediaManagersByTabularr, self::NOW + 3600)->pastLimit);
        self::assertNull($launcher->hold('/m/busy', RescanAsks::MediaManagersByTabularr, self::NOW + 43_199)->pastLimit);
        self::assertSame(43_200, $launcher->hold('/m/busy', RescanAsks::MediaManagersByTabularr, self::NOW + 43_200)->pastLimit);
        self::assertNull($launcher->hold('/m/Moving', RescanAsks::MediaManagersByTabularr, self::NOW + 43_200)->pastLimit);

        $launcher->endHold('/m/busy');
        self::assertNull($launcher->hold('/m/busy', RescanAsks::MediaManagersByTabularr, self::NOW + 43_260)->pastLimit);
    }

    /**
     * A film played past the limit is rescanned when the limit is reached, not up to half an hour
     * after it. Its run starts at the earliest limit, and the other titles keep their own waits.
     */
    public function testATitleNearItsLimitIsQueuedForTheMomentItReachesIt(): void
    {
        $titles = [];
        foreach (['/m/fresh' => 3600, '/m/near' => 43_200 - 600, '/m/nearer' => 43_200 - 400, '/m/nearest' => 43_200 - 3] as $title => $heldFor) {
            $this->holds->hold($title, self::NOW - $heldFor, asks: RescanAsks::MediaManagersByTabularr);
            $titles[$title] = [$this->file(basename($title) . '.mkv', self::NOW - 4000)];
            $this->verdicts[$titles[$title][0]] = FileUseVerdict::inUse('playback', 'playing in Plex', FileUseCause::Playback, 'plex');
        }
        $launched = [];
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::exactly(2))->method('launchDelayed')->willReturnCallback(
            static function (array $input, int $delay) use (&$launched): Result {
                $launched[] = [$input['target_paths'], $delay];
                return Result::successWithArray(['job_id' => 40 + count($launched)]);
            },
        );
        $launcher = $this->launcher($handler);

        self::assertTrue($launcher->queueHeld(['/m/near' => $titles['/m/near'], '/m/nearer' => $titles['/m/nearer'], '/m/fresh' => $titles['/m/fresh']], self::NOW)->isSuccess());
        self::assertSame([
            [['/m/near', '/m/nearer'], 400],
            [['/m/fresh'], MediaManagerRescanLauncher::OTHER_USE_WAIT_SECONDS],
        ], $launched);
        // Each title names the run queued to look again, which keeps its count.
        self::assertSame(['/m/fresh' => 42, '/m/near' => 41, '/m/nearer' => 41, '/m/nearest' => 0], $this->holds->jobs());
    }

    /** The limit never queues a run sooner than the floor. */
    public function testATitleSecondsFromItsLimitStillWaitsTheFloor(): void
    {
        $this->holds->hold('/m/nearest', self::NOW - 43_197, asks: RescanAsks::MediaManagersByTabularr);
        $copying = $this->file('Nearest.mkv', self::NOW - 1);
        $this->verdicts[$copying] = FileUseVerdict::inUse('mtime', 'modified 1 s ago', FileUseCause::RecentModification);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launchDelayed')
            ->with(self::anything(), MediaManagerRescanLauncher::HELD_MIN_WAIT_SECONDS)->willReturn(Result::successWithInt(1));

        self::assertTrue($this->launcher($handler)->queueHeld(['/m/nearest' => [$copying]], self::NOW)->isSuccess());
    }

    /**
     * A scan asks again each time a copy into the title finishes. While a run waits for the
     * title, the ask joins that run, so one wait stays one run, and only the other title is
     * launched.
     */
    public function testAScansAskForATitleARunWaitsForJoinsThatRun(): void
    {
        $this->holds->job(3, 'queued');
        $this->holds->hold('/m/busy', self::NOW, 3, asks: RescanAsks::MediaManagersByTabularr);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === ['/m/settled']))
            ->willReturn(Result::successWithArray(['job_id' => 12]));

        self::assertTrue($this->launcher($handler)->queueRescan(['/m/busy', '/m/settled'])->isSuccess());

        self::assertSame(['/m/busy' => 3], $this->holds->jobs());
        self::assertSame(1, $this->holds->db->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_rescan_hold_runs'));
    }

    /** An ask joins no run when every title already waits, and nothing is launched. */
    public function testAnAskWhoseEveryTitleWaitsLaunchesNothing(): void
    {
        $this->holds->job(3, 'running');
        $this->holds->hold('/m/busy', self::NOW, 3, asks: RescanAsks::MediaManagersByTabularr);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        self::assertTrue($this->launcher($handler)->queueRescan(['/m/busy'])->isNoOp());
    }

    /**
     * A title whose run has ended, or was asked to stop, has no run that waits for it, so a
     * scan's launch is recorded for it, and the held title keeps its count.
     */
    public function testALaunchIsRecordedForTheTitlesThatAreHeld(): void
    {
        $this->holds->job(3, 'completed');
        $this->holds->job(12, 'queued');
        $this->holds->hold('/m/busy', self::NOW, 3, asks: RescanAsks::MediaManagersByTabularr);
        $handler = $this->createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::successWithArray(['job_id' => 12]));

        self::assertTrue($this->launcher($handler)->queueRescan(['/m/busy', '/m/settled'])->isSuccess());

        self::assertSame(['/m/busy' => 12], $this->holds->jobs());
        self::assertSame(2, $this->holds->db->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_rescan_hold_runs'));
    }

    /**
     * A title is queued at the limit of the rescan its next run sends, which asks what the held
     * run asked. The run that hands the title on holds it too, and is not a run that waits for it.
     */
    public function testTheWaitAndTheQueuedRunAreThoseOfTheConnectionsAsked(): void
    {
        $this->holds->job(3, 'running');
        $this->holds->hold('/m/near', self::NOW - 43_100, 3, asks: RescanAsks::MediaManagersByTabularr);
        $this->holds->hold('/m/near', self::NOW - 43_160, 3, RescanAsks::Both);
        $copying = $this->file('Near.mkv', self::NOW - 1);
        $this->verdicts[$copying] = FileUseVerdict::inUse('mtime', 'modified 1 s ago', FileUseCause::RecentModification);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launchDelayed')->with(self::callback(static fn(array $input): bool => is_array($input['options'] ?? null) && ($input['options']['asked_by_tabularr'] ?? null) === false), 40)->willReturn(Result::successWithArray(['job_id' => 12]));

        putenv('TASK_JOB_ID=3');
        try {
            $queued = $this->launcher($handler)->queueHeld(['/m/near' => [$copying]], self::NOW, [
                AskConnectionsToRescan::ASK_MEDIA_MANAGERS => true,
                AskConnectionsToRescan::ASK_MEDIA_SERVERS  => true,
                AskConnectionsToRescan::ASKED_BY_TABULARR  => false,
            ]);
        } finally {
            putenv('TASK_JOB_ID');
        }
        self::assertTrue($queued->isSuccess());

        self::assertSame('both:3|both:12|media_managers_by_tabularr:3', $this->holds->db->querySingle(
            "SELECT group_concat(asks || ':' || job_id, '|') FROM (SELECT asks, job_id FROM runtime.mediamanager_rescan_hold_runs ORDER BY asks, job_id)",
        ));
    }

    /** A title past its limit whose media manager did not take the rescan is tried again at the longer step. */
    public function testATitlePastItsLimitWaitsTheLongerStep(): void
    {
        $this->holds->hold('/m/unreached', self::NOW - 43_300, asks: RescanAsks::MediaManagersByTabularr);
        $copying = $this->file('Unreached.mkv', self::NOW - 1);
        $this->verdicts[$copying] = FileUseVerdict::inUse('mtime', 'modified 1 s ago', FileUseCause::RecentModification);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launchDelayed')
            ->with(self::anything(), MediaManagerRescanLauncher::OTHER_USE_WAIT_SECONDS)->willReturn(Result::successWithInt(1));

        self::assertTrue($this->launcher($handler)->queueHeld(['/m/unreached' => [$copying]], self::NOW)->isSuccess());
    }

    /**
     * The walk reaches a file below a season folder that no scan indexed, and the folders
     * themselves, because a folder Sonarr just started a file in reads in use.
     */
    public function testFirstInUseFindsAFolderOrAFileAnywhereBelowTheTitle(): void
    {
        mkdir($this->dir . '/Season 01');
        $this->file('Season 01/E01.mkv', self::NOW - 4000);
        $arriving = $this->file('Season 01/E02.mkv', self::NOW);
        $launcher = $this->launcher($this->createStub(TaskHandler::class));

        self::assertNull($launcher->firstInUse($this->dir));

        $this->verdicts[$arriving] = FileUseVerdict::inUse('mtime', 'modified 0 s ago', FileUseCause::RecentModification);
        self::assertSame(self::slashes($arriving), self::slashes((string) $launcher->firstInUse($this->dir)));

        $this->verdicts[$this->dir . '/Season 01'] = FileUseVerdict::inUse('mtime', 'modified 0 s ago', FileUseCause::RecentModification);
        self::assertSame(self::slashes($this->dir . '/Season 01'), self::slashes((string) $launcher->firstInUse($this->dir)));

        $this->verdicts[$this->dir] = FileUseVerdict::inUse('mtime', 'modified 0 s ago', FileUseCause::RecentModification);
        self::assertSame($this->dir, $launcher->firstInUse($this->dir));
        self::assertNull($launcher->firstInUse($this->dir . '/Gone'));
    }

    private static function slashes(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    private function file(string $name, int $mtime): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, 'x');
        touch($path, $mtime);

        return $path;
    }

    private function launcher(TaskHandler $handler, bool $checkFileUse = true): MediaManagerRescanLauncher
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key === 'tasks.default_check_file_use' && $checkFileUse);
        $verdicts = &$this->verdicts;
        $probe = new class ($verdicts) implements FileUseProbe {
            /** @param array<string, FileUseVerdict> $verdicts */
            public function __construct(private array &$verdicts) {}

            public function probe(string $path): FileUseVerdict
            {
                foreach ($this->verdicts as $known => $verdict) {
                    if (str_replace('\\', '/', $known) === str_replace('\\', '/', $path)) {
                        return $verdict;
                    }
                }

                return FileUseVerdict::free('fake');
            }
        };

        return new MediaManagerRescanLauncher($handler, new TaskRegistry(), new FileUseInspector([$probe]), $config, new SpyLogger(), $this->holds->repository, new ResultHandler(new SpyLogger()));
    }
}

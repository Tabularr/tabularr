<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\RunningScanIntakeReader;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * A queued scan whose folders a running scan takes in at the end of its media info pass shows as
 * a line on that scan, "3 folders changed during the running scan", rather than as a Library Scan
 * of its own.
 */
final class RunningScanIntakeReaderTest extends TestCase
{
    use AssertsResults;

    private TaskRegistry $registry;

    private string $scanKey;

    protected function setUp(): void
    {
        $this->registry = new TaskRegistry();
        $this->scanKey = $this->registry->scanKeyFor('scan');
    }

    public function testAWatchScanInsideTheRunningScansScopeIsTakenIn(): void
    {
        $running = $this->job(1, 'running', 'manual', ['/media/Movies']);
        $watch = $this->job(2, 'queued', TaskQueueRepository::WATCH_TRIGGER, ['/media/Movies/A (2026)', '/media/Movies/B (2025)', '/media/Movies/C (2024)']);

        $intake = $this->reader()->read([$running, $watch]);

        self::assertTrue($intake->takesIn(2));
        self::assertSame(1, $intake->runningJobOf(2));
        self::assertSame('3 folders changed during the running scan', $intake->lineForRunningJob(1));
        self::assertSame('3 folders changed during the running scan', $intake->lineForQueuedJob(2));
        self::assertFalse($intake->takesIn(1));
    }

    public function testAScanOfEveryLibraryTakesInEveryWatchScanAndCountsOneFolderInTheSingular(): void
    {
        $running = $this->job(1, 'running', 'schedule', []);
        $watch = $this->job(2, 'queued', TaskQueueRepository::RECENT_CHANGES_TRIGGER, ['/media/Series/Show']);

        self::assertSame('1 folder changed during the running scan', $this->reader()->read([$running, $watch])->lineForRunningJob(1));
    }

    public function testAWatchScanWithAFolderOutsideTheScopeRunsAfterwardsAsItself(): void
    {
        $running = $this->job(1, 'running', 'manual', ['/media/Movies']);
        $watch = $this->job(2, 'queued', TaskQueueRepository::WATCH_TRIGGER, ['/media/Movies/A (2026)', '/media/Series/Show']);

        $intake = $this->reader()->read([$running, $watch]);

        self::assertFalse($intake->takesIn(2));
        self::assertSame('', $intake->lineForRunningJob(1));
    }

    public function testAScanPastItsMediaInfoPassTakesNothingIn(): void
    {
        $running = $this->job(1, 'running', 'manual', []);
        $watch = $this->job(2, 'queued', TaskQueueRepository::WATCH_TRIGGER, ['/media/Movies/A (2026)']);

        self::assertFalse($this->reader(StageState::Done)->read([$running, $watch])->takesIn(2));
        self::assertTrue($this->reader(StageState::Active)->read([$running, $watch])->takesIn(2));
    }

    public function testAForcedRefreshAndAManualScanAreLeftAlone(): void
    {
        $forced = $this->job(1, 'running', 'manual', [], ['scan_gates' => 'force-populate-mediainfo']);
        $watch = $this->job(2, 'queued', TaskQueueRepository::WATCH_TRIGGER, ['/media/Movies/A (2026)']);
        $manual = $this->job(3, 'queued', 'manual', ['/media/Movies/B (2025)']);

        $intake = $this->reader()->read([$forced, $watch, $manual]);

        self::assertFalse($intake->takesIn(2), 'a forced refresh does not take the queue');
        self::assertFalse($intake->takesIn(3));
    }

    /** A plain scan an import hook or a restore queued is taken in as a watch scan is. */
    public function testAScanAnImportHookOrARestoreQueuedIsTakenIn(): void
    {
        $running = $this->job(1, 'running', 'scan-all', ['/media/Series']);
        $hook = $this->job(2, 'queued', 'sonarr', ['/media/Series/A/E01.mkv', '/media/Series/B/E02.mkv'], ['scan_gates' => 'scan']);
        $restore = $this->job(3, 'queued', 'auto', ['/media/Series/C'], ['scan_gates' => 'scan']);

        $intake = $this->reader()->read([$running, $hook, $restore]);

        self::assertTrue($intake->takesIn(2));
        self::assertTrue($intake->takesIn(3));
        self::assertSame('3 folders changed during the running scan', $intake->lineForRunningJob(1));
    }

    /** A schedule's run and another kind of scan on the plain scan's key run as themselves. */
    public function testAScheduledRunAndAReReadMediaInfoRunAsThemselves(): void
    {
        $running = $this->job(1, 'running', 'manual', ['/media/Series']);
        $schedule = $this->job(2, 'queued', 'schedule', ['/media/Series']);
        $reread = $this->job(3, 'queued', 'auto', ['/media/Series/C'], ['scan_gates' => 'force-mediainfo']);

        $intake = $this->reader()->read([$running, $schedule, $reread]);

        self::assertFalse($intake->takesIn(2));
        self::assertFalse($intake->takesIn(3));
    }

    public function testAScanWhoseCancelWasAskedForTakesNothingIn(): void
    {
        $running = $this->job(1, 'running', 'manual', [], cancelRequested: true);
        $watch = $this->job(2, 'queued', TaskQueueRepository::WATCH_TRIGGER, ['/media/Movies/A (2026)']);

        self::assertFalse($this->reader()->read([$running, $watch])->takesIn(2));
    }

    /** A queued scan whose folders are its own, as a retry's are, runs as itself. */
    public function testAScanWhoseFoldersAreItsOwnRunsAsItself(): void
    {
        $running = $this->job(1, 'running', 'manual', ['/media/Series']);
        $own = $this->job(2, 'queued', 'auto', ['/media/Series/C'], ['scan_gates' => 'scan'], owed: false);

        self::assertFalse($this->reader()->read([$running, $own])->takesIn(2));
    }

    /**
     * Once the running scan has read the folders, a waiting scan with a folder written after the
     * read runs as itself, because the take leaves that folder to it, and one the read saw whole is
     * taken in.
     */
    public function testAWaitingScanWrittenAfterTheReadRunsAsItself(): void
    {
        $running = $this->job(1, 'running', 'manual', ['/media/Series'], ['scan_gates' => 'scan', TaskJob::OWED_READ_OPTION => 12]);
        $written = $this->job(2, 'queued', TaskQueueRepository::WATCH_TRIGGER, ['/media/Series/A']);
        $seen = $this->job(3, 'queued', TaskQueueRepository::WATCH_TRIGGER, ['/media/Series/B']);

        $intake = $this->reader(lastWrites: [2 => 13, 3 => 12])->read([$running, $written, $seen]);

        self::assertFalse($intake->takesIn(2));
        self::assertTrue($intake->takesIn(3));
    }

    /** @param array<int, int> $lastWrites the last write to each waiting scan's folders, by job id */
    private function reader(StageState $mediaInfo = StageState::Active, array $lastWrites = []): RunningScanIntakeReader
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('progressStages')->willReturn(Result::successWithObject(new StageSnapshot([
            new Stage('reconcile', 'Files', StageState::Done),
            new Stage('mediainfo', 'MediaInfo', $mediaInfo),
        ])));
        $logger = self::createStub(LoggerInterface::class);

        $owed = self::createStub(ScanFoldersOwedRepository::class);
        $owed->method('lastWritesOf')->willReturn(Result::successWithArray($lastWrites));

        return new RunningScanIntakeReader($this->registry, $jobs, self::createStub(LibraryRepository::class), new ResultHandler($logger), $owed);
    }

    /**
     * @param list<string> $paths
     * @param array<string, mixed> $options
     */
    private function job(int $id, string $status, string $trigger, array $paths, array $options = [], bool $cancelRequested = false, ?bool $owed = null): TaskJob
    {
        // A scan waiting in the queue holds its folders in the folders scans owe, as a launch leaves it, and a schedule's run holds its own.
        if ($owed ?? ($status === 'queued' && $trigger !== 'schedule')) {
            $options[TaskJob::OWED_FOLDERS_OPTION] = true;
        }

        return self::assertSucceeded(TaskJob::fromRow([
            'id' => $id,
            'task_key' => $this->scanKey,
            'status' => $status,
            'trigger_source' => $trigger,
            'target_paths_json' => Json::encodeValue($paths),
            'options_json' => Json::encodeValue($options === [] ? new \stdClass() : $options),
            'cancel_requested_at' => $cancelRequested ? '2026-11-21 10:00:00' : null,
        ]));
    }
}

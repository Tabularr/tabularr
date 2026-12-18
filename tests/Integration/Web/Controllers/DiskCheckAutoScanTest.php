<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Web\Controllers\MediaTableController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The scans Check Files on Disk queues, from the request to the jobs table.
 *
 * Every check of one file answers the same while nothing on disk changes, and an open table
 * checks again each time a scan finishes, so a scan that leaves a file as it was must not queue
 * the next one.
 */
final class DiskCheckAutoScanTest extends ControllerDatabaseTest
{
    /** The seeded file with nothing on disk. */
    private const int MISSING_FILE = 3;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->libraryPath . '/Example';
        $this->touchAgo($this->folder, 1200);
    }

    private function touchAgo(string $path, int $seconds): void
    {
        self::assertTrue(touch($path, time() - $seconds));
        clearstatcache();
    }

    /** Sends one check, runs the work it leaves for after the answer, and names the folders it queued. */
    private function check(int ...$fileIds): string
    {
        $before = $this->lastJobId();
        $response = $this->service(MediaTableController::class)
            ->diskCheck(new Request('POST', '/ui/media/disk-check', [], [], ['files' => array_values($fileIds)]));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        foreach ($response->afterSendWork() as $step) {
            $step();
        }

        $queued = [];
        $rows = $this->db->query('SELECT ' . TaskJobRepository::TARGET_PATHS_COLUMN . ' FROM jobs WHERE trigger_source = \'auto-missing\' AND id > ' . $before . ' ORDER BY id');
        self::assertNotFalse($rows);
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $folders = json_decode(RowCast::string($row['target_paths_json']), true, 512, JSON_THROW_ON_ERROR);
            $queued[] = implode(',', array_map(
                fn(string $folder): string => substr($folder, strlen($this->libraryPath)),
                Cast::toStringList($folders),
            ));
        }

        return implode(' | ', $queued);
    }

    private function lastJobId(): int
    {
        return RowCast::int($this->db->querySingle('SELECT COALESCE(MAX(id), 0) FROM jobs'));
    }

    /** Ends the last job, which started and ended that long ago. A job canceled in the queue never started. */
    private function endLastJob(string $status, int $startedAgo = 60, int $endedAgo = 30, bool $started = true): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "UPDATE jobs SET status = '%s', queued_at = '%s', started_at = %s, finished_at = '%s' WHERE id = %d",
            $status,
            DbClock::fromTimestamp(time() - $startedAgo),
            $started ? "'" . DbClock::fromTimestamp(time() - $startedAgo) . "'" : 'NULL',
            DbClock::fromTimestamp(time() - $endedAgo),
            $this->lastJobId(),
        )));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function endings(): iterable
    {
        yield 'completed, as over a dangling link or a refused deletion' => ['completed', true];
        yield 'completed with errors' => ['completed_with_errors', true];
        yield 'canceled while it ran' => ['canceled', true];
        yield 'canceled while it waited' => ['canceled', false];
        yield 'failed, as on a folder the scan refuses' => ['failed', true];
    }

    /** However an auto scan ended, a file it left as it was does not queue its folder again. */
    #[DataProvider('endings')]
    public function testAFileAnEndedScanLeftAsItWasQueuesOneScan(string $status, bool $started): void
    {
        self::assertSame('/Example', $this->check(self::MISSING_FILE));
        self::assertSame('', $this->check(self::MISSING_FILE), 'A check while the scan is queued queues nothing.');

        $this->endLastJob($status, started: $started);

        self::assertSame('', $this->check(self::MISSING_FILE));
        self::assertSame('', $this->check(self::MISSING_FILE), 'A reload or another tab asks the same.');
    }

    /** A scan of another folder ending does not free this one, as the latest failed scan alone did. */
    public function testALaterScanOfAnotherFolderDoesNotFreeThisOne(): void
    {
        self::assertSame('/Example', $this->check(self::MISSING_FILE));
        $this->endLastJob('failed', 600, 590);
        mkdir($this->libraryPath . '/Other');
        $this->touchAgo($this->libraryPath . '/Other', 1200);
        $this->seedFile(40, 1, $this->libraryPath . '/Other/gone.mkv');

        self::assertSame('/Other', $this->check(self::MISSING_FILE, 40));
        $this->endLastJob('completed');

        self::assertSame('', $this->check(self::MISSING_FILE, 40));
    }

    /** A file whose disk time is newer than the ended scan's start is scanned at once. */
    public function testAFileChangedAfterTheScanStartedQueuesAgain(): void
    {
        self::assertSame('/Example', $this->check(self::MISSING_FILE));
        $this->endLastJob('completed', 60);
        $this->touchAgo($this->folder . '/episode.mkv', 10);
        $this->touchAgo($this->folder, 1200);

        self::assertSame('/Example', $this->check(1));
    }

    /** A file changed before the ended scan started was read by it, so its time queues nothing. */
    public function testAFileChangedBeforeTheScanStartedQueuesNothing(): void
    {
        self::assertSame('/Example', $this->check(self::MISSING_FILE));
        $this->endLastJob('completed', 60);
        $this->touchAgo($this->folder . '/episode.mkv', 120);
        $this->touchAgo($this->folder, 1200);

        self::assertSame('', $this->check(1));
    }

    /** A date to come, from a wrong clock or a wrong file date, never reads as newer than the scan. */
    public function testAFileDatedInTheFutureQueuesOneScan(): void
    {
        $this->touchAgo($this->folder . '/episode.mkv', -86400);
        $this->touchAgo($this->folder, 1200);
        self::assertSame('/Example', $this->check(1));
        $this->endLastJob('completed');

        self::assertSame('', $this->check(1));
    }

    /** A deletion leaves the file no time, and its folder's own time says it is new. */
    public function testAFileDeletedAfterTheScanStartedQueuesAgain(): void
    {
        self::assertSame('/Example', $this->check(self::MISSING_FILE));
        $this->endLastJob('completed', 60);
        $this->touchAgo($this->folder, 10);

        self::assertSame('/Example', $this->check(self::MISSING_FILE));
    }

    /** A folder deleted whole has no time either, so the folder above it says whether it is new. */
    public function testAFolderDeletedAfterTheScanStartedQueuesAgain(): void
    {
        $season = $this->folder . '/Season 01';
        $this->seedFile(41, 1, $season . '/gone.mkv');
        self::assertSame('/Example/Season 01', $this->check(41));
        $this->endLastJob('completed', 60);
        self::assertSame('', $this->check(41), 'Gone before the scan started.');

        $this->touchAgo($this->folder, 10);
        self::assertSame('/Example/Season 01', $this->check(41));
    }

    /** A change in another folder queues that folder and leaves the covered one out. */
    public function testAChangeInAnotherFolderQueuesThatFolderAlone(): void
    {
        self::assertSame('/Example', $this->check(self::MISSING_FILE));
        $this->endLastJob('completed');
        mkdir($this->libraryPath . '/Other');
        $this->touchAgo($this->folder, 1200);
        $this->seedFile(42, 1, $this->libraryPath . '/Other/gone.mkv');

        self::assertSame('/Other', $this->check(self::MISSING_FILE, 42));
    }

    /** A failed scan holds its folder for an hour and any other ended scan for a day. */
    public function testAnEndedScanHoldsItsFolderForALimitedTime(): void
    {
        self::assertSame('/Example', $this->check(self::MISSING_FILE));
        $this->touchAgo($this->folder, 200_000);
        $this->endLastJob('failed', 3700, 3660);
        self::assertSame('/Example', $this->check(self::MISSING_FILE), 'A scan that failed an hour ago is tried again.');

        $this->endLastJob('completed', 7300, 7200);
        self::assertSame('', $this->check(self::MISSING_FILE));
        $this->endLastJob('completed', 86_500, 86_460);
        self::assertSame('/Example', $this->check(self::MISSING_FILE));
    }

    /** Only the auto scans of the same task hold a folder back. */
    public function testAPersonsScanOfTheFolderHoldsNothingBack(): void
    {
        self::assertSame('/Example', $this->check(self::MISSING_FILE));
        self::assertTrue($this->db->exec("UPDATE jobs SET trigger_source = 'manual' WHERE id = " . $this->lastJobId()));
        $this->endLastJob('completed');

        self::assertSame('/Example', $this->check(self::MISSING_FILE));
        self::assertSame(
            $this->service(TaskRegistry::class)->scanKeyFor('scan-and-update'),
            $this->db->querySingle('SELECT task_key FROM jobs WHERE id = ' . $this->lastJobId()),
        );
    }
}

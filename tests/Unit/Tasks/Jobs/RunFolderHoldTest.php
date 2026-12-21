<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Paths\TitlePathResolver;
use App\Library\ValueObjects\LeftFolder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\JobHeldFolderRepository;
use App\Tasks\Jobs\RunFolderHold;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Manage\MoveFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\TaskKeys;

/**
 * Mirrors: src/Tasks/Jobs/JobHeldFolderRepository.php
 * Mirrors: src/Tasks/Jobs/RunFolderHold.php
 *
 * The libraries are the folders `/tv` and `/anime`, and the folder of a title is the first one below.
 */
final class RunFolderHoldTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;

    private JobHeldFolderRepository $folders;

    private RunFolderHold $hold;

    private TaskRegistry $registry;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->registry = new TaskRegistry();
        $this->folders = new JobHeldFolderRepository($main, $logger, new SqliteRunnerFactory(), $this->registry);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static fn(string $path): string => preg_match('~^/(?:tv|anime)/[^/]+(?=/)~', $path, $found) === 1 && !str_ends_with($found[0], '/.') ? $found[0] : '');
        $titles->method('isTitleOrBelowPath')->willReturnCallback(static fn(string $path): bool => preg_match('~^/(?:tv|anime)/[^/]+~', $path) === 1);
        $this->hold = new RunFolderHold($this->folders, $titles, new ResultHandler($logger));
        foreach ([41 => MoveFiles::class, 42 => CopyFiles::class, 43 => MoveFiles::class] as $id => $task) {
            self::assertTrue($this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES ($id, '" . TaskKeys::of($task) . "', 'running')"));
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** A scan leaves a file or a folder anywhere in a title folder the run moves files in, and reads the title beside it. */
    public function testAScanLeavesTheTitleFoldersOfARunningMove(): void
    {
        $this->begin(41);
        $this->hold->beforeFileMove('/tv/Show/Season 1/a.mkv', '/anime/Show/Season 1/a.mkv');

        foreach (['/tv/Show/Season 1/b.mkv', '/tv/Show', '/anime/Show/Season 2'] as $path) {
            $left = self::assertSucceeded($this->folders->leave($path));
            self::assertInstanceOf(LeftFolder::class, $left, $path);
            self::assertSame([41, 'Move Files'], [$left->jobId, $left->task]);
        }
        self::assertNull($this->left('/tv/Show 2/a.mkv'));
        self::assertNull($this->left('/tv'));
    }

    /** A run that is over holds nothing, whether it finished, was stopped, or its worker was killed. */
    public function testARunThatIsOverHoldsNothing(): void
    {
        $this->begin(41);
        $this->hold->beforeFileMove('/tv/Show/a.mkv', '/tv/Show/b.mkv');
        self::assertSame([], self::assertSucceeded($this->folders->runsToSettle()));
        self::assertNotNull($this->left('/tv/Show/a.mkv'));

        self::assertTrue($this->db->exec("UPDATE jobs SET status = 'failed' WHERE id = 41"));

        self::assertNull($this->left('/tv/Show/a.mkv'));
        self::assertSame([41], self::assertSucceeded($this->folders->runsToSettle()));
        self::assertSame(['/tv/Show'], self::assertSucceeded($this->folders->release(41)), 'A scan is owed the folder it left.');
        self::assertSame(1, self::assertSucceeded($this->folders->forgetReleased(41)));
        self::assertSame([], self::assertSucceeded($this->folders->runsToSettle()));
    }

    /**
     * A move stopped before it held a folder, or after its folders were released, still owes Sonarr and
     * Radarr the titles it moved whole, so the duty settles it once it is over, and not while it runs.
     */
    public function testAStoppedMoveThatHoldsNoFolderIsStillSettled(): void
    {
        $this->begin(41);
        self::assertTrue($this->db->exec("INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq) VALUES ('stopped-move', '', 41, '', '2026-12-20 10:00:00', 1)"));
        self::assertSame([], self::assertSucceeded($this->folders->runsToSettle()));

        self::assertTrue($this->db->exec("UPDATE jobs SET status = 'canceled' WHERE id = 41"));

        self::assertSame([41], self::assertSucceeded($this->folders->runsToSettle()));
    }

    /** A folder no scan met is owed no scan. */
    public function testAFolderNoScanMetIsOwedNoScan(): void
    {
        $this->begin(41);
        $this->hold->beforeFileMove('/tv/Show/a.mkv', '/tv/Show/b.mkv');

        self::assertSame([], self::assertSucceeded($this->folders->release(41)));
    }

    /** Two runs can hold one folder, and a scan leaves it until both are done with it. */
    public function testAFolderTwoRunsHoldIsLeftUntilBothAreDone(): void
    {
        self::assertSucceeded($this->folders->hold(41, '/tv/Show'));
        self::assertSucceeded($this->folders->hold(43, '/tv/Show'));

        self::assertSame(41, $this->left('/tv/Show/a.mkv'));
        self::assertSame(['/tv/Show'], self::assertSucceeded($this->folders->release(41, '/tv/Show')));
        self::assertSame(43, $this->left('/tv/Show/a.mkv'));
        self::assertSame(['/tv/Show'], self::assertSucceeded($this->folders->release(43)));
        self::assertNull($this->left('/tv/Show/a.mkv'));
    }

    /** A copy leaves every file where it is, so a scan reads the folders it copies from and to. */
    public function testACopyHoldsNoFolder(): void
    {
        $this->begin(42);
        $this->hold->beforeFileMove('/tv/Show/a.mkv', '/anime/Show/a.mkv');
        $this->hold->beforeFolderMove('/tv/Show', '/anime/Show');
        $this->hold->holdTitle('/tv/Show');

        self::assertNull($this->left('/tv/Show/a.mkv'));
        self::assertNull($this->left('/anime/Show/a.mkv'));
    }

    /** A title whose files stay in its folder is released once it is done, and one whose folder changes at the run's end. */
    public function testOnlyATitleThatKeepsItsFolderIsDoneBeforeTheRunEnds(): void
    {
        $this->begin(41);
        $this->hold->beforeFileMove('/tv/Renamed/a.mkv', '/tv/Renamed/b.mkv');
        $this->hold->beforeFileMove('/tv/Moved/a.mkv', '/anime/Moved/a.mkv');
        $this->hold->beforeFolderMove('/tv/Show', '/tv/Show (2020)');

        self::assertSame('/tv/Renamed', $this->hold->finishedTitle('/tv/Renamed'));
        foreach (['/tv/Moved', '/anime/Moved', '/tv/Show', '/tv/Show (2020)', '/tv/Never touched'] as $title) {
            self::assertNull($this->hold->finishedTitle($title), $title);
        }
        $this->hold->end();
        self::assertNull($this->hold->finishedTitle('/tv/Moved'));
    }

    /**
     * Each move of a run whose task moves or renames files reaches the notifier before the disk
     * changes, with whether Sonarr or Radarr makes it, and a run that copies tells it nothing.
     */
    public function testAMoveReachesTheNotifierBeforeTheDiskChanges(): void
    {
        $notifier = $this->createMock(\App\MediaServer\Notify\MediaServerNotifier::class);
        $notifier->expects(self::exactly(2))->method('movingFiles')->willReturnCallback(static function (string $source, string $destination, bool $isFolder, bool $byMediaManager): void {
            self::assertContains([$source, $destination, $isFolder, $byMediaManager], [
                ['/tv/Show/e1.mkv', '/anime/Show/e1.mkv', false, false],
                ['/tv/Other', '/anime/Other', true, true],
            ]);
        });
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturn('');
        $hold = new RunFolderHold($this->folders, $titles, new ResultHandler(self::createStub(LoggerInterface::class)), $notifier);
        foreach ([41 => true, 42 => false] as $job => $tells) {
            $definition = $this->registry->get(RowCast::string($this->db->querySingle('SELECT task_key FROM jobs WHERE id = ' . $job)));
            self::assertNotNull($definition);
            $hold->begin($job, $definition);
            $hold->beforeFileMove('/tv/Show/e1.mkv', '/anime/Show/e1.mkv');
            $hold->beforeFileMove(null, '/anime/Show/e2.mkv');
            $hold->beforeFolderMove('/tv/Other', '/anime/Other', byMediaManager: true);
            $hold->end();
            $hold->beforeFileMove('/tv/Late/e1.mkv', '/anime/Late/e1.mkv');
        }
    }

    /**
     * The moves a batch writes down ahead reach the notifier once, for a run whose task moves files, and
     * hold no folder, because each file holds its own as it moves.
     */
    public function testTheMovesOfABatchReachTheNotifierOnceAndHoldNothing(): void
    {
        $moves = [['/tv/Show/e1.mkv', '/anime/Show/e1.mkv'], ['/tv/Show/e2.mkv', '/anime/Show/e2.mkv']];
        $notifier = $this->createMock(\App\MediaServer\Notify\MediaServerNotifier::class);
        $notifier->expects(self::once())->method('movingFilesAhead')->with($moves);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static fn(string $path): string => preg_match('~^/(?:tv|anime)/[^/]+(?=/)~', $path, $found) === 1 ? $found[0] : '');
        $hold = new RunFolderHold($this->folders, $titles, new ResultHandler(self::createStub(LoggerInterface::class)), $notifier);
        foreach ([41, 42] as $job) {
            $definition = $this->registry->get(RowCast::string($this->db->querySingle('SELECT task_key FROM jobs WHERE id = ' . $job)));
            self::assertNotNull($definition);
            $hold->begin($job, $definition);
            $hold->beforeFileMovesAhead($moves);
            self::assertNull($this->left('/tv/Show/e3.mkv'), 'no folder is held');
            $hold->end();
        }
        $hold->beforeFileMovesAhead($moves);
    }

    private function begin(int $job): void
    {
        $definition = $this->registry->get(RowCast::string($this->db->querySingle('SELECT task_key FROM jobs WHERE id = ' . $job)));
        self::assertNotNull($definition);
        $this->hold->begin($job, $definition);
    }

    /** The run whose folder holds the path, or null. */
    private function left(string $path): ?int
    {
        $left = self::assertSucceeded($this->folders->leave($path));

        return $left instanceof LeftFolder ? $left->jobId : null;
    }
}

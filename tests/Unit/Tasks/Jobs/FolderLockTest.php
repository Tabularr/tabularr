<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\SameFileOnDisk;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\PathHolds;
use App\Tasks\Jobs\RunReach;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Jobs\WholeLibraryFolders;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Convert\RemoveImageTracks;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use App\Tasks\User\Rename\SyncTitleFolderName;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FakeSameFileOnDisk;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A lock on a folder holds every file and folder under it, and a lock on a file waits for a lock on
 * any folder above it. Every question is asked twice: of the claim, which reads the locks in the
 * database and decides, and of {@see PathHolds}, which the queue and the Tasks page read first. The
 * two must agree wherever names are compared exactly.
 */
final class FolderLockTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $dbPath = '';
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->dbPath = $this->createTemporaryDirectory('folder-lock') . '/library.db';
        $this->db = new SqliteConnection($this->dbPath);
        $this->db->enableExceptions(true);
        $this->db->exec("CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, task_key TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'queued', percent INTEGER NOT NULL DEFAULT 0,
            target_count INTEGER NOT NULL DEFAULT 0, trigger_source TEXT NOT NULL DEFAULT 'manual', origin TEXT NOT NULL DEFAULT '',
            writer_handover INTEGER NOT NULL DEFAULT 0, not_before TEXT, target_summary TEXT, reviewed_at TEXT, review_source TEXT, retry_of_job_id INTEGER, real_run_of_job_id INTEGER, current_media_file_id INTEGER,
            schedule_id INTEGER,
            latest_log_line TEXT, error_message TEXT, failure_cause TEXT,
            result_total INTEGER NOT NULL DEFAULT 0, result_processed INTEGER NOT NULL DEFAULT 0,
            result_succeeded INTEGER NOT NULL DEFAULT 0, result_failed INTEGER NOT NULL DEFAULT 0,
            result_skipped INTEGER NOT NULL DEFAULT 0, result_deferred INTEGER NOT NULL DEFAULT 0, result_completed INTEGER NOT NULL DEFAULT 0,
            result_found INTEGER NOT NULL DEFAULT 0,
            scope_file_count INTEGER NOT NULL DEFAULT 0,
            result_evaluated INTEGER NOT NULL DEFAULT 0,
            result_changed INTEGER NOT NULL DEFAULT 0,
            result_matched INTEGER NOT NULL DEFAULT 0,
            result_would_change INTEGER NOT NULL DEFAULT 0,
            deadline_clock INTEGER, deadline_reason TEXT,
            options_json TEXT NOT NULL DEFAULT '{}', options_version INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0, result_columns_json TEXT, result_snapshot_json TEXT, worker_pid INTEGER, worker_start_mark TEXT NOT NULL DEFAULT '',
            launcher_pid INTEGER NOT NULL DEFAULT 0, launcher_start_mark TEXT NOT NULL DEFAULT '', launch_retries INTEGER NOT NULL DEFAULT 0, report_unit TEXT NOT NULL DEFAULT 'file', unit_counts_json TEXT, message_is_failure_count INTEGER NOT NULL DEFAULT 0,
            cancel_requested_at TEXT, canceled_at TEXT,
            queued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, started_at TEXT, finished_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        StoredRuns::open($this->db);
        // The folders waiting scans owe, which every read of a job's target paths names.
        foreach (\App\Core\Database\Schema\CurrentSchema::owedWorkStatements() as $statement) {
            $this->db->exec($statement);
        }
        $this->db->exec('CREATE TABLE job_path_locks (path TEXT NOT NULL PRIMARY KEY, job_id INTEGER NOT NULL, worker_pid INTEGER NOT NULL DEFAULT 0, created_at TEXT)');
        $this->db->exec('CREATE INDEX idx_job_path_locks_job ON job_path_locks(job_id)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * @param list<string> $held The paths the running job holds.
     * @param list<string> $wanted The paths the queued job needs.
     */
    #[DataProvider('pairs')]
    public function testWhichRunsTakeTurns(array $held, array $wanted, bool $waits): void
    {
        foreach ([[$held, $wanted], [$wanted, $held]] as [$first, $second]) {
            self::assertSame(!$waits, $this->claims(HostPlatform::Linux, $first, $second));

            $holds = new PathHolds();
            $holds->hold(1, $first, RunReach::ofEverything());
            self::assertSame($waits ? 1 : null, $holds->holderOf($second, RunReach::ofEverything()));
        }
    }

    /** @return array<string, array{list<string>, list<string>, bool}> */
    public static function pairs(): array
    {
        return [
            'a file in the folder'               => [['/tv/Show'], ['/tv/Show/Season 1/a.mkv'], true],
            'a season of the folder'             => [['/tv/Show'], ['/tv/Show/Season 1'], true],
            'a folder named with a slash'        => [['/tv/Show/'], ['/tv/Show/a.mkv'], true],
            'a whole library'                    => [['/tv'], ['/tv/Show/Season 1/a.mkv'], true],
            'a folder whose name begins alike'   => [['/tv/Show'], ['/tv/Show 2/a.mkv'], false],
            'a folder whose name goes on with 0' => [['/tv/Show'], ['/tv/Show0/a.mkv'], false],
            'a file beside the folder'           => [['/tv/Show/Season 1'], ['/tv/Show/a.mkv'], false],
            'two files of one folder'            => [['/tv/Show/a.mkv'], ['/tv/Show/b.mkv'], false],
            'the second of two paths'            => [['/tv/Other', '/tv/Show'], ['/movies/a.mkv', '/tv/Show/a.mkv'], true],
            'two libraries'                      => [['/tv'], ['/tv-kids/Show/a.mkv'], false],
            'a drive'                            => [['C:/tv/Show'], ['C:/tv/Show/a.mkv'], true],
            'two drives'                         => [['C:/tv/Show'], ['D:/tv/Show/a.mkv'], false],
            'a network share'                    => [['\\\\nas\\tv'], ['//nas/tv/Show/a.mkv'], true],
            'two network shares'                 => [['//nas/tv'], ['//nas/tv2/Show/a.mkv'], false],
        ];
    }

    /** A dry run changes nothing, so it takes turns only on its own path, as it did before folders held what is under them. */
    public function testADryRunTakesTurnsOnlyOnItsOwnPath(): void
    {
        foreach ([[true, false], [false, true], [true, true]] as [$heldIsDry, $wantedIsDry]) {
            self::assertTrue($this->claims(HostPlatform::Linux, ['/tv/Show'], ['/tv/Show/a.mkv'], $heldIsDry, $wantedIsDry));
            self::assertTrue($this->claims(HostPlatform::Linux, ['/tv/Show/a.mkv'], ['/tv/Show'], $heldIsDry, $wantedIsDry));
            self::assertFalse($this->claims(HostPlatform::Linux, ['/tv/Show/a.mkv'], ['/tv/Show/a.mkv'], $heldIsDry, $wantedIsDry));
        }
        $dry = RunReach::of((new TaskRegistry())->get(TaskKeys::of(RenameFromMediaInfo::class)), ['dry_run' => true], WholeLibraryFolders::of([]));
        $holds = new PathHolds();
        $holds->hold(1, ['/tv/Show'], $dry);
        self::assertNull($holds->holderOf(['/tv/Show/a.mkv'], RunReach::ofEverything()));
        self::assertSame(1, $holds->holderOf(['/tv/Show'], $dry));
    }

    /**
     * A run on a whole library holds what is in it only when its task renames, moves, or deletes
     * the files it is given. Any other run on a library runs beside the runs on what is in it, and
     * on a smaller folder every run takes turns with them.
     *
     * @param class-string $heldTask
     * @param list<string> $held
     * @param class-string $wantedTask
     * @param list<string> $wanted
     */
    #[DataProvider('libraryPairs')]
    public function testARunOnAWholeLibraryHoldsWhatIsInItOnlyWhenItsTaskMovesFiles(string $heldTask, array $held, string $wantedTask, array $wanted, bool $waits): void
    {
        $libraries = WholeLibraryFolders::of(['/media/tv', '/media/movies']);
        $registry = new TaskRegistry();
        foreach ([HostPlatform::Linux, HostPlatform::Windows] as $host) {
            foreach ([[$heldTask, $held, $wantedTask, $wanted], [$wantedTask, $wanted, $heldTask, $held]] as [$firstTask, $first, $secondTask, $second]) {
                $this->reset();
                $repo = $this->repo($host);
                $firstReach = RunReach::of($registry->get(TaskKeys::of($firstTask)), [], $libraries);
                $secondReach = RunReach::of($registry->get(TaskKeys::of($secondTask)), [], $libraries);
                $this->job(1, $firstTask, 'queued', $first);
                $this->job(2, $secondTask, 'queued', $second);
                self::assertTrue(self::assertSucceeded($repo->claimQueuedJobWithPathLocks(1, (int) getmypid(), $first, [], null, $firstReach)));
                self::assertSame(!$waits, self::assertSucceeded($repo->claimQueuedJobWithPathLocks(2, (int) getmypid(), $second, [], null, $secondReach)), $host->name);

                $holds = self::assertSucceeded($repo->runningPathHolds([TaskKeys::of($firstTask)], $libraries));
                self::assertSame($waits ? 1 : null, $holds->holderOf($second, $secondReach), $host->name);
            }
        }
    }

    /** @return array<string, array{class-string, list<string>, class-string, list<string>, bool}> */
    public static function libraryPairs(): array
    {
        $file = ['/media/tv/Show/Season 1/a.mkv'];

        return [
            'a conversion of a library and a file in it'           => [ConvertToMkv::class, ['/media/tv'], CleanSubtitleFiles::class, $file, false],
            'a conversion of a library and the rename of a folder' => [ConvertToMkv::class, ['/media/tv'], SyncTitleFolderName::class, ['/media/tv/Show'], false],
            'a conversion of the folder of two libraries'          => [ConvertToMkv::class, ['/media'], CleanSubtitleFiles::class, $file, false],
            'a conversion of a library, its path with a slash'     => [ConvertToMkv::class, ['/media/tv/'], CleanSubtitleFiles::class, $file, false],
            'a rename of a library and a file in it'               => [RenameFromMediaInfo::class, ['/media/tv'], CleanSubtitleFiles::class, $file, true],
            'a move of a library and a file in it'                 => [MoveFiles::class, ['/media/tv'], CleanSubtitleFiles::class, $file, true],
            'a rename of the folder of two libraries'              => [RenameFromMediaInfo::class, ['/media'], CleanSubtitleFiles::class, $file, true],
            'a rename of both libraries and a conversion of one'   => [RenameFromMediaInfo::class, ['/media'], ConvertToMkv::class, ['/media/tv'], true],
            'two conversions, of both libraries and of one'        => [ConvertToMkv::class, ['/media'], CleanSubtitleFiles::class, ['/media/tv'], false],
            'two runs on one library'                              => [ConvertToMkv::class, ['/media/tv'], CleanSubtitleFiles::class, ['/media/tv'], true],
            'a conversion of a title folder and a file in it'      => [ConvertToMkv::class, ['/media/tv/Show'], CleanSubtitleFiles::class, $file, true],
            'a library and a title folder, and a file in the title folder' => [ConvertToMkv::class, ['/media/movies', '/media/tv/Show'], CleanSubtitleFiles::class, $file, true],
            'a folder outside every library'                       => [ConvertToMkv::class, ['/media/new'], CleanSubtitleFiles::class, ['/media/new/a.mkv'], true],
        ];
    }

    /**
     * A run over every library names no folder, so a task that renames, moves, or deletes holds the
     * folder of every library, and any other task holds nothing, as it does on one library.
     */
    public function testARunOverEveryLibraryHoldsThemAllWhenItsTaskMovesFiles(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, RenameFromMediaInfo::class, 'queued', [], options: ['run_all' => true]);
        $this->job(2, CleanSubtitleFiles::class, 'queued', ['/tv/Show/a.mkv']);
        self::assertSame(1, $this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid())?->id);
        self::assertNull($this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid()));
        $this->end(1);
        self::assertSame(2, $this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid())?->id);

        $this->job(3, ConvertToMkv::class, 'queued', [], options: ['run_all' => true]);
        self::assertSame(3, $this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid())?->id);
    }

    /** A long conversion of a library holds back no import, whether it is at work or waits its turn. */
    public function testAConversionOfALibraryHoldsBackNoSmallRun(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, ConvertToMkv::class, 'running', ['/tv'], getmypid() ?: 0);
        $this->job(2, RemoveImageTracks::class, 'queued', ['/tv']);
        $this->job(3, CleanSubtitleFiles::class, 'queued', ['/tv/Show/a.mkv']);

        self::assertSame(3, $this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid())?->id);
        self::assertNull($this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid()), 'Two runs on one library take turns.');
    }

    /**
     * Where the host folds case, two spellings of a folder are one when the disk says so, as two
     * spellings of a file are. Where it does not, they are two folders.
     */
    public function testTwoSpellingsOfAFolderFollowTheRuleOfAFile(): void
    {
        $held = ['C:/tv/Show'];
        $wanted = ['C:/TV/SHOW/Season 1/a.mkv'];
        self::assertTrue($this->claims(HostPlatform::Linux, $held, $wanted), 'Two folders on Linux.');
        self::assertFalse($this->claims(HostPlatform::Windows, $held, $wanted), 'A disk that gives no answer counts them as one.');

        $one = new FakeSameFileOnDisk(HostPlatform::Windows, ['C:/tv/Show' => '7:1', 'C:/TV/SHOW' => '7:1']);
        self::assertFalse($this->claims($one, $held, $wanted));
        self::assertFalse($this->claims($one, $wanted, $held));
        $two = new FakeSameFileOnDisk(HostPlatform::Windows, ['C:/tv/Show' => '7:1', 'C:/TV/SHOW' => '7:2']);
        self::assertTrue($this->claims($two, $held, $wanted), 'A folder Windows was told to compare exactly.');
        self::assertTrue($this->claims($two, $wanted, $held));
    }

    /** A lock a job that ended left on a folder holds nothing under it. */
    public function testTheLockOfAnEndedJobHoldsNothing(): void
    {
        $this->reset();
        $this->job(1, RenameFromMediaInfo::class, 'failed', ['/tv/Show']);
        $this->db->exec("INSERT INTO job_path_locks (path, job_id) VALUES ('/tv/Show', 1)");
        $this->job(2, CleanSubtitleFiles::class, 'queued', ['/tv/Show/a.mkv']);

        self::assertTrue(self::assertSucceeded($this->repo(HostPlatform::Linux)->claimQueuedJobWithPathLocks(2, (int) getmypid(), ['/tv/Show/a.mkv'])));
    }

    /**
     * A rename of a whole library waits for the small runs at work in it and not for those that
     * arrive after it, which wait for it. Without its turn it would wait for as long as imports
     * keep arriving.
     */
    public function testARunOnALibraryIsNotHeldBackByAStreamOfSmallRuns(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, CleanSubtitleFiles::class, 'running', ['/tv/Show/1.mkv'], getmypid() ?: 0);
        $this->job(2, RenameFromMediaInfo::class, 'queued', ['/tv']);
        $started = [];
        for ($import = 3; $import < 40; $import++) {
            $this->job($import, CleanSubtitleFiles::class, 'queued', ['/tv/Show/' . $import . '.mkv']);
            if ($import === 5) {
                $this->end(1);
            }
            while (($job = $this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid())) !== null) {
                $started[] = $job->id;
            }
        }
        self::assertSame([2], $started, 'The library run started as soon as the one before it ended, and the rest wait for it.');

        $this->end(2);
        self::assertSame(3, $this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid())?->id);
    }

    /**
     * A waiting run gives up its turn while a run it waits for has been at work for ten minutes,
     * because a conversion of hours would otherwise keep every import of the library waiting with
     * it. A run it waits for that is younger keeps the turn, and so does one that has not begun.
     */
    public function testALaterRunGoesAheadOnceTheRunAWaitingOneWaitsForHasRunForTenMinutes(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, ConvertToMkv::class, 'running', ['/tv/Show/Season 1'], getmypid() ?: 0);
        $this->job(2, RenameFromMediaInfo::class, 'queued', ['/tv']);
        $this->job(3, CleanSubtitleFiles::class, 'queued', ['/tv/Other/a.mkv']);
        $this->job(4, CleanSubtitleFiles::class, 'queued', ['/tv/Show/Season 1/b.mkv']);
        self::assertNull($this->next($repo), 'A run that has no start yet is a new one.');

        $this->startedAgo(1, SettingsRegistry::QUEUE_TURN_YIELD_SECONDS - 5);
        self::assertNull($this->next($repo), 'The rename keeps its turn until the ten minutes are over.');

        $this->startedAgo(1, SettingsRegistry::QUEUE_TURN_YIELD_SECONDS);
        self::assertSame(3, $this->next($repo));
        self::assertNull($this->next($repo), 'Neither the rename nor a run on a file of the season starts beside the conversion.');

        $this->end(1);
        $this->startedAgo(3, 5);
        self::assertNull($this->next($repo), 'The rename waits for the short run alone now, so it has its turn again.');
        $this->end(3);
        self::assertSame(2, $this->next($repo), 'It starts as soon as nothing at work holds its files.');
        self::assertNull($this->next($repo));
    }

    /** A run that waits for another waiting run waits its turn too, and goes ahead of it when that one gives up its turn. */
    public function testAWaitingRunBehindOneThatGaveUpItsTurnKeepsItsOwnPlace(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, ConvertToMkv::class, 'running', ['/tv/Show/a.mkv'], getmypid() ?: 0);
        $this->startedAgo(1, SettingsRegistry::QUEUE_TURN_YIELD_SECONDS + 60);
        $this->job(2, MoveFiles::class, 'running', ['/tv/Other/b.mkv'], getmypid() ?: 0);
        $this->startedAgo(2, 30);
        $this->job(3, RenameFromMediaInfo::class, 'queued', ['/tv']);
        $this->job(4, CleanSubtitleFiles::class, 'queued', ['/tv/Other']);
        $this->job(5, CleanSubtitleFiles::class, 'queued', ['/tv/Other/c.mkv']);
        $this->job(6, CleanSubtitleFiles::class, 'queued', ['/tv/Third/d.mkv']);

        self::assertSame(6, $this->next($repo), 'The run on the folder waits for a short one, so the run on its file waits behind it.');
        $this->end(2);
        self::assertSame(4, $this->next($repo));
    }

    /**
     * A conversion never goes ahead of a waiting run on its files, also once that one gave up its
     * turn, because conversions that start one after another would keep it waiting for as long as
     * their whole line takes. Every other run goes ahead of both, and a conversion of other files
     * starts as it always did.
     */
    public function testAConversionNeverGoesAheadOfAWaitingRunOnItsFiles(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, ConvertToMkv::class, 'running', ['/tv/Show/a.mp4'], getmypid() ?: 0);
        $this->startedAgo(1, SettingsRegistry::QUEUE_TURN_YIELD_SECONDS + 60);
        $this->job(2, RenameFromMediaInfo::class, 'queued', ['/tv']);
        $this->job(3, ConvertToMkv::class, 'queued', ['/tv/Show/b.mp4']);
        $this->job(4, ConvertToMp4::class, 'queued', ['/tv/Other/c.mkv']);
        $this->job(5, ConvertToMkv::class, 'queued', ['/movies/d.mp4']);
        $this->job(6, MoveFiles::class, 'queued', ['/tv/Third/e.mkv']);
        $this->job(7, CleanSubtitleFiles::class, 'queued', ['/tv/Show/b.mp4']);

        self::assertSame(5, $this->next($repo), 'A conversion of a movie is held back by nothing.');
        self::assertSame(6, $this->next($repo));
        self::assertSame(7, $this->next($repo), 'A conversion that waits holds back no other run on its file.');
        self::assertNull($this->next($repo), 'Neither conversion in the library starts.');

        $this->end(1);
        self::assertNull($this->next($repo));
        $this->end(6);
        $this->end(7);
        self::assertSame(2, $this->next($repo), 'The rename starts as soon as nothing at work holds its files.');
        self::assertNull($this->next($repo));
        $this->end(2);
        self::assertSame(3, $this->next($repo));
        self::assertSame(4, $this->next($repo));
    }

    /**
     * A rename of one library that waits behind a long conversion, a conversion in another library,
     * and a conversion that covers both: each starts once what it waits for ends, the rename before
     * the conversion that covers its library, and no run waits for one queued after it.
     */
    public function testARenameOfOneLibraryAndConversionsOfTwoEachStartInTurn(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, ConvertToMkv::class, 'running', ['/tv/Show/a.mp4'], getmypid() ?: 0);
        $this->startedAgo(1, SettingsRegistry::QUEUE_TURN_YIELD_SECONDS + 60);
        $this->job(2, RenameFromMediaInfo::class, 'queued', ['/tv']);
        $this->job(3, ConvertToMkv::class, 'queued', ['/tv/Show/b.mp4', '/movies/Film/c.mp4']);
        $this->job(4, ConvertToMp4::class, 'queued', ['/movies/Film/c.mp4']);
        $this->job(5, ConvertToMkv::class, 'queued', ['/movies/Other/d.mp4']);

        self::assertSame(5, $this->next($repo), 'A conversion of other movies is held back by nothing.');
        self::assertNull($this->next($repo), 'The conversion of both libraries stays behind the rename, and the conversion of its movie behind it.');
        $this->end(1);
        self::assertSame(2, $this->next($repo));
        self::assertNull($this->next($repo));
        $this->end(2);
        self::assertSame(3, $this->next($repo));
        self::assertNull($this->next($repo));
        $this->end(3);
        self::assertSame(4, $this->next($repo));
    }

    /** A conversion that waits for a short run too gives its turn up with the run before it, so a later import is not kept behind both. */
    public function testAConversionBehindARunThatGaveUpItsTurnHoldsBackNoImport(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, ConvertToMkv::class, 'running', ['/tv/Show/a.mp4'], getmypid() ?: 0);
        $this->startedAgo(1, SettingsRegistry::QUEUE_TURN_YIELD_SECONDS + 60);
        $this->job(2, MoveFiles::class, 'running', ['/tv/Other/b.mkv'], getmypid() ?: 0);
        $this->startedAgo(2, 30);
        $this->job(3, RenameFromMediaInfo::class, 'queued', ['/tv']);
        $this->job(4, ConvertToMkv::class, 'queued', ['/tv/Other']);
        $this->job(5, CleanSubtitleFiles::class, 'queued', ['/tv/Other/c.mkv']);

        self::assertSame(5, $this->next($repo));
    }

    /** A run that waits for its own task's limit holds no turn, so it keeps nothing else from starting. */
    public function testARunThatWaitsForItsTasksLimitHoldsNothing(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, RenameFromMediaInfo::class, 'running', ['/movies/a.mkv'], getmypid() ?: 0);
        $this->job(2, RenameFromMediaInfo::class, 'queued', ['/tv']);
        $this->job(3, CleanSubtitleFiles::class, 'queued', ['/tv/Show/a.mkv']);

        self::assertSame(3, $this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid())?->id);
    }

    /**
     * Two runs that each hold what the other needs next start one after the other, the older first.
     * The third is a move of the library, because a run that only edits files in a library waits for none of them.
     */
    public function testRunsThatOverlapEachOtherAllEnd(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, RenameFromMediaInfo::class, 'queued', ['/tv/A', '/tv/B/b.mkv']);
        $this->job(2, ConvertToMkv::class, 'queued', ['/tv/B', '/tv/A/a.mkv']);
        $this->job(3, MoveFiles::class, 'queued', ['/tv']);
        $this->job(4, ConvertToMkv::class, 'queued', ['/tv/B/c.mkv']);
        $order = [];
        while (($job = $this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid())) !== null) {
            self::assertNull($this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid()), 'Every other run overlaps it.');
            $order[] = $job->id;
            $this->end($job->id);
        }

        self::assertSame([1, 2, 3, 4], $order);
    }

    /** A task that only reads or makes new files runs beside a run on its folder, as before. */
    public function testAFileSafeTaskRunsBesideARunOnItsFolder(): void
    {
        $repo = $this->repo(HostPlatform::Linux);
        $this->job(1, RenameFromMediaInfo::class, 'running', ['/tv/Show'], getmypid() ?: 0);
        $this->job(2, ExtractSubtitles::class, 'queued', ['/tv/Show/a.mkv']);

        self::assertSame(2, $this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid())?->id);
    }

    /**
     * Whether a queued run on `$wanted` claims its paths while a live run holds `$held`.
     *
     * @param list<string> $held
     * @param list<string> $wanted
     */
    private function claims(HostPlatform|SameFileOnDisk $host, array $held, array $wanted, bool $heldIsDry = false, bool $wantedIsDry = false): bool
    {
        $this->reset();
        $repo = $this->repo($host);
        $this->job(1, RenameFromMediaInfo::class, 'queued', $held, 0, $heldIsDry);
        self::assertTrue(self::assertSucceeded($repo->claimQueuedJobWithPathLocks(1, (int) getmypid(), $held, [], null, $this->reach(RenameFromMediaInfo::class, $heldIsDry))));
        $this->job(2, CleanSubtitleFiles::class, 'queued', $wanted, 0, $wantedIsDry);

        return self::assertSucceeded($repo->claimQueuedJobWithPathLocks(2, (int) getmypid(), $wanted, [], null, $this->reach(CleanSubtitleFiles::class, $wantedIsDry)));
    }

    /** @param class-string $task */
    private function reach(string $task, bool $dry): RunReach
    {
        return RunReach::of((new TaskRegistry())->get(TaskKeys::of($task)), $dry ? ['dry_run' => true] : [], WholeLibraryFolders::of([]));
    }

    private function reset(): void
    {
        $this->db->exec('DELETE FROM job_path_locks');
        $this->db->exec('DELETE FROM jobs');
    }

    /**
     * @param list<string> $paths
     * @param array<string, mixed> $options
     */
    private function job(int $id, string $task, string $status, array $paths, int $pid = 0, bool $dry = false, array $options = []): void
    {
        StoredRuns::open($this->db);
        $stmt = $this->db->prepare('INSERT INTO stored_runs (id, task_key, status, target_paths_json, worker_pid, options_json) VALUES (:id, :task, :status, :paths, :pid, :options)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':task', TaskKeys::of($task), SQLITE3_TEXT);
        $stmt->bindValue(':status', $status, SQLITE3_TEXT);
        $stmt->bindValue(':paths', json_encode($paths, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        $stmt->bindValue(':pid', $pid, SQLITE3_INTEGER);
        $stmt->bindValue(':options', json_encode((object) ($dry ? ['dry_run' => true] : $options), JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
    }

    private function next(TaskQueueRepository $repo): ?int
    {
        return $this->gate($repo)->claimNextEligible($this->allKeys(), (int) getmypid())?->id;
    }

    private function startedAgo(int $id, int $seconds): void
    {
        $this->db->exec("UPDATE jobs SET started_at = '" . DbClock::fromTimestamp(time() - $seconds) . "' WHERE id = $id");
    }

    private function end(int $id): void
    {
        $this->db->exec("UPDATE jobs SET status = 'completed' WHERE id = $id");
        $this->db->exec("DELETE FROM job_path_locks WHERE job_id = $id");
    }

    /** @return string[] */
    private function allKeys(): array
    {
        return array_keys((new TaskRegistry())->all());
    }

    private function repo(HostPlatform|SameFileOnDisk $host): TaskQueueRepository
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->dbPath);

        return new TaskQueueRepository($main, new SqliteRunnerFactory(), $logger, new TaskRegistry(), new ResultHandler($logger), $host instanceof SameFileOnDisk ? $host : new SameFileOnDisk(null, $host));
    }

    private function gate(TaskQueueRepository $repo): QueuedJobGate
    {
        $config = self::createStub(Config::class);
        $config->method('maxParallelTasks')->willReturn(50);
        $logger = self::createStub(LoggerInterface::class);

        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray(['/tv', '/movies']));

        return new QueuedJobGate($repo, new TaskRegistry(), $config, new ResultHandler($logger), $logger, $libraries, new \Tests\Support\Tasks\FixedBackgroundRoom());
    }
}

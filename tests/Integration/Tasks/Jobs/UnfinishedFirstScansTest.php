<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\SameFileOnDisk;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Libraries\LibraryFirstScans;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\Support\ClosingRunUpdate;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Jobs\UnfinishedFirstScans;
use App\Tasks\User\Convert\ConvertToMkv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\StoppedRunLogs;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;

/**
 * A first scan that a failed or canceled scan cut off is named on the Media Table and on the
 * Libraries page in Settings, and the message of the scan that ended says so too.
 *
 * A library is named while it has a path whose first scan started and has no stamp, and a scan
 * that reached that path ended failed or canceled after the first scan started. A completed
 * scan, a scan that ended before the first scan started, and a scan of another library name
 * nothing, and a queued or running scan that will walk the whole path hides the library, because
 * that scan is the first scan again.
 */
final class UnfinishedFirstScansTest extends TestCase
{
    private const string STARTED = '2026-11-28 23:00:00';

    private const string CUT_OFF = '2026-11-29 04:10:00';

    private SqliteConnection $db;

    private MainDatabase $main;

    private SpyLogger $logger;

    private int $movies = 0;

    private int $series = 0;

    private int $music = 0;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->main = $main;
        $this->logger = new SpyLogger();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->logger)))->create();
        (new RuntimeSchema())->ensure($this->db);

        // Movies started its first scan and has no stamp, Series finished its first scan, and
        // Music has not started one.
        $this->movies = $this->library('Movies', '/media/Movies', started: self::STARTED);
        $this->series = $this->library('Series', '/media/Series', started: self::STARTED, stamped: '2026-11-29 01:00:00');
        $this->music = $this->library('Music', '/media/Music');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAScanThatFailedDuringTheFirstScanNamesTheLibraryWhoseFirstScanDidNotFinish(): void
    {
        $this->endedJob(TaskKeys::scan('scan'), 'failed', self::CUT_OFF);

        self::assertSame([['id' => $this->movies, 'name' => 'Movies']], $this->unfinished());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function endings(): iterable
    {
        yield 'failed' => ['failed', true];
        yield 'canceled' => ['canceled', true];
        yield 'completed' => ['completed', false];
        yield 'completed with errors, as a scan that could not open a root ends' => ['completed_with_errors', true];
    }

    /**
     * A scan that failed, was canceled, or completed with errors cuts a first scan off when the
     * path stays unstamped, as a root the scan could not open stays. A completed scan does not.
     */
    #[DataProvider('endings')]
    public function testAScanThatEndedShortCutsAFirstScanOff(string $status, bool $named): void
    {
        $this->endedJob(TaskKeys::scan('scan'), $status, self::CUT_OFF);

        self::assertSame($named ? ['Movies'] : [], array_column($this->unfinished(), 'name'));
    }

    public function testAScanThatEndedBeforeTheFirstScanStartedNamesNothing(): void
    {
        $this->endedJob(TaskKeys::scan('scan'), 'failed', '2026-11-28 22:59:59');

        self::assertSame([], $this->unfinished());
    }

    /**
     * A failure is weighed against the start of each path's own first scan, so a library whose
     * first scan started after the scan that failed is not named, while one that started before
     * it is.
     */
    public function testAScanThatFailedBeforeOneLibraryStartedNamesOnlyTheLibraryItCutOff(): void
    {
        $this->library('Anime', '/media/Anime', started: '2026-11-29 05:00:00');
        $this->endedJob(TaskKeys::scan('scan'), 'failed', self::CUT_OFF);

        self::assertSame(['Movies'], array_column($this->unfinished(), 'name'));
    }

    public function testATaskThatIsNotAScanNamesNothing(): void
    {
        $this->endedJob(TaskKeys::of(ConvertToMkv::class), 'failed', self::CUT_OFF, ['/media/Movies']);

        self::assertSame([], $this->unfinished());
    }

    /** A running task that is not a scan walks nothing, so the library stays named. */
    public function testARunningTaskThatIsNotAScanLeavesTheLibraryNamed(): void
    {
        $this->endedJob(TaskKeys::scan('scan'), 'failed', self::CUT_OFF);
        $this->activeJob(TaskKeys::of(ConvertToMkv::class), ['/media/Movies'], []);

        self::assertSame(['Movies'], array_column($this->unfinished(), 'name'));
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>, bool}> */
    public static function reaches(): iterable
    {
        yield 'every library' => [[], [], true];
        yield 'the library by its id' => [[], ['library_ids' => 'movies'], true];
        yield 'another library by its id' => [[], ['library_ids' => 'series'], false];
        yield 'a folder in the library, as a Sonarr scan has' => [['/media/Movies/Film (2020)'], [], true];
        yield 'a folder that holds the library' => [['/media'], [], true];
        yield 'a folder of another library' => [['/media/Series/Show'], [], false];
        yield 'a folder that only shares the name prefix' => [['/media/Movies Extra'], [], false];
    }

    /**
     * @param list<string> $targets
     * @param array<string, mixed> $options
     */
    #[DataProvider('reaches')]
    public function testAFailedScanCutsOffOnlyTheFirstScansItReached(array $targets, array $options, bool $named): void
    {
        $this->endedJob(TaskKeys::scan('scan'), 'failed', self::CUT_OFF, $targets, $this->withIds($options));

        self::assertSame($named ? ['Movies'] : [], array_column($this->unfinished(), 'name'));
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>, string, bool}> */
    public static function activeScans(): iterable
    {
        yield 'Start First Scan Again, queued' => [[], ['library_ids' => 'movies'], 'manual', false];
        yield 'a scan of every library' => [[], [], 'manual', false];
        yield 'a scheduled scan of every library' => [[], [], 'schedule', false];
        yield 'a scan of the whole path' => [['/media/Movies'], [], 'manual', false];
        yield 'a Sonarr scan of one folder' => [['/media/Movies/Film (2020)'], [], 'sonarr', true];
        yield 'a scan of one folder that a person started' => [['/media/Movies/Film (2020)'], [], 'manual', true];
        yield 'a watcher scan, which reads only the folders that changed' => [['/media/Movies'], [], 'watch', true];
        yield 'a scan of another library' => [[], ['library_ids' => 'series'], 'manual', true];
    }

    /**
     * @param list<string> $targets
     * @param array<string, mixed> $options
     */
    #[DataProvider('activeScans')]
    public function testAQueuedScanThatWalksTheWholePathHidesTheLibraryAndASmallerOneDoesNot(array $targets, array $options, string $source, bool $named): void
    {
        $this->endedJob(TaskKeys::scan('scan'), 'failed', self::CUT_OFF);
        $this->activeJob(TaskKeys::scan('scan'), $targets, $this->withIds($options), $source);

        self::assertSame($named ? ['Movies'] : [], array_column($this->unfinished(), 'name'));
    }

    /**
     * The first scan that a restart cut off is followed by a Sonarr scan of three folders that
     * completes, as on a production server, and the library is still named, because that scan
     * read only its folders.
     */
    public function testASmallScanThatCompletedAfterTheCutOffStillLeavesTheLibraryNamed(): void
    {
        $this->endedJob(TaskKeys::scan('scan'), 'failed', self::CUT_OFF);
        $this->endedJob(TaskKeys::scan('scan'), 'completed', '2026-11-29 05:00:00', ['/media/Movies/A', '/media/Movies/B', '/media/Movies/C'], [], 'sonarr');

        self::assertSame(['Movies'], array_column($this->unfinished(), 'name'));
    }

    public function testAStampedPathAWorkFolderAndARemovedPathAreNeverNamed(): void
    {
        $this->library('Incoming', '/media/Incoming', started: self::STARTED, kind: 'work_folder');
        $removed = $this->library('Old', '/media/Old', started: self::STARTED);
        $this->db->exec('UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP WHERE library_id = ' . $removed);
        $this->endedJob(TaskKeys::scan('scan'), 'failed', self::CUT_OFF);
        self::assertSame(['Movies'], array_column($this->unfinished(), 'name'));

        $this->db->exec("UPDATE library_paths SET first_scanned_at = '2026-11-29 06:00:00' WHERE library_id = " . $this->movies);

        self::assertSame([], $this->unfinished(), 'A walk that finished the path stamps it, and the library is no longer named.');
    }

    /** A library with one finished path and one cut off is named once. */
    public function testALibraryWithManyPathsIsNamedOnce(): void
    {
        $this->path($this->movies, '/archive/Movies', started: self::STARTED);
        $this->path($this->movies, '/archive/Films', started: self::STARTED, stamped: '2026-11-29 02:00:00');
        $this->endedJob(TaskKeys::scan('scan'), 'failed', self::CUT_OFF);

        self::assertSame([['id' => $this->movies, 'name' => 'Movies']], $this->unfinished());
    }

    /**
     * A failure count sentence that gains the sentence about the unfinished first scan is no longer
     * that sentence alone, so the row stops saying it is and the Task Dashboard keeps the message.
     */
    public function testAFailureCountSentenceThatGainsTheFirstScanSentenceIsNoLongerOnlyThat(): void
    {
        $job = $this->activeJob(TaskKeys::scan('scan'), [], []);

        self::assertTrue($this->lifecycle()->markFinished($job, 'failed', '1 of 3 files failed and 2 were checked.', null, messageIsFailureCount: true)->isSuccess());

        $message = $this->messageOf($job);
        self::assertNotNull($message);
        self::assertStringStartsWith('1 of 3 files failed and 2 were checked. The first scan', $message);
        self::assertSame(0, $this->db->querySingle('SELECT message_is_failure_count FROM jobs WHERE id = ' . $job));
    }

    public function testTheMessageOfAScanThatFailedSaysTheFirstScanDidNotFinish(): void
    {
        $job = $this->activeJob(TaskKeys::scan('scan'), [], []);

        self::assertTrue($this->lifecycle()->markFinished($job, 'failed', 'The task stopped unexpectedly. Its worker process is no longer running.')->isSuccess());

        self::assertSame(
            'The task stopped unexpectedly. Its worker process is no longer running. ' . UnfinishedFirstScans::jobSentence([['id' => $this->movies, 'name' => 'Movies']]),
            $this->messageOf($job),
        );
        self::assertSame(
            'The first scan of the Movies library did not finish, so Tabularr has not read all of its files yet. Press the Start First Scan Again button on the Media Table or on the Libraries page in Settings to read the rest.',
            UnfinishedFirstScans::jobSentence([['id' => $this->movies, 'name' => 'Movies']]),
        );
    }

    public function testTheMessageNamesEveryLibraryTheScanReachedAndNoOther(): void
    {
        $anime = $this->library('Anime', '/media/Anime', started: self::STARTED);
        $job = $this->activeJob(TaskKeys::scan('scan'), [], ['library_ids' => $this->movies . ',' . $anime . ',' . $this->series . ',' . $this->music]);

        self::assertTrue($this->lifecycle()->markFinished($job, 'canceled', 'Canceled by user.')->isSuccess());

        self::assertSame(
            'Canceled by user. The first scan of the Anime and Movies libraries did not finish, so Tabularr has not read all of their files yet. Press the Start First Scan Again button on the Media Table or on the Libraries page in Settings to read the rest.',
            $this->messageOf($job),
        );
    }

    public function testAScanThatWasForcedToStopSaysItToo(): void
    {
        $job = $this->activeJob(TaskKeys::scan('scan'), ['/media/Movies/Film (2020)'], [], 'sonarr');

        self::assertTrue($this->lifecycle()->forceCancelFinalize($job, 'Force-canceled after unheeded cancel request.')->isSuccess());

        self::assertStringEndsWith(UnfinishedFirstScans::jobSentence([['id' => $this->movies, 'name' => 'Movies']]), (string) $this->messageOf($job));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function untouchedMessages(): iterable
    {
        yield 'a scan that completed' => ['completed', TaskKeys::scan('scan'), []];
        yield 'a scan of a library that finished its first scan' => ['failed', TaskKeys::scan('scan'), ['/media/Series']];
        yield 'a task that is not a scan' => ['failed', TaskKeys::of(ConvertToMkv::class), ['/media/Movies']];
    }

    /** @param list<string> $targets */
    #[DataProvider('untouchedMessages')]
    public function testAnyOtherEndKeepsItsMessage(string $status, string $taskKey, array $targets): void
    {
        $job = $this->activeJob($taskKey, $targets, []);

        self::assertTrue($this->lifecycle()->markFinished($job, $status, 'The run ended.')->isSuccess());

        self::assertSame('The run ended.', $this->messageOf($job));
    }

    /** A second terminal write loses, so the sentence is added once. */
    public function testTheSentenceIsAddedOnce(): void
    {
        $job = $this->activeJob(TaskKeys::scan('scan'), [], []);
        $lifecycle = $this->lifecycle();

        self::assertTrue($lifecycle->markFinished($job, 'failed', 'Stopped.')->isSuccess());
        self::assertTrue($lifecycle->markFinished($job, 'canceled', 'Canceled.')->isSuccess());
        self::assertTrue($lifecycle->forceCancelFinalize($job, 'Force-canceled.')->isSuccess());

        self::assertSame('Stopped. ' . UnfinishedFirstScans::jobSentence([['id' => $this->movies, 'name' => 'Movies']]), $this->messageOf($job));
    }

    public function testAFailureWithNoMessageGetsTheSentenceAlone(): void
    {
        $job = $this->activeJob(TaskKeys::scan('scan'), [], []);

        self::assertTrue($this->lifecycle()->markFinished($job, 'failed')->isSuccess());

        self::assertSame(UnfinishedFirstScans::jobSentence([['id' => $this->movies, 'name' => 'Movies']]), $this->messageOf($job));
    }

    /** @return list<array{id: int, name: string}> */
    private function unfinished(): array
    {
        $result = $this->unfinishedFirstScans()->libraries();
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * Replaces the library names of `library_ids` with the ids this test's libraries got.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function withIds(array $options): array
    {
        if (isset($options['library_ids']) && is_string($options['library_ids'])) {
            $options['library_ids'] = strtr($options['library_ids'], ['movies' => (string) $this->movies, 'series' => (string) $this->series]);
        }

        return $options;
    }

    private function library(string $name, string $path, ?string $started = null, ?string $stamped = null, string $kind = 'library'): int
    {
        $stmt = $this->db->prepare('INSERT INTO libraries (config_key, name, kind) VALUES (:key, :name, :kind)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':key', strtolower($name), SQLITE3_TEXT);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':kind', $kind, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $libraryId = $this->db->lastInsertRowID();
        $this->path($libraryId, $path, $started, $stamped);

        return $libraryId;
    }

    private function path(int $libraryId, string $path, ?string $started = null, ?string $stamped = null): void
    {
        $stmt = $this->db->prepare('INSERT INTO library_paths (library_id, path, first_scan_started_at, first_scanned_at) VALUES (:id, :path, :started, :stamped)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':started', $started, $started === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':stamped', $stamped, $stamped === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
    }

    /**
     * @param list<string> $targets
     * @param array<string, mixed> $options
     */
    private function endedJob(string $taskKey, string $status, string $finishedAt, array $targets = [], array $options = [], string $source = 'manual'): int
    {
        $jobId = $this->activeJob($taskKey, $targets, $options, $source);
        $stmt = $this->db->prepare('UPDATE jobs SET status = :status, started_at = :started, finished_at = :finished WHERE id = :id');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':status', $status, SQLITE3_TEXT);
        $stmt->bindValue(':started', self::STARTED, SQLITE3_TEXT);
        $stmt->bindValue(':finished', $finishedAt, SQLITE3_TEXT);
        $stmt->bindValue(':id', $jobId, SQLITE3_INTEGER);
        self::assertNotFalse($stmt->execute());

        return $jobId;
    }

    /**
     * @param list<string> $targets
     * @param array<string, mixed> $options
     */
    private function activeJob(string $taskKey, array $targets, array $options, string $source = 'manual'): int
    {
        StoredRuns::open($this->db);
        $stmt = $this->db->prepare("INSERT INTO stored_runs (task_key, status, target_paths_json, trigger_source, options_json) VALUES (:key, 'running', :targets, :source, :options)");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':key', $taskKey, SQLITE3_TEXT);
        $stmt->bindValue(':targets', json_encode($targets, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        $stmt->bindValue(':source', $source, SQLITE3_TEXT);
        $stmt->bindValue(':options', json_encode((object) $options, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        return (int) $this->db->querySingle('SELECT MAX(id) FROM jobs');
    }

    private function messageOf(int $jobId): ?string
    {
        $message = $this->db->querySingle('SELECT error_message FROM jobs WHERE id = ' . $jobId);

        return is_string($message) ? $message : null;
    }

    private function jobs(): TaskJobRepository
    {
        return new TaskJobRepository(new SystemMonotonicClock(), $this->main, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), new TaskRegistry());
    }

    private function unfinishedFirstScans(): UnfinishedFirstScans
    {
        return new UnfinishedFirstScans(
            new LibraryFirstScans($this->main, new SqliteRunnerFactory(), $this->logger, ProbeGuardFactory::probesEverything()),
            $this->jobs(),
            new TaskRegistry(),
            new ResultHandler($this->logger),
        );
    }

    private function lifecycle(): TaskJobLifecycleRepository
    {
        $factory = new SqliteRunnerFactory();

        return new TaskJobLifecycleRepository(
            new SystemMonotonicClock(),
            $this->main,
            $factory,
            $this->logger,
            new TaskQueueRepository($this->main, $factory, $this->logger, new TaskRegistry(), resultHandler: new ResultHandler($this->logger), sameFile: new SameFileOnDisk(null)),
            new JobListedFileRepository($this->main, $factory, $this->logger),
            self::createStub(TaskEndNotifier::class),
            StoppedRunLogs::inDirectory(),
            self::createStub(StoppedRunEvent::class),
            self::createStub(ClosingRunUpdate::class),
            $this->unfinishedFirstScans(),
        );
    }
}

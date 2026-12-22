<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Support\ClosingRunUpdate;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Jobs\UnfinishedFirstScans;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\StoppedRunLogs;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Tasks/Jobs/JobInputRepository.php and src/Tasks/Jobs/JobInputs.php
 *
 * What a run was given is written with the run, read only for a reader that asks, and once for all the
 * runs of a page. A run whose list or plan is damaged or missing says so.
 */
final class JobInputRepositoryTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $path;

    private SqliteConnection $db;

    private TaskJobRepository $runs;

    private TaskJobLifecycleRepository $lifecycle;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('job-inputs') . '/tabularr.db';
        $this->db = new SqliteConnection($this->path);
        self::assertTrue($this->db->exec("PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $factory = new SqliteRunnerFactory();
        $results = new ResultHandler($logger);
        $registry = new TaskRegistry();
        $this->runs = new TaskJobRepository(new SystemMonotonicClock(), $main, $factory, $logger, $results, $registry);
        $queue = new TaskQueueRepository($main, $factory, $logger, $registry, $results, sameFile: new \App\Core\Files\SameFileOnDisk(null));
        $this->lifecycle = new TaskJobLifecycleRepository(new SystemMonotonicClock(), $main, $factory, $logger, $queue, new JobListedFileRepository($main, $factory, $logger), self::createStub(TaskEndNotifier::class), StoppedRunLogs::inDirectory(), self::createStub(StoppedRunEvent::class), self::createStub(ClosingRunUpdate::class), self::createStub(UnfinishedFirstScans::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testARunReadsBackWhatItWasGiven(): void
    {
        $id = $this->launch(['/m/a.mkv', '/m/b.mkv'], ['mode' => 'move', 'entries' => [['path' => '/m/a.mkv']]]);

        $job = $this->job($id);
        self::assertSame(2, $job->targetCount);
        self::assertTrue($job->hasPlan);
        self::assertSame(['/m/a.mkv', '/m/b.mkv'], $job->targetPaths);
        self::assertSame(['mode' => 'move'], $job->planChoices());
        self::assertSame(['mode' => 'move', 'entries' => [['path' => '/m/a.mkv']]], $job->plan());
        self::assertSucceeded($job->readInputs());
    }

    /**
     * A plan's entries are rows of their own, so a run reads them a page at a time, and a reader of the
     * whole plan gets them back in their order inside the plan.
     */
    public function testThePlanEntriesAreRowsAndTheWholePlanHoldsThemInOrder(): void
    {
        $entries = [['path' => '/m/b/b.mkv', 'new_path' => '/n/b/b.mkv'], ['path' => '/m/a/a.mkv', 'new_path' => '/n/a/a.mkv'], ['path' => '/m/c/c.mkv']];
        $id = self::assertSucceeded($this->lifecycle->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'target_paths' => ['/m'],
            'plan' => ['version' => 1, 'destination_dir' => '/d', 'entries' => $entries],
            'plan_entry_folder' => static fn(array $entry): ?string => \App\Tasks\Plans\MovePlan::folderOfEntry(['destination_dir' => '/d'], \App\Core\Utils\Cast::toStringKeyedArray($entry)),
        ]));

        self::assertSame('{"version":1,"destination_dir":"/d"}', $this->db->querySingle('SELECT plan_json FROM job_inputs'));
        self::assertSame([[0, '/m/b/b.mkv', '/n/b'], [1, '/m/a/a.mkv', '/n/a'], [2, '/m/c/c.mkv', '/d']], self::rowsOf($this->db, $id, 'path_key, to_folder_key', true));
        self::assertSame(['version' => 1, 'destination_dir' => '/d', 'entries' => $entries], $this->job($id)->plan());
        $page = self::assertSucceeded($this->runs->planEntries()->pageByPath($id, null, 2));
        self::assertSame(['/m/a/a.mkv', '/m/b/b.mkv'], array_column(array_column($page, 'entry'), 'path'), 'A page holds the entries in the order of their path.');
    }

    /**
     * A file name on Linux can hold bytes that are not UTF-8, which the stored plan and list keep as they
     * are, so every reader of the entries and of the list gives the path back with those bytes, a page of
     * a run's entries, the draft's shared destinations, and each path of the list included.
     */
    public function testAPathThatIsNotUtf8IsReadBackAsItWasWritten(): void
    {
        $odd = "/m/Caf\xE9/Caf\xE9 \xFF.mkv";
        $entries = [['path' => $odd, 'new_path' => "/n/Caf\xE9 \xFF.mkv"], ['path' => '/m/a.mkv', 'new_path' => '/n/a.mkv']];
        $id = self::assertSucceeded($this->lifecycle->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'target_paths' => [$odd, '/m/a.mkv'],
            'plan' => ['version' => 1, 'destination_dir' => '/n', 'entries' => $entries],
        ]));

        self::assertSame($entries, $this->job($id)->plan()['entries'] ?? null, 'the whole plan');
        $page = self::assertSucceeded($this->runs->planEntries()->pageByPath($id, null, 10));
        self::assertEqualsCanonicalizing([$odd, '/m/a.mkv'], array_column(array_column($page, 'entry'), 'path'), 'a page of the entries, in the order of their path');
        $listed = [];
        self::assertSucceeded(\App\Tasks\Jobs\JobInputRepository::on((new SqliteRunnerFactory())->createStatementRunner($this->db, self::createStub(LoggerInterface::class)))->eachTargetPath($id, static function (string $path) use (&$listed): void {
            $listed[] = $path;
        }));
        self::assertSame([$odd, '/m/a.mkv'], $listed, 'the list a path at a time');

        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $draft = new \App\Tasks\Jobs\PlanEntryDraft($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        self::assertSucceeded($draft->start());
        self::assertSucceeded($draft->add([['path' => $odd, 'new_path' => "/n/Caf\xE9.mkv"], ['path' => '/m/b.mkv', 'new_path' => "/n/Caf\xE9.mkv"]], static fn(array $entry): ?string => is_string($entry['new_path'] ?? null) ? $entry['new_path'] : null));
        self::assertSame(["/n/Caf\xE9.mkv"], self::assertSucceeded($draft->sharedDestinations(3)), 'the shared destinations of the draft');
    }

    /** @return iterable<string, array{string}> The tasks that read their plan whole, by the key their launch stores. */
    public static function tasksThatReadTheirPlanWhole(): iterable
    {
        foreach ([
            'Rename Files' => \App\Tasks\User\Manage\RenameFiles::class,
            'Import Files' => \App\Tasks\User\Manage\ImportFiles::class,
            'Upload Files' => \App\Tasks\User\Manage\UploadFiles::class,
            'Edit Tracks' => \App\Tasks\User\Convert\EditTracks::class,
            'Fix Subtitle Files' => \App\Tasks\User\Subtitles\FixSubtitleFiles::class,
            'Accept Staged Output' => \App\Tasks\User\Manage\AcceptStagedOutput::class,
        ] as $name => $class) {
            yield $name => [\Tests\Support\Tasks\TaskKeys::of($class)];
        }
    }

    /**
     * A task that reads its plan whole gets back every entry as its launch wrote it, in its order, whatever
     * an entry holds: what the run read from the one stored document before the entries became rows. More
     * entries than a page, numbers of every kind, text that JSON escapes, a name that is not UTF-8, and
     * nested lists and maps all come back the same.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tasksThatReadTheirPlanWhole')]
    public function testATaskThatReadsItsPlanWholeGetsEveryEntryBackAsItWroteIt(string $taskKey): void
    {
        $entries = [];
        for ($i = 0; $i < 2_500; $i++) {
            $entries[] = [
                'media_file_id' => $i + 1,
                'path' => '/m/' . ['b', 'a', 'c'][$i % 3] . '/Show "' . $i . '" \\ / ' . "\u{2028}\t" . 'Amélie 東京 ' . $i . '.mkv',
                'new_name' => $i % 7 === 0 ? "Caf\xE9 " . $i . '.mkv' : 'Name ' . $i . '.mkv',
                'ratio' => [1.0, 0.1, 1.0E-7, 123456789.125, -0.0][$i % 5],
                'big' => PHP_INT_MAX - $i,
                'none' => null,
                'flag' => $i % 2 === 0,
                'empty' => '',
                'list' => [],
                'sidecars' => [['path' => '/m/s' . $i . '.en.srt', 'new_name' => 'n.en.srt', 'tags' => ['forced' => true, 'n' => [1, 2, [3]]]]],
            ];
        }
        $plan = ['version' => 1, 'mode' => 'explicit', 'destination_dir' => '/n', 'entries' => $entries];
        $id = self::assertSucceeded($this->lifecycle->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => $taskKey, 'target_paths' => ['/m'], 'plan' => $plan,
        ]));

        self::assertSame(2_500, self::assertSucceeded($this->runs->planEntries()->count($id)), 'the entries are rows');
        $read = $this->job($id)->plan();
        $whole = \App\Core\Utils\Json::decodeStored((string) \App\Core\Utils\Json::encodeStored($plan), $error);
        self::assertNull($error);
        self::assertSame($whole, $read, 'the plan the run reads is the one document it read before the entries were rows');
    }

    /** A launch that wrote its entries into the draft of its connection gives them to the run it inserts, and empties the draft. */
    public function testARunTakesTheEntriesOfTheDraft(): void
    {
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $draft = new \App\Tasks\Jobs\PlanEntryDraft($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        self::assertSucceeded($draft->start());
        self::assertSame(2, self::assertSucceeded($draft->add([['path' => '/m/a.mkv', 'new_path' => '/n/a.mkv'], ['path' => '/m/b.mkv', 'new_path' => '/n/a.mkv']], static fn(array $entry): ?string => is_string($entry['new_path'] ?? null) ? $entry['new_path'] : null)));
        self::assertSame(['/n/a.mkv'], self::assertSucceeded($draft->sharedDestinations(3)), 'Two files would be written to one path.');

        $id = self::assertSucceeded($this->lifecycle->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'target_paths' => ['/m'],
            'plan' => ['version' => 1, 'destination_dir' => '/n'], 'plan_from_draft' => true,
        ]));

        self::assertSame(2, self::assertSucceeded($this->runs->planEntries()->count($id)));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM temp.job_plan_entry_draft'));
        self::assertSame([['path' => '/m/a.mkv', 'new_path' => '/n/a.mkv'], ['path' => '/m/b.mkv', 'new_path' => '/n/a.mkv']], $this->job($id)->plan()['entries'] ?? null);
        self::assertSame(['version' => 1, 'destination_dir' => '/n'], $this->job($id)->planChoices());
    }

    /**
     * @return list<list<mixed>>
     */
    private static function rowsOf(SqliteConnection $db, int $id, string $columns, bool $withSeq): array
    {
        $rows = [];
        $read = $db->query('SELECT ' . ($withSeq ? 'seq, ' : '') . $columns . ' FROM job_plan_entries WHERE job_id = ' . $id . ' ORDER BY seq');
        self::assertNotFalse($read);
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_values($row);
        }

        return $rows;
    }

    /**
     * A run's list is handed over a path at a time from slices of the stored text, so a path that a slice
     * cuts, and one with a quote, a backslash, or a letter outside ASCII, comes out as it went in.
     */
    public function testEachPathOfALongListIsHandedOverAsItWasGiven(): void
    {
        $paths = [];
        for ($i = 0; $i < 70_000; $i++) {
            $paths[] = match ($i % 4) {
                0 => '/m/Show "Quoted" ' . $i . '/S01E01.mkv',
                1 => 'C:\\Media\\Show ' . $i . '\\S01E01.mkv',
                2 => '/m/Amélie ' . $i . ' – 東京/S01E01.mkv',
                default => '/m/Plain ' . $i . '/S01E01.mkv',
            };
        }
        $id = $this->launch($paths, []);
        self::assertGreaterThan(1_048_576 * 2, $this->db->querySingle('SELECT length(CAST(target_paths_json AS BLOB)) FROM job_inputs'), 'The list spans several slices.');

        $read = [];
        $handed = self::assertSucceeded(\App\Tasks\Jobs\JobInputRepository::on((new SqliteRunnerFactory())->createStatementRunner($this->db, self::createStub(LoggerInterface::class)))->eachTargetPath($id, static function (string $path) use (&$read): void {
            $read[] = $path;
        }));

        self::assertSame(70_000, $handed);
        self::assertSame($paths, $read);
    }

    public function testARunWithoutAListAndAPlanHasNoRow(): void
    {
        $job = $this->job($this->launch([], []));

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM job_inputs'));
        self::assertSame([0, false, [], [], []], [$job->targetCount, $job->hasPlan, $job->targetPaths, $job->planChoices(), $job->plan()]);
        self::assertSucceeded($job->readInputs());
    }

    /** The run and what it was given are one write, so a launch that cannot write the plan leaves no run that works without it. */
    public function testALaunchThatCannotWriteThePlanLeavesNoRun(): void
    {
        $this->db->exec("CREATE TRIGGER no_inputs BEFORE INSERT ON job_inputs BEGIN SELECT RAISE(ABORT, 'the disk is full'); END");

        self::assertTrue($this->create(['/m/a.mkv'], ['entries' => [1]])->isFailure());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
    }

    public function testWhatARunWasGivenGoesWithTheRun(): void
    {
        $id = $this->launch(['/m/a.mkv'], ['entries' => [1]]);
        $this->db->exec('DELETE FROM jobs WHERE id = ' . $id);

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM job_inputs'));
    }

    /**
     * A page of runs reads no list until one is asked for, and then reads them all at once: the lists
     * written after the page was read are seen by the first run asked, and those written after that by none.
     */
    public function testAPageOfRunsReadsItsListsOnceAndOnlyWhenAsked(): void
    {
        foreach ([1, 2, 3] as $number) {
            $this->launch(["/m/" . $number], ["mode" => "copy"]);
        }
        $jobs = self::assertSucceeded($this->runs->listJobs());
        self::assertCount(3, $jobs);
        $rewrite = fn(string $to): bool => $this->db->exec("UPDATE job_inputs SET target_paths_json = json_array('/" . $to . "/' || job_id), plan_json = json_object('mode', '" . $to . "')");

        self::assertTrue($rewrite('asked'));
        $first = array_values($jobs)[0];
        self::assertSame(['/asked/' . $first->id], $first->targetPaths);
        self::assertSame(['mode' => 'asked'], $first->planChoices());
        self::assertTrue($rewrite('later'));
        foreach ($jobs as $job) {
            self::assertSame(['/asked/' . $job->id], $job->targetPaths);
            self::assertSame(['mode' => 'asked'], $job->planChoices());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function damage(): iterable
    {
        $list = 'The list of files of task #1 is missing or damaged, so no file was changed. Start the task again on the same files or folders.';
        $plan = 'The plan of task #1 is missing or damaged, so no file was changed. Select the files and start the task again.';
        yield 'the list is cut short' => ["UPDATE job_inputs SET target_paths_json = substr(target_paths_json, 1, 8)", $list];
        yield 'the list is gone' => ['UPDATE job_inputs SET target_paths_json = NULL', $list];
        yield 'the plan is cut short' => ['UPDATE job_inputs SET plan_json = substr(plan_json, 1, 12)', $plan];
        yield 'the plan is gone' => ['UPDATE job_inputs SET plan_json = NULL', $plan];
        yield 'the row is gone' => ['DELETE FROM job_inputs', $list];
    }

    #[DataProvider('damage')]
    public function testARunWhoseListOrPlanCannotBeReadSaysSo(string $damage, string $message): void
    {
        self::assertSame(1, $this->launch(['/m/a.mkv', '/m/b.mkv'], ['entries' => [['path' => '/m/a.mkv']]]));
        self::assertTrue($this->db->exec($damage));

        $read = $this->job(1)->readInputs();

        self::assertTrue($read->isFailure());
        self::assertSame($message, ReaderMessage::of($read));
    }

    /** A queue that cannot read the lists says so, and a damaged list is not such a failure, because its run ends with its own message. */
    public function testOnlyAFailedReadLeavesTheListUnread(): void
    {
        $id = $this->launch(['/m/a.mkv'], []);
        $this->db->exec("UPDATE job_inputs SET target_paths_json = '[broken'");
        self::assertFalse($this->job($id)->targetPathsUnread());

        $job = $this->job($id);
        $this->db->exec('DROP TABLE job_inputs');
        self::assertTrue($job->targetPathsUnread());
        self::assertSame(ReaderMessage::DATABASE_ERROR, ReaderMessage::of($job->readInputs()), 'The answer says what the database did, and calls no list damaged.');
    }

    /** A run's progress writes its own row, so a plan of many megabytes is written once, at the launch. */
    public function testAProgressUpdateDoesNotWriteThePlanAgain(): void
    {
        $entries = array_map(static fn(int $i): array => ['path' => '/media/Series/Show ' . $i . '/Season 01/Show ' . $i . ' - S01E01 - A Title.mkv'], range(1, 20_000));
        $id = $this->launch(array_column($entries, 'path'), ['entries' => $entries]);
        self::assertGreaterThan(2_500_000, $this->db->querySingle('SELECT (SELECT SUM(octet_length(entry_json)) FROM job_plan_entries) + octet_length(target_paths_json) FROM job_inputs'));
        $this->db->querySingle('PRAGMA wal_checkpoint(TRUNCATE)');

        for ($percent = 1; $percent <= 10; $percent++) {
            $this->db->exec("UPDATE jobs SET percent = " . $percent . ", latest_log_line = 'Moved " . str_repeat('x', $percent) . "' WHERE id = " . $id);
        }
        clearstatcache();

        self::assertLessThan(200_000, filesize($this->path . '-wal'));
    }

    /**
     * @param list<string>         $targets
     * @param array<string, mixed> $plan
     */
    private function launch(array $targets, array $plan): int
    {
        return self::assertSucceeded($this->create($targets, $plan));
    }

    /**
     * @param list<string>         $targets
     * @param array<string, mixed> $plan
     * @return \App\Core\Models\Result<int>
     */
    private function create(array $targets, array $plan): \App\Core\Models\Result
    {
        return $this->lifecycle->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'test-task', 'target_paths' => $targets, 'plan' => $plan]);
    }

    private function job(int $id): TaskJob
    {
        return self::assertSucceeded($this->runs->getById($id));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\DryRunFoundFiles;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Jobs\JobPlanEntryRepository;
use App\Tasks\Jobs\PlanEntryDraft;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\MovePlan;
use App\Tasks\User\Manage\MoveFiles;
use App\Core\Process\SessionMembers;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\BuildsStoppedRunLogs;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The retries of the files of a run whose plan is read in pages, Retry Failed Files and its siblings, and
 * Run for Real of such a dry run, take the entries of the files they run on from the run's rows into the
 * draft of the request in SQL, and launch with the plan without its entries, so the request never reads
 * the plan of a move of 200,000 files whole.
 */
final class TaskLifecycleRetriesInPagesTest extends TestCase
{
    use AssertsResults;
    use BuildsStoppedRunLogs;
    use CreatesMigratedJobDatabase;

    /** @var array<string, mixed>|null */
    private ?array $launched = null;

    private PlanEntryDraft $draft;

    /** @var list<array<string, mixed>> */
    private array $entries = [];

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->draft = new PlanEntryDraft($this->library, new SqliteRunnerFactory(), $this->logger);
        foreach (['/media/A/Show/e1.mkv', '/media/A/Show/e2.mkv', '/media/A/Show/e3.mkv'] as $index => $path) {
            $this->entries[] = ['media_file_id' => $index + 1, 'path' => $path, 'new_path' => '/media/B/Show/' . basename($path)];
        }
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** @return iterable<string, array{string}> */
    public static function retriesOfFiles(): iterable
    {
        yield 'Retry Failed Files' => ['retryFailedFiles'];
        yield 'Retry Deferred Files' => ['retryDeferredFiles'];
        yield 'Retry Blocked Files' => ['retryBlockedFiles'];
        yield 'Read Detailed MediaInfo and Retry' => ['readDetailedMediaInfoAndRetry'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retriesOfFiles')]
    public function testARetryOfFilesTakesTheirEntriesFromTheRowsIntoTheDraft(string $retry): void
    {
        $this->moveRun(dryRun: false);

        $service = $this->service(['/media/A/Show/e2.mkv']);
        $answer = match ($retry) {
            'retryFailedFiles' => $service->retryFailedFiles(1),
            'retryDeferredFiles' => $service->retryDeferredFiles(1),
            'retryBlockedFiles' => $service->retryBlockedFiles(1),
            default => $service->readDetailedMediaInfoAndRetry(1),
        };
        self::assertSucceeded($answer);

        self::assertIsArray($this->launched);
        self::assertSame(['/media/A/Show/e2.mkv'], $this->launched['target_paths'] ?? null);
        self::assertTrue($this->launched['plan_from_draft'] ?? false, 'the run takes the draft');
        $plan = $this->launched['plan'] ?? null;
        self::assertIsArray($plan);
        self::assertArrayNotHasKey('entries', $plan, 'the request holds no entry');
        self::assertSame([$this->entries[1]], $this->drafted());
    }

    /** A file the plan does not name is refused as before, and the draft keeps nothing of the retry. */
    public function testARetryOfAFileThePlanDoesNotNameIsRefused(): void
    {
        $this->moveRun(dryRun: false);

        $answer = $this->service(['/media/A/Show/gone.mkv', '/media/A/Show/e2.mkv'])->retryFailedFiles(1);

        self::assertTrue($answer->isFailure());
        self::assertStringContainsString('no longer match the plan', $answer->getMessage());
        self::assertNull($this->launched);
        self::assertSame([], $this->drafted());
    }

    public function testRunForRealOfEveryFileCopiesTheRowsIntoTheDraft(): void
    {
        $this->moveRun(dryRun: true);

        self::assertSucceeded($this->service([])->runForReal(1));

        self::assertIsArray($this->launched);
        self::assertTrue($this->launched['plan_from_draft'] ?? false);
        $plan = $this->launched['plan'] ?? null;
        self::assertIsArray($plan);
        self::assertArrayNotHasKey('entries', $plan);
        self::assertSame($this->entries, $this->drafted());
    }

    public function testRunForRealOfTheFoundFilesTakesTheirEntriesIntoTheDraft(): void
    {
        $this->moveRun(dryRun: true);
        $found = self::createStub(DryRunFoundFiles::class);
        $found->method('filesFor')->willReturn(Result::successWithArray([
            ['path' => '/media/A/Show/e3.mkv', 'listed_path' => '/media/A/Show/e3.mkv', 'unit_id' => 0],
            ['path' => '/media/A/Show/renamed.mkv', 'listed_path' => '/media/A/Show/e1.mkv', 'unit_id' => 0],
        ]));

        self::assertSucceeded($this->service([], $found)->runForReal(1, foundFiles: true));

        self::assertIsArray($this->launched);
        self::assertTrue($this->launched['plan_from_draft'] ?? false);
        self::assertEqualsCanonicalizing(['/media/A/Show/e1.mkv', '/media/A/Show/e3.mkv'], $this->launched['target_paths'] ?? null);
        self::assertSame([$this->entries[0], $this->entries[2]], $this->drafted());
    }

    /** Run 1, a Move Files run whose plan's entries are rows, as a dry run or a run that ended with failures. */
    private function moveRun(bool $dryRun): void
    {
        $this->db->exec(sprintf(
            "UPDATE jobs SET task_key = '%s', status = 'completed_with_errors', has_plan = 1, target_count = 1, options_json = '%s' WHERE id = 1",
            TaskKeys::of(MoveFiles::class),
            $dryRun ? '{"dry_run":true}' : '{}',
        ));
        $this->db->exec("INSERT INTO job_inputs (job_id, target_paths_json, plan_json) VALUES (1, '[\"/media/A/Show\"]', '{\"version\":1,\"destination_dir\":\"/media/B\",\"prune_roots\":[\"/media/A/Show\"]}')");
        $rows = JobPlanEntryRepository::on((new SqliteRunnerFactory())->createStatementRunner($this->db, $this->logger));
        self::assertSucceeded($rows->insertEntries(1, $this->entries, 0, static fn(array $entry): ?string => MovePlan::folderOfEntry(['destination_dir' => '/media/B'], $entry)));
    }

    /** @return list<array<string, mixed>> The entries the draft of the request holds, in their order. */
    private function drafted(): array
    {
        $exists = $this->db->querySingle("SELECT COUNT(*) FROM sqlite_temp_master WHERE name = 'job_plan_entry_draft'");
        if ($exists === 0) {
            return [];
        }
        $read = $this->db->query('SELECT entry_json FROM temp.job_plan_entry_draft ORDER BY seq');
        self::assertNotFalse($read);
        $entries = [];
        while (($row = $read->fetchArray(SQLITE3_ASSOC)) !== false) {
            $entries[] = \App\Core\Utils\Cast::toStringKeyedArray(\App\Core\Utils\Json::decodeStoredArrayOrEmpty(\App\Core\Utils\Cast::toString($row['entry_json'])));
        }

        return $entries;
    }

    /** @param list<string> $paths The files each retry finds in the run's history. */
    private function service(array $paths, ?DryRunFoundFiles $found = null): TaskLifecycleService
    {
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched = \App\Core\Utils\Cast::toStringKeyedArray($input);

            return Result::successWithArray(['job_id' => 2]);
        });
        $history = self::createStub(TaskFileHistoryRepository::class);
        foreach (['getFailedFilePathsForJob', 'getDeferredFilePathsForJob', 'getBlockedFilePathsForJob', 'getDetailedMediaInfoWaitPathsForJob'] as $method) {
            $history->method($method)->willReturn(Result::successWithArray($paths));
        }
        $registry = new TaskRegistry();
        $jobs = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), $registry);
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);

        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishJobsMutated')->willReturn(Result::success());

        return new TaskLifecycleService(
            $handler,
            $jobs,
            $lifecycle,
            $mercure,
            new ResultHandler($this->logger),
            $this->logger,
            $history,
            new SessionMembers(),
            $registry,
            self::stoppedRunLog(),
            new StoppedRunEvent($jobs, $registry, self::createStub(TaskRunEventRecorder::class), self::createStub(\App\Core\Events\EventRepository::class), new ResultHandler($this->logger)),
            self::noProviderLaneStates(),
            foundFiles: $found,
            planDraft: $this->draft,
        );
    }
}

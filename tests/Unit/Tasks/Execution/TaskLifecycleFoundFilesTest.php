<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\SessionMembers;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\DryRunFoundFiles;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Convert\ConvertToMkv;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\BuildsStoppedRunLogs;
use Tests\Support\Tasks\TaskKeys;
use Tests\Unit\Tasks\Plans\Fixtures\StubPlan;

/**
 * Run for Real on the files a dry run found: a finished dry run runs for real on the files it
 * would change, failed on, or put off, in place of its whole scope, and names the dry run it
 * carries out, so a dry run runs for real once whichever button is pressed.
 */
final class TaskLifecycleFoundFilesTest extends TestCase
{
    use AssertsResults;
    use BuildsStoppedRunLogs;

    /** @var array<string, mixed>|null */
    private ?array $launched = null;
    /** @var list<int> */
    private array $realRunIds = [];
    private bool $canceled = false;

    /**
     * The real run takes the files found by naming the dry run, which it reads them from a page at
     * a time, rather than by their paths, keeps the dry run's scope for its path locks, with dry
     * run off, and names its dry run.
     */
    public function testAFinishedDryRunRunsForRealOnTheFilesItFound(): void
    {
        $job = self::dryRun('completed', ['/tv']);
        $found = [
            ['path' => '/tv/A/1.mkv', 'listed_path' => '/tv/A/1.mkv', 'unit_id' => 0],
            ['path' => '/tv/B/1.mkv', 'listed_path' => '/tv/B/1.mkv', 'unit_id' => 0],
        ];

        $answer = self::assertSucceeded($this->service($job, $found)->runForReal(7, foundFiles: true));

        self::assertIsArray($this->launched);
        self::assertSame(['/tv'], $this->launched['target_paths']);
        self::assertStringNotContainsString('1.mkv', (string) json_encode($this->launched), 'The launch holds no path of a found file.');
        self::assertSame(7, $this->launched[TaskJob::FOUND_BY_DRY_RUN_OPTION]);
        self::assertSame('2 files that dry run #7 found', $this->launched['target_summary']);
        self::assertSame(7, $this->launched['real_run_of_job_id']);
        $options = $this->launched['options'];
        self::assertIsArray($options);
        self::assertFalse($options['dry_run'] ?? null);
        self::assertSame([], $this->launched['plan']);
        self::assertIsArray($answer);
        self::assertSame(2, $answer['found_files']);
        self::assertSame('2 files', $answer['found_label']);
        self::assertFalse($this->canceled);
    }

    /** Run for Real keeps everything the dry run ran on, as it did. */
    public function testRunForRealOnEveryFileKeepsTheWholeScope(): void
    {
        self::assertSucceeded($this->service(self::dryRun('completed', ['/tv']), [])->runForReal(7));

        self::assertIsArray($this->launched);
        self::assertSame(['/tv'], $this->launched['target_paths']);
        self::assertArrayHasKey('run_all', $this->launched);
    }

    /** A dry run that still works offers only every file, so the found files are refused and nothing stops. */
    public function testAWorkingDryRunRunsForRealOnlyOnEveryFile(): void
    {
        $result = $this->service(self::dryRun('running', ['/tv']), [])->runForReal(7, foundFiles: true);

        self::assertTrue($result->isFailure());
        self::assertNull($this->launched);
        self::assertFalse($this->canceled);
    }

    /** A dry run that already ran for real, by either button, launches nothing more. */
    public function testADryRunThatRanForRealLaunchesNothingMore(): void
    {
        $this->realRunIds = [12];
        $result = $this->service(self::dryRun('completed', ['/tv']), [['path' => '/tv/A/1.mkv', 'listed_path' => '/tv/A/1.mkv', 'unit_id' => 0]])
            ->runForReal(7, foundFiles: true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('#12', $result->getMessage());
        self::assertNull($this->launched);
    }

    /** With every file unchecked, or nothing found, nothing launches. */
    public function testNoFileFoundLaunchesNothing(): void
    {
        $result = $this->service(self::dryRun('completed', ['/tv']), [])->runForReal(7, foundFiles: true);

        self::assertTrue($result->isNoOp());
        self::assertNull($this->launched);
    }

    /**
     * A task that runs with a plan takes the plan entries of the files found, at the paths the plan
     * names, so a file that moved since the dry run, whose path now differs, still finds its entry
     * and is reported gone by the run.
     */
    public function testAPlannedTaskTakesTheEntriesOfTheFilesFoundAtThePlansPaths(): void
    {
        $plan = ['version' => 1, 'entries' => [
            ['media_file_id' => 1, 'path' => '/tv/a.mkv'],
            ['media_file_id' => 2, 'path' => '/tv/b.mkv'],
            ['media_file_id' => 3, 'path' => '/tv/c.mkv'],
        ]];
        $job = self::dryRun('completed', ['/tv/a.mkv', '/tv/b.mkv', '/tv/c.mkv'], $plan);
        $found = [
            ['path' => '/tv/moved/a.mkv', 'listed_path' => '/tv/a.mkv', 'unit_id' => 0],
            ['path' => '/tv/c.mkv', 'listed_path' => '/tv/c.mkv', 'unit_id' => 0],
        ];

        self::assertSucceeded($this->service($job, $found, planned: true)->runForReal(7, foundFiles: true));

        self::assertIsArray($this->launched);
        self::assertSame(['/tv/a.mkv', '/tv/c.mkv'], $this->launched['target_paths']);
        $launchedPlan = $this->launched['plan'];
        self::assertIsArray($launchedPlan);
        self::assertSame([$plan['entries'][0], $plan['entries'][2]], $launchedPlan['entries'] ?? null);
    }

    /**
     * A retry of a real run that names its dry run reads the dry run's list again, so once the task
     * history has cleared that list, the retry is refused with the reason the Run for Real button
     * gives, rather than launching a run that finds no file.
     */
    public function testARetryOfARealRunWhoseDryRunsListIsClearedIsRefused(): void
    {
        $realRun = self::assertSucceeded(TaskJob::fromRow([
            'id' => 8,
            'task_key' => TaskKeys::of(ConvertToMkv::class),
            'status' => 'completed',
            'target_paths_json' => json_encode(['/tv']),
            'options_json' => json_encode(['dry_run' => false, TaskJob::FOUND_BY_DRY_RUN_OPTION => 7]),
            'plan_json' => '[]',
        ]));
        $service = $this->service($realRun, [], counts: Result::invalidArgumentFailure('The task history cleared the list of files this dry run found.'));

        $result = $service->retry(8);

        self::assertTrue($result->isFailure());
        self::assertSame('The task history cleared the list of files this dry run found.', $result->getMessage());
        self::assertNull($this->launched);
    }

    /** A retry of a real run that names its dry run names the same dry run while its list is kept. */
    public function testARetryOfARealRunNamesItsDryRunAgain(): void
    {
        $realRun = self::assertSucceeded(TaskJob::fromRow([
            'id' => 8,
            'task_key' => TaskKeys::of(ConvertToMkv::class),
            'status' => 'completed',
            'target_paths_json' => json_encode(['/tv']),
            'options_json' => json_encode(['dry_run' => false, TaskJob::FOUND_BY_DRY_RUN_OPTION => 7]),
            'plan_json' => '[]',
        ]));

        self::assertSucceeded($this->service($realRun, [['path' => '/tv/A/1.mkv', 'listed_path' => '/tv/A/1.mkv', 'unit_id' => 0]])->retry(8));

        self::assertIsArray($this->launched);
        self::assertSame(7, $this->launched[TaskJob::FOUND_BY_DRY_RUN_OPTION]);
        self::assertSame(['/tv'], $this->launched['target_paths']);
    }

    /**
     * @param list<string> $targets
     * @param array<string, mixed> $plan
     */
    private static function dryRun(string $status, array $targets, array $plan = []): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => 7,
            'task_key' => TaskKeys::of(ConvertToMkv::class),
            'status' => $status,
            'target_paths_json' => json_encode($targets),
            'options_json' => json_encode(['dry_run' => true]),
            'plan_json' => json_encode($plan),
            'result_total' => 3,
            'result_failed' => 1,
        ]));
    }

    /**
     * @param list<array{path: string, listed_path: string, unit_id: int}> $found
     * @param Result<mixed>|null $counts What counting the found files answers, when not the count of `$found`.
     */
    private function service(TaskJob $job, array $found, bool $planned = false, ?Result $counts = null): TaskLifecycleService
    {
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            /** @var array<string, mixed> $input */
            $this->launched = $input;

            return Result::successWithArray(['job_id' => 99]);
        });
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject($job));
        $jobs->method('realRunIdsOf')->willReturnCallback(fn(): Result => Result::successWithArray($this->realRunIds));
        $jobs->method('setReviewed')->willReturn(Result::successWithInt(1));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('requestCancel')->willReturnCallback(function (): Result {
            $this->canceled = true;

            return Result::successWithBool(true);
        });
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobsMutated')->willReturn(Result::success());
        $foundFiles = self::createStub(DryRunFoundFiles::class);
        $foundFiles->method('filesFor')->willReturn($found === [] ? Result::noOp('No file was found.') : Result::successWithArray($found));
        $foundFiles->method('countsFor')->willReturn($counts ?? ($found === []
            ? Result::noOp('No file was found.')
            : Result::successWithArray(['files' => count($found), 'units' => count(array_unique(array_filter(array_column($found, 'unit_id'))))])));
        $registry = new TaskRegistry();
        if ($planned) {
            $registry = self::createStub(TaskRegistry::class);
            $registry->method('get')->willReturn(new TaskDefinition(
                key: TaskKeys::of(ConvertToMkv::class),
                className: ConvertToMkv::class,
                label: 'Convert to MKV',
                description: '',
                canRunParallel: true,
                allowDuplicateWhileRunning: true,
                parallelLimit: 2,
                scope: TaskDefinition::SCOPE_USER,
                optionsSchema: [],
                defaultOptions: [],
                planClass: StubPlan::class,
            ));
        }

        return new TaskLifecycleService(
            $handler,
            $jobs,
            $lifecycle,
            $publisher,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            self::createStub(TaskFileHistoryRepository::class),
            new SessionMembers(),
            $registry,
            self::stoppedRunLog(),
            self::createStub(StoppedRunEvent::class),
            self::noProviderLaneStates(),
            foundFiles: $foundFiles,
        );
    }
}

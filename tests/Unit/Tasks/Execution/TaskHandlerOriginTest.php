<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Triggers\Trigger;
use App\Tasks\User\Convert\ConvertToMkv;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A launch's origin, which its route names, decides how its run behaves, and its trigger
 * source only labels it. Whatever label an API call or a script trigger carries, the run
 * walks the disk under File List Source's Automatic and never joins a person's or a schedule's
 * queued run.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerOriginTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const string PATH = '/media/Movies/Dune (2021)/Dune.mkv';

    /** The origins of a run a person, the command line or a schedule started. */
    private const array PERSON_OR_SCHEDULE = ['manual', 'cli', 'search-bar', 'schedule-manual', 'scan-all', 'schedule', 'schedule-catchup'];

    /** @var array<string, mixed>|null */
    private ?array $createdJob = null;

    /** @var list<\Closure(string): bool> every join test the launch handed the queue */
    private array $joinTests = [];

    /** @return array<string, array{string, string}> the label and the origin its route names */
    public static function launches(): array
    {
        $launches = [];
        foreach ([...self::PERSON_OR_SCHEDULE, 'watch', 'auto', 'sonarr', 'script', 'external', 'cron'] as $label) {
            $launches['POST /api/v1/jobs labeled ' . $label] = [$label, 'external'];
        }
        $launches['a script trigger'] = [Trigger::SOURCE_SCRIPT, Trigger::SOURCE_SCRIPT];

        return $launches;
    }

    #[DataProvider('launches')]
    public function testTheRouteDecidesHowTheRunFindsItsFilesAndWhatItJoins(string $label, string $origin): void
    {
        $result = $this->handler()->launch([
            'task_key'       => TaskKeys::of(ConvertToMkv::class),
            'target_paths'   => [self::PATH],
            'trigger_source' => $label,
            'origin'         => $origin,
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsArray($this->createdJob);
        self::assertSame([$label, $origin], [$this->createdJob['trigger_source'] ?? null, $this->createdJob['origin'] ?? null]);

        // Both collapses ask the queue, and neither accepts a person's or a schedule's run.
        self::assertCount(2, $this->joinTests);
        foreach ($this->joinTests as $joins) {
            foreach (self::PERSON_OR_SCHEDULE as $queued) {
                self::assertFalse($joins($queued), 'A run labeled ' . $label . ' joined a queued run from ' . $queued);
            }
            self::assertTrue($joins($origin), 'A run joins a queued run started the same way.');
        }

        // The worker reads the stored row back and seeds the run as BatchTaskAdapter does.
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 900, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'queued', 'trigger_source' => $label, 'origin' => $origin]));
        $context = new TaskExecutionContext($job->id, $job->taskKey, [], [self::PATH], null, [], $job->triggerSource, $job->origin);
        $runOptions = RunOptionsFactory::with();
        $runOptions->setStartedByPersonOrSchedule($context->startedByPersonOrSchedule());

        self::assertSame(FileSource::DISK, FileSource::effective($runOptions));
        self::assertFalse($context->belongsToASchedule());
        self::assertSame($label, $context->getTriggerSource());
    }

    /** A launch that names no origin takes its label, as every launch the app makes itself does. */
    public function testALaunchTheAppMakesTakesItsLabelAsItsOrigin(): void
    {
        self::assertSucceeded($this->handler()->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => [self::PATH], 'trigger_source' => 'manual']));

        self::assertSame('manual', $this->createdJob['origin'] ?? null);
        self::assertTrue($this->joinTests[0]('schedule'));
        self::assertFalse($this->joinTests[0]('sonarr'));
    }

    private function handler(): TaskHandler
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $jobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id' => 900, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'queued', 'target_paths_json' => json_encode([self::PATH]),
        ]))));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycle->method('createJob')->willReturnCallback(function (array $payload): Result {
            /** @var array<string, mixed> $payload */
            $this->createdJob = $payload;

            return Result::successWithInt(900);
        });
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $queue->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        // Another run holds the file, so the launch queues and asks both collapses.
        $queue->method('hasActiveJobForPath')->willReturn(Result::successWithBool(true));
        $queue->method('findQueuedDuplicateJob')->willReturnCallback(function (string $taskKey, array $paths, array $options, ?\Closure $mayJoin): Result {
            self::assertNotNull($mayJoin);
            $this->joinTests[] = static fn(string $origin): bool => $mayJoin(self::assertSucceeded(TaskJob::fromRow([
                'id' => 414, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'queued', 'origin' => $origin, 'target_paths_json' => json_encode([self::PATH]),
            ]))) === true;

            return Result::successWithInt(0);
        });
        $queue->method('findQueuedJobForPath')->willReturnCallback(function (string $path, array $taskKeys, array $plan, array $options, ?\Closure $mayJoin): Result {
            self::assertNotNull($mayJoin);
            $this->joinTests[] = static fn(string $origin): bool => $mayJoin(self::assertSucceeded(TaskJob::fromRow([
                'id' => 414, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'queued', 'origin' => $origin, 'target_paths_json' => json_encode([self::PATH]),
            ]))) === true;

            return Result::successWithInt(0);
        });
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('claimNextEligible')->willReturn(null);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(4);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            new TaskRegistry(),
            $jobs,
            $lifecycle,
            $queue,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(['/media']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }
}

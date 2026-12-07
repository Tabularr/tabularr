<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\SessionMembers;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Realtime\Mercure\MercurePublisher;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Triggers\Trigger;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\CopyFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsStoppedRunLogs;
use Tests\Support\Tasks\StoppedRunLogs;
use Tests\Support\Tasks\TaskKeys;

/**
 * A Retry or Run for real of a folder run finds its files where the run it repeats did, disk
 * or library, and still records the person who started it. A File List Source the run carried
 * wins, and the new run joins a person's queued run only when both find their files alike.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskLifecycleFileSourceTest extends TestCase
{
    use AssertsResults;
    use BuildsStoppedRunLogs;

    private const string FOLDER = '/media/TV/Show (2020)';

    /** @var array<string, string> each kind of start and an origin it records */
    private const array ORIGINS = [
        'a Sonarr trigger' => 'sonarr',
        'a Bazarr trigger' => 'bazarr',
        'a script trigger' => Trigger::SOURCE_SCRIPT,
        'an API call' => 'external',
        'the app' => 'watch',
        'a schedule' => ScheduledTaskLauncher::TRIGGER_SCHEDULE,
        'a schedule catch-up' => ScheduledTaskLauncher::TRIGGER_CATCHUP,
        'a schedule run now' => ScheduledTaskLauncher::TRIGGER_MANUAL,
        'a person' => 'manual',
        'the command line' => 'cli',
    ];

    private SqliteConnection $db;
    private TaskQueueRepository $queue;
    private TaskJobLifecycleRepository $lifecycle;

    /** @var list<array<mixed>> */
    private array $launches = [];

    /** @return iterable<string, array{string, string|null, string}> */
    public static function pairs(): iterable
    {
        foreach (self::ORIGINS as $start => $origin) {
            foreach ([null, 'automatic', 'disk', 'database'] as $fileSource) {
                foreach (['retry', 'runForReal', 'runForRealWhileWorking'] as $repeat) {
                    $label = sprintf('%s of a run %s started%s', match ($repeat) {
                        'retry' => 'Retry',
                        'runForReal' => 'Run for real',
                        default => 'Run for real while the dry run works',
                    }, $start, $fileSource === null ? '' : ' with File List Source ' . $fileSource);
                    yield $label => [$origin, $fileSource, $repeat];
                }
            }
        }
    }

    /**
     * The new run records a person, finds its files where the original did, keeps a File
     * List Source the original named, and joins a person's identical queued run only when both
     * find their files alike.
     */
    #[DataProvider('pairs')]
    public function testTheNewRunFindsItsFilesWhereTheOriginalDid(string $origin, ?string $fileSource, string $repeat): void
    {
        $options = ['dry_run' => true] + ($fileSource === null ? [] : ['file_source' => $fileSource]);
        $original = $this->job($origin, $options, $repeat === 'runForRealWhileWorking' ? 'running' : 'completed');

        $launch = $this->repeat($original, $repeat);

        self::assertSame('manual', $launch['trigger_source'], 'The new run records the person who started it.');
        self::assertSame('manual', $launch['origin'], 'The new run is a person\'s run.');
        $newOrigin = 'manual';
        $newOptions = $launch['options'];
        self::assertSame(
            self::effective($original->origin, $original->options),
            self::effective($newOrigin, $newOptions),
            'The new run finds its files where the original did.',
        );
        if ($fileSource !== null && $fileSource !== 'automatic') {
            self::assertSame($fileSource, $newOptions['file_source'] ?? null, 'A File List Source the original named wins.');
        }
        $pinned = !TaskExecutionContext::isPersonOrScheduleSource($origin) && in_array($fileSource, [null, 'automatic'], true);
        self::assertSame($pinned ? FileSource::DISK : $fileSource, $newOptions['file_source'] ?? null);

        // A person's queued run of the same folder with the same options, File List Source unset.
        $personOptions = $newOptions;
        unset($personOptions['file_source']);
        $queued = $this->queuePersonRun($personOptions);
        $joined = $this->joinedRun($newOptions);
        self::assertSame(
            self::effective($newOrigin, $newOptions) === self::effective('manual', $personOptions) && $newOptions === $personOptions,
            $joined === $queued,
            'The new run joins a person\'s queued run only when both find their files alike.',
        );
        if (TaskExecutionContext::isPersonOrScheduleSource($origin) && $fileSource === null) {
            self::assertSame($queued, $joined, 'A retry of a person\'s run still joins the same person\'s queued run.');
        }
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function apiRetries(): iterable
    {
        foreach (self::ORIGINS as $start => $origin) {
            foreach ([null, 'automatic', 'disk', 'database'] as $fileSource) {
                yield sprintf('an API retry of a run %s started%s', $start, $fileSource === null ? '' : ' with File List Source ' . $fileSource) => [$origin, $fileSource];
            }
        }
    }

    /**
     * An API call's retry records the API, as `POST /api/v1/jobs` does, so it never counts as
     * a person's run or joins one. It finds every file the original found: a File List Source the
     * original named is kept, a run no person started is walked again, and a person's run on
     * Automatic is walked as every API run is, which reaches every file the library lists.
     */
    #[DataProvider('apiRetries')]
    public function testAnApiRetryRecordsTheApiAndFindsTheFilesTheOriginalDid(string $origin, ?string $fileSource): void
    {
        $options = ['dry_run' => true] + ($fileSource === null ? [] : ['file_source' => $fileSource]);

        $launch = $this->repeat($this->job($origin, $options), 'retry', 'external');

        self::assertSame(['external', 'external'], [$launch['trigger_source'], $launch['origin']], 'The retry records the API.');
        self::assertSame($options['file_source'] ?? null, $launch['options']['file_source'] ?? null, 'The retry keeps the File List Source the original named and sets none.');
        $before = self::effective($origin, $options);
        $after = self::effective($launch['origin'], $launch['options']);
        if ($before !== $after) {
            self::assertSame([FileSource::AUTOMATIC, FileSource::DISK], [$before, $after], 'Only a person\'s run on Automatic is walked rather than read alike.');
        }

        $queued = $this->queuePersonRun($launch['options']);
        self::assertNotSame($queued, $this->joinedRun($launch['options'], $launch['origin']), 'The retry never joins a person\'s queued run.');
    }

    /** An API call's retry of a person's retry of a trigger's run keeps the Disk the first retry passed on. */
    public function testAnApiRetryOfAPersonsRetryStillWalks(): void
    {
        $options = $this->repeat($this->job('sonarr', ['dry_run' => true]), 'retry')['options'];
        $second = $this->repeat($this->job('manual', $options), 'retry', 'external');

        self::assertSame(FileSource::DISK, $second['options']['file_source'] ?? null);
    }

    /** A retry that walks the disk joins a person's queued run that chose Disk too. */
    public function testAWalkingRetryJoinsAPersonsQueuedRunThatChoseDisk(): void
    {
        $options = $this->repeat($this->job('sonarr', ['dry_run' => true]), 'retry')['options'];
        self::assertSame(FileSource::DISK, $options['file_source'] ?? null);

        $queued = $this->queuePersonRun(['dry_run' => true, 'file_source' => FileSource::DISK]);

        self::assertSame($queued, $this->joinedRun($options));
    }

    /** A retry of the retry walks as well, because the new run carries Disk with its options. */
    public function testARetryOfTheRetryStillWalks(): void
    {
        $options = $this->repeat($this->job('external', ['dry_run' => true]), 'retry')['options'];
        $second = $this->repeat($this->job('manual', $options), 'retry');

        self::assertSame(FileSource::DISK, $second['options']['file_source'] ?? null);
    }

    /** A task without File List Source, such as Copy Files, gets no option it would drop. */
    public function testATaskWithoutFileSourceGetsNoFileSource(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 7, 'task_key' => TaskKeys::of(CopyFiles::class), 'status' => 'completed',
            'trigger_source' => 'external', 'origin' => 'external',
            'target_paths_json' => json_encode([self::FOLDER]), 'options_json' => json_encode(['dry_run' => true]),
        ]));
        $launch = $this->repeat($job, 'retry');

        self::assertArrayNotHasKey('file_source', $launch['options']);
    }

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $factory = new SqliteRunnerFactory();
        $this->queue = new TaskQueueRepository($main, $factory, $logger, new TaskRegistry(), resultHandler: new ResultHandler($logger), sameFile: new \App\Core\Files\SameFileOnDisk(null));
        $this->lifecycle = new TaskJobLifecycleRepository(new SystemMonotonicClock(), $main, $factory, $logger, $this->queue, new JobListedFileRepository($main, $factory, $logger), self::createStub(TaskEndNotifier::class), StoppedRunLogs::inDirectory(), self::createStub(StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
    }

    /**
     * The source a run with `$options` reads, started from `$origin`, as `BatchTaskAdapter`
     * seeds it.
     *
     * @param array<string, mixed> $options
     */
    private static function effective(string $origin, array $options): string
    {
        $runOptions = RunOptionsFactory::with(array_key_exists('file_source', $options) ? ['file_source' => $options['file_source']] : []);
        $runOptions->setStartedByPersonOrSchedule(TaskExecutionContext::isPersonOrScheduleSource($origin));

        return FileSource::effective($runOptions);
    }

    /** @param array<string, mixed> $options */
    private function job(string $origin, array $options, string $status = 'completed'): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => 7, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => $status,
            'trigger_source' => $origin === 'external' ? 'manual' : $origin, 'origin' => $origin,
            'target_paths_json' => json_encode([self::FOLDER]), 'options_json' => json_encode($options),
        ]));
    }

    /** @return array{trigger_source: mixed, origin: string, options: array<string, mixed>} what the repeat's launch asked for */
    private function repeat(TaskJob $job, string $repeat, string $origin = TaskLifecycleService::PERSON): array
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject($job));
        $jobs->method('setReviewed')->willReturn(Result::successWithInt(0));
        // The dry run has no real run yet, so Run for Real launches one.
        $jobs->method('realRunIdsOf')->willReturn(Result::successWithArray([]));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launches[] = $input;

            return Result::successWithArray(['job_id' => 99]);
        });
        // A dry run that still works is stopped once its real run launched.
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('requestCancel')->willReturn(Result::successWithInt(1));
        $lifecycle->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishJobQueued')->willReturn(Result::success());
        $service = new TaskLifecycleService(
            $handler,
            $jobs,
            $lifecycle,
            $mercure,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            self::createStub(TaskFileHistoryRepository::class),
            new SessionMembers(),
            new TaskRegistry(),
            self::stoppedRunLog(),
            self::createStub(StoppedRunEvent::class),
            self::noProviderLaneStates(),
        );

        self::assertSucceeded($repeat === 'retry' ? $service->retry($job->id, $origin) : $service->runForReal($job->id));
        $launch = array_pop($this->launches);
        self::assertIsArray($launch);
        self::assertIsArray($launch['options']);
        $options = [];
        foreach ($launch['options'] as $key => $value) {
            $options[(string) $key] = $value;
        }

        // A launch that names no origin records its label as one.
        $recorded = $launch['origin'] ?? $launch['trigger_source'] ?? null;
        self::assertIsString($recorded);

        return ['trigger_source' => $launch['trigger_source'] ?? null, 'origin' => $recorded, 'options' => $options];
    }

    /** @param array<string, mixed> $options */
    private function queuePersonRun(array $options): int
    {
        return self::assertSucceeded($this->lifecycle->createJob([
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'task_key' => TaskKeys::of(ConvertToMkv::class),
            'status' => 'queued',
            'target_paths' => [self::FOLDER],
            'trigger_source' => 'manual',
            'origin' => 'manual',
            'options' => $options,
        ]));
    }

    /**
     * The queued run a launch from `$origin` with `$options` joins, as `TaskHandler::launch()`
     * asks the queue, or 0.
     *
     * @param array<string, mixed> $options
     */
    private function joinedRun(array $options, string $origin = TaskLifecycleService::PERSON): int
    {
        $startsByPerson = TaskExecutionContext::isPersonOrScheduleSource($origin);
        $mayJoin = static fn(TaskJob $queued): bool => TaskExecutionContext::isPersonOrScheduleSource($queued->origin) === $startsByPerson;

        return self::assertSucceeded($this->queue->findQueuedDuplicateJob(TaskKeys::of(ConvertToMkv::class), [self::FOLDER], $options, $mayJoin));
    }
}

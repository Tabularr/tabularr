<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Services\WorkFolderService;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskResultProfile;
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
use App\Tasks\User\Convert\ConvertToMkv;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\TitleTagPolicyFixture;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A mutating launch on a large selection reaches the title-tag policy guard and gets its
 * verdict, whatever the number of targets.
 *
 * The guard runs against the real schema here. {@see \Tests\Unit\Library\TitleTags\TitleTagPolicyServiceTest}
 * holds the matching rules. This file is about the launch that carries more targets than
 * SQLite's expression depth allows in one statement.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerTitleTagPolicyTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const string PROTECTED = '/media/Movies/Protected/Movie.mkv';
    private const int TARGET_COUNT = 1500;

    private SqliteConnection $db;
    private TitleTagPolicyService $policies;

    /** @var array<string, mixed> the task's own option defaults */
    private array $defaults = [];

    /** @var array<string, mixed>|null the payload a job row would have been created from */
    private ?array $createdJob = null;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $this->policies = new TitleTagPolicyService(
            $mainDatabase,
            $logger,
            $runnerFactory,
            new MediaWriteTransaction($mainDatabase, $logger, $runnerFactory),
            TitleTagPolicyFixture::noTitlePaths(),
        );

        $now = '2026-09-23 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
             VALUES (1, 'protected', 'protected', 'protected', '{$now}', '{$now}');
             INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
             VALUES (1, 'Protected', '/media/Movies/Protected', 'movie', '{$now}', '{$now}');
             INSERT INTO media_items (id, media_title_id, created_at, updated_at)
             VALUES (10, 1, '{$now}', '{$now}');
             INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (100, 10, '" . self::PROTECTED . "', 'Movie.mkv', 'mkv', 1, 1, '{$now}');
             INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES (1, 1, 'person', '', '{$now}');",
        ));
        $saved = $this->policies->save(null, 'Keep it', 'block_mutation', true, [1]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testALaunchOnThousandsOfUntaggedFilesIsQueued(): void
    {
        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => self::untaggedTargets(),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotNull($this->createdJob, 'The launch reached the job insert.');
    }

    /**
     * A launch leaves the process environment as it found it.
     *
     * The web process and the task worker are long-lived, and every later spawn inherits
     * their environment. On Windows, PHP 8.5.7's `proc_open()` with an environment array
     * ends the calling process with 0xC0000409 once one value reaches 32,253 characters,
     * and these 1500 targets joined are 54,779.
     */
    public function testALaunchOnThousandsOfFilesLeavesTheEnvironmentUnchanged(): void
    {
        $before = getenv();

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => self::untaggedTargets(),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($before, getenv());
    }

    public function testOneProtectedFileAmongThousandsRefusesTheLaunch(): void
    {
        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [...self::untaggedTargets(), self::PROTECTED],
        ]);

        self::assertTrue($result->isFailure());
        self::assertSame('Convert to MKV cannot run: the safety policy "Keep it" protects Movie.mkv.', $result->getMessage());
        self::assertNull($this->createdJob, 'A refused launch must not create a job.');
    }

    /** A folder that only holds a protected title starts, because its run skips the protected files. */
    public function testALaunchOnTheLibraryHoldingAProtectedTitleIsQueued(): void
    {
        $result = $this->handler()->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => ['/media/Movies']]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotNull($this->createdJob);
    }

    /** A task that runs dry unless told otherwise satisfies Require Dry Run with no option posted. */
    public function testATaskWhoseDefaultIsADryRunIsJudgedByIt(): void
    {
        $saved = $this->policies->save(1, 'Keep it', 'require_dry_run', true, [1]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $launch = fn(array $options): Result => $this->handler()->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => [self::PROTECTED], 'options' => $options]);

        $this->defaults = ['dry_run' => true];
        self::assertTrue($launch([])->isSuccess());
        self::assertTrue($launch(['dry_run' => false])->isFailure());
        $this->defaults = [];
        self::assertTrue($launch([])->isFailure());
        self::assertTrue($launch(['dry_run' => true])->isSuccess());
    }

    /** @return list<string> */
    private static function untaggedTargets(): array
    {
        $targets = [];
        for ($index = 0; $index < self::TARGET_COUNT; $index++) {
            $targets[] = '/media/Movies/Film ' . $index . '/Film ' . $index . '.mkv';
        }
        return $targets;
    }

    private function definition(): TaskDefinition
    {
        return new TaskDefinition(
            TaskKeys::of(ConvertToMkv::class),
            'App\\Tasks\\User\\Convert\\ConvertToMkv',
            'Convert to MKV',
            'desc',
            true,   // canRunParallel
            true,   // allowDuplicateWhileRunning
            4,      // parallelLimit
            TaskDefinition::SCOPE_USER,
            [],
            $this->defaults,
            'fa-bolt',
            'conversion',
            true,   // supportsMultiSelect
            false,  // offersUndo
            [],     // resultColumns
            true,   // mutatesFiles, which is what sends the launch through the policy guard
            false,  // requiresPlan
            null,   // planClass
            TaskResultProfile::Mutation,
        );
    }

    private function handler(): TaskHandler
    {
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($this->definition());
        $registry->method('mutatingTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class)]);

        $lifecycleRepo = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycleRepo->method('createJob')->willReturnCallback(function (array $payload): Result {
            /** @var array<string, mixed> $payload */
            $this->createdJob = $payload;

            return Result::successWithInt(900);
        });

        $repo = self::createStub(TaskJobRepository::class);
        $repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $repo->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id'                => 900,
            'task_key'           => TaskKeys::of(ConvertToMkv::class),
            'status'            => 'queued',
            'target_paths_json' => '[]',
        ]))));

        $queueRepo = self::createStub(TaskQueueRepository::class);
        $queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $queueRepo->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $queueRepo->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));

        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('allTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class)]);
        $gate->method('claimNextEligible')->willReturn(null);

        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(0);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            $registry,
            $repo,
            $lifecycleRepo,
            $queueRepo,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler($logger),
            $logger,
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(['/media/Movies']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
            null,
            $this->policies,
        );
    }
}

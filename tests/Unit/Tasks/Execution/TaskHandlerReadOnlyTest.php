<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Files\WritePolicy;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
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
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * The launch-time half of "Library Access: Read only", which refuses a writing task before a
 * job exists.
 *
 * It is the first of three layers, and the only one that can say no while the user is still
 * looking at the button they pressed. The batch loop and `FileTransfer` catch what reaches
 * them another way, and neither can report a refusal to a browser.
 *
 * Two directions fail quietly if this regresses. A finder refused takes away the read-only
 * work the setting exists to keep, and a writing task waved through changes files on an
 * install whose owner said not to.
 *
 * See docs/LIBRARY_ACCESS.md "The three layers".
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerReadOnlyTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /** @var list<string> */
    private const array LIBRARY_ROOTS = ['/media/Movies', '/media/Archive'];

    private const string FINDER_TASK = 'find';
    private const string PATH = '/media/Movies/Dune (2021)/Dune.mkv';
    private const string ARCHIVED_PATH = '/media/Archive/Dune (2021)/Dune.mkv';

    /** @var TaskRegistry&Stub */
    private TaskRegistry $registry;
    /** @var TaskJobRepository&Stub */
    private TaskJobRepository $repo;
    /** @var TaskJobLifecycleRepository&Stub */
    private TaskJobLifecycleRepository $lifecycleRepo;
    /** @var TaskQueueRepository&Stub */
    private TaskQueueRepository $queueRepo;
    /** @var QueuedJobGate&Stub */
    private QueuedJobGate $gate;

    private SpyLogger $logger;

    /** @var array<string, mixed>|null the payload a job row would have been created from */
    private ?array $createdJob = null;

    protected function setUp(): void
    {
        $this->registry = self::createStub(TaskRegistry::class);
        $this->repo = self::createStub(TaskJobRepository::class);
        $this->lifecycleRepo = self::createStub(TaskJobLifecycleRepository::class);
        $this->queueRepo = self::createStub(TaskQueueRepository::class);
        $this->gate = self::createStub(QueuedJobGate::class);
        $this->logger = new SpyLogger();
        $this->createdJob = null;

        $this->registry->method('mutatingTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class)]);
        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $this->lifecycleRepo->method('createJob')->willReturnCallback(function (array $payload): Result {
            /** @var array<string, mixed> $payload */
            $this->createdJob = $payload;

            return Result::successWithInt(900);
        });

        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->repo->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id'                => 900,
            'task_key'           => TaskKeys::of(ConvertToMkv::class),
            'status'            => 'queued',
            'target_paths_json' => json_encode([self::PATH]),
        ]))));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $this->queueRepo->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $this->gate->method('allTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class)]);
        $this->gate->method('claimNextEligible')->willReturn(null);
    }

    public function testAWritingTaskIsRefusedByNameWhileTheInstallIsReadOnly(): void
    {
        $this->registry->method('get')->willReturn($this->definition(writesFiles: true));

        $result = $this->handler(FixedWritePolicy::globallyReadOnly())->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::PATH],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Convert to MKV cannot run', $result->getMessage());
        self::assertStringContainsString(WritePolicy::GLOBAL_READ_ONLY_MESSAGE, $result->getMessage());
        self::assertNull($this->createdJob, 'a refused launch must not create a job');
    }

    /**
     * The returned warning is the refusal's one Events row, logged once by the caller, and
     * the handler's own line is a notice.
     */
    public function testTheRefusalIsOneWarningTheCallerLogs(): void
    {
        $this->registry->method('get')->willReturn($this->definition(writesFiles: true));

        $result = $this->handler(FixedWritePolicy::globallyReadOnly())->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::PATH],
        ]);

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
        self::assertNotEmpty(
            $this->logger->messagesAt(LogLevel::Notice),
            'a refusal the user cannot see in the log is a silent one',
        );
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /**
     * Read only stops file changes and nothing else. A finder, an analyzer and the scans
     * keep working, which is the whole proposition of the setting.
     */
    public function testAFinderStillLaunchesWhileTheInstallIsReadOnly(): void
    {
        $this->registry->method('get')->willReturn($this->definition(writesFiles: false, label: 'Find'));

        $result = $this->handler(FixedWritePolicy::globallyReadOnly())->launch([
            'task_key'      => self::FINDER_TASK,
            'target_paths' => [self::PATH],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotNull($this->createdJob);
    }

    /**
     * A dry run is still a launch of a writing task. Letting it through would report a plan
     * the real run then refuses, which puts the surprise on the run the user meant.
     */
    public function testADryRunOfAWritingTaskIsRefusedToo(): void
    {
        $this->registry->method('get')->willReturn($this->definition(writesFiles: true));

        $result = $this->handler(FixedWritePolicy::globallyReadOnly())->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::PATH],
            'options'      => ['dry_run' => true],
        ]);

        self::assertTrue($result->isFailure());
        self::assertNull($this->createdJob);
    }

    /** With no targets at all there is still a general setting to answer to. */
    public function testAWholeLibrarySweepOfAWritingTaskIsRefused(): void
    {
        $this->registry->method('get')->willReturn($this->definition(writesFiles: true));

        $result = $this->handler(FixedWritePolicy::globallyReadOnly())->launch(['task_key' => TaskKeys::of(ConvertToMkv::class)]);

        self::assertTrue($result->isFailure());
    }

    /**
     * A writable install with one read-only library. The named path decides, and the refusal
     * names the library rather than the general setting.
     */
    public function testANamedPathUnderAReadOnlyLibraryIsRefused(): void
    {
        $this->registry->method('get')->willReturn($this->definition(writesFiles: true));

        $result = $this->handler(FixedWritePolicy::readOnlyUnder(['/media/Archive']))->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::ARCHIVED_PATH],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('This library is read only', $result->getMessage());
        self::assertNull($this->createdJob);
    }

    /**
     * One refused path refuses the whole launch rather than trimming the list. A user who
     * picked files should hear no instead of getting a partial run to reconcile afterwards.
     */
    public function testOneRefusedPathRefusesTheWholeLaunch(): void
    {
        $this->registry->method('get')->willReturn($this->definition(writesFiles: true));

        $result = $this->handler(FixedWritePolicy::readOnlyUnder(['/media/Archive']))->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::PATH, self::ARCHIVED_PATH],
        ]);

        self::assertTrue($result->isFailure());
        self::assertNull($this->createdJob);
    }

    public function testAPathUnderAWritableLibraryStillLaunches(): void
    {
        $this->registry->method('get')->willReturn($this->definition(writesFiles: true));

        $result = $this->handler(FixedWritePolicy::readOnlyUnder(['/media/Archive']))->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::PATH],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotNull($this->createdJob);
    }

    /** A finder reads a read-only library, so its paths are never asked about. */
    public function testAFinderRunsAgainstAReadOnlyLibrary(): void
    {
        $this->registry->method('get')->willReturn($this->definition(writesFiles: false, label: 'Find'));

        $result = $this->handler(FixedWritePolicy::readOnlyUnder(['/media/Archive']))->launch([
            'task_key'      => self::FINDER_TASK,
            'target_paths' => [self::ARCHIVED_PATH],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function definition(bool $writesFiles, string $label = 'Convert to MKV'): TaskDefinition
    {
        return new TaskDefinition(
            TaskKeys::of(ConvertToMkv::class),
            'App\\Tasks\\User\\Convert\\ConvertToMkv',
            $label,
            'desc',
            true,   // canRunParallel
            true,   // allowDuplicateWhileRunning
            4,      // parallelLimit
            TaskDefinition::SCOPE_USER,
            [],
            [],
            'fa-bolt',
            'conversion',
            true,   // supportsMultiSelect
            false,  // offersUndo
            [],     // resultColumns
            false,  // mutatesFiles, so the per-path conflict query stays out of these cases
            false,  // requiresPlan
            null,   // planClass
            TaskResultProfile::Mutation,
            true,   // masterOptions
            [],     // hiddenSharedOptions
            [],     // acceptedSharedOptions
            true,   // showInTaskPicker
            [],     // requiredTools
            '',     // changeVerb
            '',     // processedVerb
            false,  // acceptsOutsideLibraryPaths
            $writesFiles,
        );
    }

    private function handler(WritePolicy $writePolicy): TaskHandler
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(0);

        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            $this->registry,
            $this->repo,
            $this->lifecycleRepo,
            $this->queueRepo,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler($this->logger),
            $this->logger,
            $publisher,
            $config,
            $this->gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(self::LIBRARY_ROOTS),
            $writePolicy,
            new LaunchOptionSanitizer($this->logger),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }
}

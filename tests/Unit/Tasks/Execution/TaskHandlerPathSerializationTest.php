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
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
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
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Launch-time per-path serialization. This is the regression guard for the
 * lost-update bug: a Sonarr webhook that fires `remove-subtitles-in-other-languages` while
 * `convert-vtt-subtitles-to-srt-tracks` is already working the same file must NOT launch a
 * second concurrent worker on that file. Both rewrite the file in place and the
 * last install wins, silently discarding the other task's work. The new job is
 * queued behind the active one and drained when the path frees.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerPathSerializationTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    /**
     * The library this test's paths are in. TaskHandler refuses a launch naming a target
     * outside every configured root, so a fixture path has to be inside one.
     *
     * @var list<string>
     */
    private const array LIBRARY_ROOTS = ['/media'];

    /** @var TaskRegistry&Stub */
    private TaskRegistry $registry;
    /** @var TaskJobRepository&Stub */
    private TaskJobRepository $repo;
    /** @var TaskJobLifecycleRepository&Stub */
    private TaskJobLifecycleRepository $lifecycleRepo;
    /** @var TaskQueueRepository&MockObject */
    private TaskQueueRepository $queueRepo;
    /** @var QueuedJobGate&MockObject */
    private QueuedJobGate $gate;
    /** @var Config&Stub */
    private Config $config;
    /** @var MercurePublisher&MockObject */
    private MercurePublisher $publisher;

    /**
 * The payload the last launch handed to `createJob()`.
 *
 * @var array<string, mixed>
 */
    private array $capturedCreateJobPayload = [];

    protected function setUp(): void
    {
        $this->registry = self::createStub(TaskRegistry::class);
        $this->repo = self::createStub(TaskJobRepository::class);
        $this->lifecycleRepo = self::createStub(TaskJobLifecycleRepository::class);
        $this->queueRepo = $this->createMock(TaskQueueRepository::class);
        $this->gate = $this->createMock(QueuedJobGate::class);
        $this->config = self::createStub(Config::class);
        $this->config->method('getIntSetting')->willReturn(4);
        $this->config->method('settingInt')->willReturn(4);
        $this->publisher = $this->createMock(MercurePublisher::class);
        $this->publisher->method('publishJobQueued')->willReturn(Result::success());
        $this->registry->method('mutatingTaskKeys')->willReturn([TaskKeys::of(RemoveNonEnglishSubtitles::class)]);
    }

    /** @param list<string>|null $roots the library folders, the fixture's own unless given */
    private function handler(?array $roots = null): TaskHandler
    {
        return new TaskHandler(
            $this->registry,
            $this->repo,
            $this->lifecycleRepo,
            $this->queueRepo,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $this->publisher,
            $this->config,
            $this->gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots($roots ?? self::LIBRARY_ROOTS),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }

    private function userDefinition(): TaskDefinition
    {
        return new TaskDefinition(
            TaskKeys::of(RemoveNonEnglishSubtitles::class),
            'App\\Tasks\\User\\Subtitles\\RemoveNonEnglishSubtitles',
            'Remove Subtitles in Other Languages',
            'desc',
            true,   // canRunParallel
            true,   // allowDuplicateWhileRunning
            2,      // parallelLimit
            TaskDefinition::SCOPE_USER,
            [],
            [],
        );
    }

    private function jobRow(int $id, string $status): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id'                => $id,
            'task_key'           => TaskKeys::of(RemoveNonEnglishSubtitles::class),
            'status'            => $status,
            'target_paths_json' => json_encode(['/media/a.mkv']),
        ]));
    }

    public function testQueuesBehindADifferentTaskAlreadyWorkingTheSameFile(): void
    {
        $path = '/media/a.mkv';
        $this->registry->method('get')->willReturn($this->userDefinition());
        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));

        // The exclusivity check is scoped to mutating task ids and matches the EXACT
        // file (last arg true). Another mutating job holding the file returns true to
        // the launch must queue, not spawn. The argument shape fails loudly if the
        // scoping/matching regresses.
        $this->queueRepo->expects($this->once())
            ->method('hasActiveJobForPath')
            ->with($path, [TaskKeys::of(RemoveNonEnglishSubtitles::class)], null, false, true)
            ->willReturn(Result::successWithBool(true));

        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        // No identical same-task request already queued to nothing to collapse into,
        // by either route: the exact-launch check (task + path set + options) or the
        // single-path overlap check that collapses webhook storms.
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('findQueuedJobForPath')->willReturn(Result::successWithInt(0));
        $this->lifecycleRepo->method('createJob')->willReturn(Result::successWithInt(555));
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->jobRow(555, 'queued')));

        // Drain finds nothing eligible (the path is busy) to no worker spawned.
        $this->gate->method('allTaskKeys')->willReturn([TaskKeys::of(RemoveNonEnglishSubtitles::class)]);
        $this->gate->method('claimNextEligible')->willReturn(null);

        $result = $this->handler()->launch([
            'task_key'        => TaskKeys::of(RemoveNonEnglishSubtitles::class),
            'target_paths'   => [$path],
            'trigger_source' => 'webhook',
        ]);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        $this->assertSame('queued', $value['status']);
        $this->assertTrue($value['queued_only']);
    }

    // launchDeferred()

    /**
 * A file-safe task (mutatesFiles=false) so the per-path exclusivity query is
 * skipped. Keeps the launch scenario minimal for the deferred-path test.
 */
    private function safeDefinition(): TaskDefinition
    {
        return new TaskDefinition(
            TaskKeys::scan('scan-and-update'),
            'App\\Tasks\\System\\LibraryScanSystemTask',
            'Scan & Update',
            'desc',
            true,   // canRunParallel
            true,   // allowDuplicateWhileRunning
            2,      // parallelLimit
            TaskDefinition::SCOPE_SYSTEM,
            [],
            [],
            'fa-bolt',
            'general',
            false,  // supportsMultiSelect
            false,  // offersUndo
            [],     // resultColumns
            false,  // mutatesFiles to file-safe
        );
    }

    public function testLaunchDeferredCreatesTheJobWithoutPublishingOrDraining(): void
    {
        $this->registry->method('get')->willReturn($this->safeDefinition());
        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->lifecycleRepo->method('createJob')->willReturn(Result::successWithInt(700));

        // The deferred path must NOT publish to Mercure synchronously.
        $this->publisher->expects(self::never())->method('publishJobQueued');
        // And must NOT drain the queue (no worker spawn, no gate claim).
        $this->gate->expects(self::never())->method('claimNextEligible');

        $result = $this->handler()->launchDeferred([
            'task_key'        => TaskKeys::scan('scan-and-update'),
            'target_paths'   => ['/media/Series/Show'],
            'trigger_source' => 'auto-missing',
        ]);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        // Deferred ⇒ always queued (the job starts on the next natural drain).
        $this->assertSame('queued', $value['status']);
        $this->assertTrue($value['queued_only']);
    }

    /**
     * Select All in the folder picker sends every folder of a parent, and the run records the
     * parent in their place, because it finds the same files much faster. A folder of the
     * parent's that was left out keeps the run on the folders as they were chosen.
     */
    public function testEveryFolderOfAParentIsRecordedAsTheParent(): void
    {
        $library = $this->createTemporaryDirectory('whole_parent') . '/whole_parent/Series';
        foreach (['Alpha', 'Beta', 'Gamma'] as $show) {
            mkdir($library . '/' . $show, 0777, true);
        }
        $this->registry->method('get')->willReturn($this->safeDefinition());
        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $recorded = [];
        $this->lifecycleRepo->method('createJob')->willReturnCallback(static function (array $payload) use (&$recorded): Result {
            $recorded[] = $payload['target_paths'] ?? null;

            return Result::successWithInt(702);
        });

        foreach ([['Alpha', 'Beta', 'Gamma'], ['Alpha', 'Gamma']] as $shows) {
            $launched = $this->handler([$library])->launchDeferred([
                'task_key'        => TaskKeys::scan('scan-and-update'),
                'target_paths'   => array_map(static fn(string $show): string => $library . '/' . $show, $shows),
                'trigger_source' => 'manual',
            ]);
            self::assertTrue($launched->isSuccess(), $launched->getMessage());
        }

        self::assertSame([[$library], [$library . '/Alpha', $library . '/Gamma']], $recorded);
    }

    /**
     * Files that were named stay the files, even when they are every file their folder holds, as
     * the two episodes of a season that Sonarr just imported are. A run on named files reads them
     * from disk and takes them from the media manager that wrote them, while a run on their folder
     * may list its files from the library, which does not hold a new file yet, and takes whatever
     * arrives in the folder before it starts.
     */
    public function testNamedFilesAreNeverRecordedAsTheirFolder(): void
    {
        $season = $this->createTemporaryDirectory('named_files') . '/named_files/Series/Alpha/Season 01';
        mkdir($season, 0777, true);
        $episodes = [$season . '/Alpha - S01E01.mkv', $season . '/Alpha - S01E02.mkv'];
        foreach ($episodes as $episode) {
            touch($episode);
        }
        $this->registry->method('get')->willReturn($this->safeDefinition());
        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $recorded = [];
        $this->lifecycleRepo->method('createJob')->willReturnCallback(static function (array $payload) use (&$recorded): Result {
            $recorded[] = $payload['target_paths'] ?? null;

            return Result::successWithInt(703);
        });

        $launched = $this->handler([dirname($season, 2)])->launchDeferred([
            'task_key'        => TaskKeys::scan('scan-and-update'),
            'target_paths'    => $episodes,
            'trigger_source'  => 'sonarr',
            'writer_handover' => true,
        ]);

        self::assertTrue($launched->isSuccess(), $launched->getMessage());
        self::assertSame([$episodes], $recorded);
    }

    public function testNormalLaunchStillPublishesAndDrains(): void
    {
        // Only the deferred path skips the publish
        // + drain. A normal launch() keeps byte-identical behavior.
        $this->registry->method('get')->willReturn($this->safeDefinition());
        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->lifecycleRepo->method('createJob')->willReturn(Result::successWithInt(701));
        // The post-drain status query (drain found nothing eligible to still queued).
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->jobRow(701, 'queued')));

        // Normal launch publishes the queued transition and drains the queue.
        $this->publisher->expects(self::atLeastOnce())
            ->method('publishJobQueued')
            ->willReturn(Result::success());
        $this->gate->method('allTaskKeys')->willReturn([TaskKeys::scan('scan-and-update')]);
        $this->gate->method('claimNextEligible')->willReturn(null);

        $result = $this->handler()->launch([
            'task_key'        => TaskKeys::scan('scan-and-update'),
            'target_paths'   => ['/media/Series/Show'],
            'trigger_source' => 'manual',
        ]);

        $this->assertTrue($result->isSuccess());
    }

    // writer handover. What reaches the job row

    /**
 * The declaration a launching endpoint made is what gets persisted, so the
 * worker can read it back off the row minutes later.
 */
    public function testADeclaredHandoverReachesTheJobRow(): void
    {
        $payload = $this->captureCreateJobPayload([
            'task_key'         => TaskKeys::scan('scan-and-update'),
            'target_paths'    => ['/media/Series/Show/S01E01.en.srt'],
            'trigger_source'  => 'bazarr',
            'writer_handover' => true,
        ]);

        $this->assertTrue($payload['writer_handover']);
    }

    /**
 * A declaration with no named paths is never persisted as one. The registry
 * matches the paths the launch NAMED, so an empty list could only ever record a
 * true that can never match. And storing it would misreport, on the job row and
 * in every later reading of it, that somebody had vouched for something.
 */
    public function testADeclarationWithoutTargetPathsIsNotPersisted(): void
    {
        $payload = $this->captureCreateJobPayload([
            'task_key'         => TaskKeys::scan('scan-and-update'),
            'target_paths'    => [],
            'trigger_source'  => 'bazarr',
            'writer_handover' => true,
        ]);

        $this->assertFalse($payload['writer_handover']);
    }

    /**
     * A target path reaches the job row as it was given, so a name that ends in a space keeps
     * it and matches the plan's entry, and only a blank path is dropped. A trimmed target once
     * gave a folder rename a second, skipped job item for one file.
     */
    public function testATargetPathKeepsItsTrailingSpaceAndABlankOneIsDropped(): void
    {
        $spaced = '/media/Series/Show/S01E19 - Trailing Space.mkv ';
        $payload = $this->captureCreateJobPayload([
            'task_key'        => TaskKeys::scan('scan-and-update'),
            'target_paths'   => [$spaced, '  ', ''],
            'trigger_source' => 'manual',
        ]);

        $this->assertSame([$spaced], $payload['target_paths']);
    }

    /** And a launch that declared nothing records nothing. Every internal caller. */
    public function testALaunchThatDeclaredNothingPersistsNoHandover(): void
    {
        $payload = $this->captureCreateJobPayload([
            'task_key'        => TaskKeys::scan('scan-and-update'),
            'target_paths'   => ['/media/Series/Show/S01E01.en.srt'],
            'trigger_source' => 'manual',
        ]);

        $this->assertFalse($payload['writer_handover']);
    }

    /**
 * Run one launch and hand back the payload that reached `createJob()`.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
    private function captureCreateJobPayload(array $input): array
    {
        $this->registry->method('get')->willReturn($this->safeDefinition());
        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->repo->method('getById')->willReturn(Result::successWithObject($this->jobRow(800, 'queued')));
        $this->gate->method('allTaskKeys')->willReturn([TaskKeys::scan('scan-and-update')]);
        $this->gate->method('claimNextEligible')->willReturn(null);

        $this->capturedCreateJobPayload = [];
        $this->lifecycleRepo->method('createJob')->willReturnCallback(
            function (array $payload): Result {
                // Narrowed rather than annotated: the mock hands back a plain array,
                // and createJob's own contract is a string-keyed payload.
                $captured = [];
                foreach ($payload as $key => $value) {
                    if (is_string($key)) {
                        $captured[$key] = $value;
                    }
                }
                $this->capturedCreateJobPayload = $captured;

                return Result::successWithInt(800);
            },
        );

        $result = $this->handler()->launch($input);
        $this->assertTrue($result->isSuccess(), 'launch failed: ' . $result->getMessage());
        $this->assertArrayHasKey(
            'writer_handover',
            $this->capturedCreateJobPayload,
            'the launch must state a declaration either way',
        );

        return $this->capturedCreateJobPayload;
    }
}

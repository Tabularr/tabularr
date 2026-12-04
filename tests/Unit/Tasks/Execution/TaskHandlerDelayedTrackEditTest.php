<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\TrackEdit\TrackEditPlanAtStart;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\BuildsTrackEditLaunchPlanners;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A delayed Edit Tracks launch, such as a Bazarr trigger's, which waits for its files to settle,
 * plans its files when its run starts rather than at the call, so a video that lands in a named
 * folder during the wait is in the run. The call is answered with the checks that need no plan,
 * and the job keeps the presets as they were at the call. A launch that is not delayed plans at
 * the call as before.
 */
final class TaskHandlerDelayedTrackEditTest extends TestCase
{
    use BuildsTrackEditLaunchPlanners;

    /** @var array<mixed>|null */
    private ?array $created = null;

    public function testADelayedLaunchKeepsItsPresetsOnTheJobAndPlansNoFileAtTheCall(): void
    {
        $result = $this->handler(self::presets([self::preset(['version' => 2, 'audio' => ['names' => ['mode' => 'language_name']]])]))
            ->launchDelayed(['preset_ids' => [7], 'target_paths' => ['D:/Media/Show/Season 1'], 'trigger_source' => 'bazarr', 'origin' => 'bazarr'], 135);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsArray($this->created);
        self::assertSame([], $this->created['plan'], 'No plan is made at the call.');
        self::assertSame(['D:/Media/Show/Season 1'], $this->created['target_paths'], 'The run reads the folder it names.');
        $options = $this->created['options'];
        self::assertIsArray($options);
        $kept = TrackEditPlanAtStart::fromOptions(Cast::toStringKeyedArray($options));
        self::assertNotNull($kept, 'The job keeps what the run plans with.');
        self::assertSame([7], array_map(static fn(TaskPreset $preset): int => $preset->id, $kept->presets));
        self::assertTrue($kept->walksFolders, 'A trigger reads its named folders from the disk.');
        $answer = $result->getValue();
        self::assertIsArray($answer);
        self::assertArrayNotHasKey('skipped_files', $answer);
    }

    /** A preset whose recipe does not parse needs no plan to refuse, so the call is still refused for it. */
    public function testADelayedLaunchWithAPresetThatDoesNotParseIsRefusedAtTheCall(): void
    {
        $result = $this->handler(self::presets([self::preset(['version' => 2, 'audio' => ['keep' => 'everything']])]))
            ->launchDelayed(['preset_ids' => [7], 'target_paths' => ['D:/Media/Show/Season 1'], 'trigger_source' => 'bazarr', 'origin' => 'bazarr'], 135);

        self::assertTrue($result->isInvalidArgumentFailure(), $result->getMessage());
        self::assertNull($this->created);
    }

    private function handler(TaskPresetRepository $presets): TaskHandler
    {
        $logger = new SpyLogger();
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(new TaskDefinition(
            key: TaskKeys::of(EditTracks::class),
            className: EditTracks::class,
            label: 'Edit Tracks',
            description: '',
            canRunParallel: true,
            allowDuplicateWhileRunning: true,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            planClass: TrackEditPlan::class,
        ));
        $repo = self::createStub(TaskJobRepository::class);
        $repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycle->method('createJob')->willReturnCallback(function (array $payload): Result {
            $this->created = $payload;

            return Result::successWithInt(41);
        });
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $queue->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $queue->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $queue->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $config = self::createStub(Config::class);
        $config->method('getIntSetting')->willReturn(4);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());
        $mediaFiles = $this->createMock(MediaFileRepository::class);
        $mediaFiles->expects(self::never())->method('findFileById');

        return new TaskHandler(
            $registry,
            $repo,
            $lifecycle,
            $queue,
            $presets,
            self::createStub(TaskWorkerLauncher::class),
            $mediaFiles,
            new ResultHandler($logger),
            $logger,
            $publisher,
            $config,
            self::createStub(QueuedJobGate::class),
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(['D:/Media']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            self::createStub(WorkFolderService::class),
            $this->trackEditLaunchPlanner(self::createStub(MediaFileRepository::class), $logger),
        );
    }

    /** @param list<TaskPreset> $presets */
    private static function presets(array $presets): TaskPresetRepository
    {
        $repository = self::createStub(TaskPresetRepository::class);
        $repository->method('getByIdsOrdered')->willReturn(Result::successWithArray($presets));

        return $repository;
    }

    /** @param array<string, mixed> $recipe */
    private static function preset(array $recipe): TaskPreset
    {
        return new TaskPreset(7, 'Language titles', TaskKeys::of(EditTracks::class), null, ['track_recipe' => $recipe], '2026-01-01 00:00:00', '2026-01-01 00:00:00', null, null);
    }
}

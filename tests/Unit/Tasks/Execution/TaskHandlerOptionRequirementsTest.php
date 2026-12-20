<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskPreset;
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
use App\Tasks\User\Audio\RemoveAudioTracks;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\RemoveSubtitleTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/** Web, preset and schedule launches refuse unset or invalid options before a job exists. */
final class TaskHandlerOptionRequirementsTest extends TestCase
{
    use AssertsResults;

    private int $created = 0;
    private SpyLogger $logger;

    /** @param array<string, mixed>|null $presetOptions */
    private function handler(string $key, ?array $presetOptions = null): TaskHandler
    {
        $this->logger = new SpyLogger();
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 900, 'task_key' => $key, 'status' => 'queued', 'target_paths_json' => '["/media/Movies/Movie.mkv"]']));
        $jobs->method('getById')->willReturn(Result::successWithObject($job));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $lifecycle->method('createJob')->willReturnCallback(function (): Result {
            $this->created++;
            return Result::successWithInt(900);
        });
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $queue->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $queue->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $queue->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $queue->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('allTaskKeys')->willReturn([$key]);
        $gate->method('claimNextEligible')->willReturn(null);
        $presets = self::createStub(TaskPresetRepository::class);
        $presets->method('getByIdsOrdered')->willReturn(Result::successWithArray($presetOptions === null ? [] : [new TaskPreset(12, 'Cleanup', $key, null, $presetOptions, '', '', null, null)]));
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(0);
        return new TaskHandler(
            new TaskRegistry(),
            $jobs,
            $lifecycle,
            $queue,
            $presets,
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            new ResultHandler($this->logger),
            $this->logger,
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(['/media/Movies']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($this->logger),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }

    /** @return iterable<string, array{bool, string}> */
    public static function triggers(): iterable
    {
        foreach ([true, false] as $audio) {
            foreach (['manual', 'api', 'webhook', 'schedule'] as $trigger) {
                yield ($audio ? 'audio ' : 'subtitles ') . $trigger => [$audio, $trigger];
            }
        }
    }

    #[DataProvider('triggers')]
    public function testEachFrontDoorRefusesBeforeCreatingAJob(bool $audio, string $trigger): void
    {
        $key = TaskKeys::of($audio ? RemoveAudioTracks::class : RemoveSubtitleTracks::class);
        $handler = $this->handler($key);
        $result = $handler->launch(['task_key' => $key, 'target_paths' => ['/media/Movies/Movie.mkv'], 'trigger_source' => $trigger]);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(($audio ? 'Remove Audio Tracks' : 'Remove Subtitle Tracks') . ' cannot run until one of its options is set.', $result->getMessage());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Notice));
        self::assertSame(0, $this->created);
    }

    public function testPresetOptionsEnableTheRunAndAClearOverridesThePreset(): void
    {
        $key = TaskKeys::of(RemoveAudioTracks::class);
        $handler = $this->handler($key, ['languages_to_remove' => ['fr']]);
        $input = ['task_key' => $key, 'preset_ids' => [12], 'target_paths' => ['/media/Movies/Movie.mkv']];
        $result = $handler->launch($input);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $this->created);
        $input['options'] = ['languages_to_remove' => []];
        $refused = $handler->launch($input);
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame(1, $this->created);
    }

    public function testAnEmptyPresetIsRefusedOnEveryScheduleFire(): void
    {
        $key = TaskKeys::of(RemoveAudioTracks::class);
        $handler = $this->handler($key, []);
        for ($fire = 0; $fire < 2; $fire++) {
            $result = $handler->launch(['task_key' => $key, 'preset_ids' => [12], 'target_paths' => ['/media/Movies/Movie.mkv'], 'trigger_source' => 'schedule']);
            self::assertTrue($result->isInvalidArgumentFailure());
        }
        self::assertSame(0, $this->created);
    }

    public function testChannelBoundsAndKeepForcedOnlyAreRefusedAtLaunch(): void
    {
        foreach ([[RemoveAudioTracks::class, ['min_channels' => 8, 'max_channels' => 6], 'Maximum Channels to Keep'], [RemoveSubtitleTracks::class, ['keep_forced' => true], 'cannot run until']] as [$class, $options, $message]) {
            $key = TaskKeys::of($class);
            $result = $this->handler($key)->launch(['task_key' => $key, 'target_paths' => ['/media/Movies/Movie.mkv'], 'options' => $options]);
            self::assertTrue($result->isInvalidArgumentFailure());
            self::assertStringContainsString($message, $result->getMessage());
        }
        self::assertSame(0, $this->created);
    }

    public function testLockingTagLaunchesKeepPresetAndPostedOptionPrecedence(): void
    {
        $key = TaskKeys::of(\App\Tasks\User\Manage\AddReleaseGroupTags::class);
        $input = ['task_key' => $key, 'target_paths' => ['/media/Movies/Movie.mkv']];
        $refused = $this->handler($key)->launch($input);
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame(NameMark::fromStars('*Add Release Group Tags* requires *Release Groups to Tag*.'), $refused->getMessage());
        self::assertSame(0, $this->created);
        $handler = $this->handler($key, ['release_groups' => ['Netflix']]);
        $input['preset_ids'] = [12];
        self::assertSucceeded($handler->launch($input));
        self::assertSame(1, $this->created);
        $input['options'] = ['release_groups' => []];
        self::assertTrue($handler->launch($input)->isInvalidArgumentFailure());
        self::assertSame(1, $this->created);
        $input['options']['release_groups'] = ['Group'];
        self::assertSucceeded($handler->launch($input));
        self::assertSame(2, $this->created);
    }

    /** @return iterable<string, array{bool, list<string>}> */
    public static function invalidUnnamedLaunches(): iterable
    {
        foreach ([true, false] as $dryRun) {
            yield ($dryRun ? 'Test' : 'launch') . ' empty' => [$dryRun, []];
            yield ($dryRun ? 'Test' : 'launch') . ' multiple' => [$dryRun, ['en', 'fr']];
        }
    }

    /** @param list<string> $languages */
    #[DataProvider('invalidUnnamedLaunches')]
    public function testUnnamedLanguageRequirementRefusesTestAndLaunchBeforeAJobExists(bool $dryRun, array $languages): void
    {
        $key = TaskKeys::of(EmbedSubtitles::class);
        $handler = $this->handler($key);
        $result = $handler->launch([
            'task_key' => $key,
            'target_paths' => ['/media/Movies/Movie.mkv'],
            'options' => ['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => $languages, 'dry_run' => $dryRun],
        ]);
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(NameMark::fromStars('*Set Language* requires exactly one *Language to Set*.'), $result->getMessage());
        self::assertSame(0, $this->created);
    }

}

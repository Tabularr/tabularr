<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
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
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\UsesScriptTaskDatabase;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A launch of a script that is not switched on is refused with the script's name, and no
 * job is queued. A key no task holds keeps the plain unknown-key refusal.
 */
final class TaskHandlerScriptRefusalTest extends TestCase
{
    use UsesScriptTaskDatabase;

    protected function setUp(): void
    {
        $this->openScriptTaskDatabase();
    }

    protected function tearDown(): void
    {
        $this->closeScriptTaskDatabase();
    }

    private function handler(): TaskHandler
    {
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::never())->method(self::anything());
        $launcher = $this->createMock(TaskWorkerLauncher::class);
        $launcher->expects(self::never())->method('launch');

        return new TaskHandler(
            new TaskRegistry($this->scriptCatalog()),
            self::createStub(TaskJobRepository::class),
            $lifecycle,
            $queue,
            self::createStub(TaskPresetRepository::class),
            $launcher,
            self::createStub(MediaFileRepository::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            self::createStub(MercurePublisher::class),
            self::createStub(Config::class),
            self::createStub(QueuedJobGate::class),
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

    public function testALaunchOfAScriptThatIsNotOnIsRefusedByItsName(): void
    {
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');

        $launched = $this->handler()->launch(['task_key' => '5d117bce', 'target_paths' => ['/media/a.mkv']]);

        self::assertTrue($launched->isFailure());
        self::assertSame('Find Sample Files is a script task that is switched off. Switch it on in ' . NameMark::of(SettingsPath::ScriptTasks->value) . '.', $launched->getMessage());
        self::assertSame(LogLevel::Warning, $launched->getLogLevel());
    }

    public function testAKeyNoTaskHoldsIsRefusedAsUnknown(): void
    {
        $launched = $this->handler()->launch(['task_key' => '0f0f0f0f', 'target_paths' => ['/media/a.mkv']]);

        self::assertTrue($launched->isFailure());
        self::assertSame('Unknown task_key: 0f0f0f0f', $launched->getMessage());
    }
}

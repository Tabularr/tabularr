<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Kernel\Definitions\MediaManagerDefinitions;
use App\Library\FileUse\FileUseInspector;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitleRemovers;
use App\MediaManager\MediaManagerTitleRescans;
use App\MediaManager\MediaManagerTitles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\MediaManagerRescanLauncher;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\FakeManager;
use Tests\Support\RunOptionsFactory;

/**
 * A media manager that does not speak the Servarr API reaches a task through the ports alone.
 *
 * `fakemanager` is installed as the only module, with a service for the title rescan and
 * nothing else, and the production DI definitions collect it.
 */
final class MediaManagerPortExtensibilityTest extends TestCase
{
    public function testAFakeMediaManagerRescansATitleThroughTheRealTask(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor(FakeManager::TYPE, ConnectionRole::MediaManager, 'Fake Manager', 1234, null, ScanRequests::All, MediaKind::Series),
        ];
        FakeConnectionModule::$services = [FakeManager::class];
        try {
            ConnectionTypes::install([FakeConnectionModule::class]);
            $logger = new SpyLogger();
            $manager = new FakeManager();
            $container = new Container([
                ...MediaManagerDefinitions::definitions(),
                LoggerInterface::class => $logger,
                FakeManager::class => $manager,
            ]);

            $rescans = $container->get(MediaManagerTitleRescans::class);
            self::assertInstanceOf(MediaManagerTitleRescans::class, $rescans);
            self::assertSame([FakeManager::TYPE], $rescans->types());
            $renamers = $container->get(MediaManagerFileRenamers::class);
            self::assertInstanceOf(MediaManagerFileRenamers::class, $renamers);
            self::assertNull($renamers->forType(FakeManager::TYPE), 'A capability the module lists no service for is absent.');
            $removers = $container->get(MediaManagerTitleRemovers::class);
            self::assertInstanceOf(MediaManagerTitleRemovers::class, $removers);
            self::assertSame([], $removers->types());

            $titles = $container->get(MediaManagerTitles::class);
            self::assertInstanceOf(MediaManagerTitles::class, $titles);
            $task = $this->task($titles, $logger);
            $file = new TaskRunFile(FakeManager::ROOT . '/Show/E01.mkv');
            $batch = new BatchContext([$file]);
            $task->processBatch($batch);

            self::assertSame([FakeManager::ROOT . '/Show'], $manager->rescanned);
            $outcome = $batch->getOutcome($file);
            self::assertNotNull($outcome);
            self::assertTrue($outcome->isEvaluated());
            self::assertSame('Asked connections to rescan', $outcome->report?->summary);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
            FakeConnectionModule::$descriptors = [];
            FakeConnectionModule::$services = [];
        }
    }

    private function task(MediaManagerTitles $titles, LoggerInterface $logger): AskConnectionsToRescan
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with([]));
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturnCallback(static fn(string $path): string => \dirname($path));

        return new AskConnectionsToRescan(
            $config,
            $logger,
            new ResultHandler($logger),
            $titlePaths,
            $titles,
            new \App\MediaManager\MediaManagerLibraryRescans([]),
            self::createStub(\App\MediaServer\Notify\MediaServerNotifier::class),
            new \App\MediaServer\Notify\RescanConnections(
                self::createStub(\App\Config\Registry\LibraryRegistry::class),
                self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
            ),
            self::createStub(TaskHandler::class),
            new TaskRegistry(),
            self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            new ProcessState(),
            new MediaManagerRescanLauncher(self::createStub(TaskHandler::class), new TaskRegistry(), new FileUseInspector([]), $config, new SpyLogger(), (new \Tests\Support\Tasks\RescanHoldsFactory())->repository, new ResultHandler($logger)),
            new \App\Tasks\Execution\TaskRunOptions(),
            self::createStub(\App\Tasks\Execution\TaskDeadline::class),
            new \App\Tasks\Execution\RunWait(),
            new \App\Core\Utils\DateFormatterFactory($config, new \App\Config\Automatic\AutomaticSettings()),
        );
    }
}

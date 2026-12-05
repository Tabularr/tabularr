<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Libraries\LibraryRepository;
use App\Library\Scanner\RowUpdatePublisherFactory;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTransport;
use App\Realtime\Mercure\Presence\CachedMercurePresence;
use App\Realtime\Mercure\Presence\MercurePresenceProbe;
use App\Realtime\RowMutation\RowMutationPublisher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\LibraryScanSystemTask;
use App\Tasks\System\UpdateLibraryStatisticsTaskLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\Scanner\BuildsScanProgressReporterFactories;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;

/**
 * The "never touch everything unless explicitly told" rail on task runners.
 *
 * The AbstractRunPhpTask half of this file went away with that class (replaced by
 * BatchTaskAdapter); the same rail on the live path is pinned by
 * BatchTaskAdapterTest::testValidateFailsWhenNoTargetPathsAndNotRunAll and friends.
 */
final class TargetValidationTest extends TestCase
{
    use BuildsScanProgressReporterFactories;
    use ProvidesDefaultExtensionGroups;

    public function testLibraryScanSystemTaskRequiresExplicitSignalForAllLibraries(): void
    {
        $settings = new MercureSettings(
            hubUrl      : 'http://localhost:7676/.well-known/mercure',
            jwt         : null,
            publisherKey: 'test-key',
            enabled     : false,
        );
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);

        $transport = new MercureTransport(new \App\Core\Utils\SystemMonotonicClock(), $settings, $logger, new \App\Core\Net\ServerPortCheck(new \App\Core\Net\PortHolder(null)));
        $rowMutationPublisher = new RowMutationPublisher($transport, $resultHandler);
        $presenceProbe = self::createStub(MercurePresenceProbe::class);
        $presenceProbe->method('hasSubscribers')->willReturn(Result::runtimeFailure('presence unavailable in test'));
        $presence = new CachedMercurePresence($presenceProbe, new SystemMonotonicClock(), $resultHandler, $logger);
        $mercurePublisher = new MercurePublisher($transport, $rowMutationPublisher, $presence, new TaskRegistry());
        $rowUpdatePublisherFactory = new RowUpdatePublisherFactory(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mercurePublisher,
            $logger,
            $resultHandler,
        );
        $db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $statisticsCalculator = new LibraryStatisticsCalculator(
            $mainDatabase,
            new LanguageUtils(),
            $logger,
            new SqliteRunnerFactory(),
            $this->extensionGroups(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );

        $task = new LibraryScanSystemTask(
            self::createStub(LibraryRepository::class),
            self::createStub(\App\Library\Scanner\LibraryScanner::class),
            $rowUpdatePublisherFactory,
            self::createStub(\App\Config\Cli\RunOptions::class),
            $logger,
            $resultHandler,
            new \App\Tasks\Execution\Support\TaskScanProgressListenerFactory(),
            self::createStub(LibraryStatisticsCache::class),
            $statisticsCalculator,
            self::createStub(UpdateLibraryStatisticsTaskLauncher::class),
            self::createStub(VersionedCache::class),
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers(), $logger),
            self::createStub(LibraryChangeBroadcaster::class),
            self::createStub(\App\Library\OwedRefreshes\OwedRefreshSettler::class),
            new TaskRegistry(),
            self::createStub(\App\Tasks\System\ScanNotifier::class),
            self::createStub(\App\Library\Identity\AddedTitleRepository::class),
            self::createStub(\App\Library\Artwork\RefreshedTitlePictures::class),
            self::createStub(\App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier::class),
            new \App\Library\Scanner\ScanMediaInfoSwitch(self::createConfiguredStub(\App\Config\Config::class, ['settingBool' => true])),
            self::createStub(\App\MediaServer\ProviderSetup\ProviderTextRefresh::class),
        );

        $invalidContext = new TaskExecutionContext(1, TaskKeys::scan('scan'), [], [], null);
        $invalidResult = $task->validate($invalidContext);

        $this->assertTrue($invalidResult->isFailure());

        $validContext = new TaskExecutionContext(2, TaskKeys::scan('scan'), ['run_all' => true], [], null);
        $validResult = $task->validate($validContext);

        $this->assertTrue($validResult->isSuccess());
    }
}

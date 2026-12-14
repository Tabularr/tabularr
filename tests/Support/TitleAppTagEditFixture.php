<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\TitleTags\Sync\TagLinkService;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TitleAppTagEditService;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaTable\Presets\UiPresetRepository;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskRegistry;
use Tests\Support\Clock\ZonedScheduleClock;
use Tests\Support\Config\FixedSettingsConfig;

/**
 * Builds a {@see TitleAppTagEditService} over a test database, with one recording gateway for
 * the direct writes, the reads that confirm them, and the sends that follow.
 */
final class TitleAppTagEditFixture
{
    public static function service(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $factory,
        RecordingRemoteTagGateway $gateway,
        StubConnectionRegistry $connections,
        VersionedCache $cache,
    ): TitleAppTagEditService {
        $transaction = new MediaWriteTransaction($mainDatabase, $logger, $factory);
        $stack = new TitleTagStackFactory($mainDatabase, $logger, $factory, $transaction, $gateway, $connections);
        $resultHandler = new ResultHandler($logger);
        $assignments = new TitleTagAssignmentRepository($mainDatabase, $logger, $factory, $stack->changes);
        $tagRepository = new TitleTagRepository($mainDatabase, $logger, $factory);
        $integration = new TitleTagIntegrationService($mainDatabase, $logger, $factory, $transaction, $stack->sends, $stack->registry);
        $schedules = new TitleTagSyncSchedules(new ScheduleRepository($mainDatabase, $factory, $logger, resultHandler: $resultHandler), new TaskRegistry(), ZonedScheduleClock::in());
        $links = new TagLinkService(
            $mainDatabase,
            $logger,
            $factory,
            new TagSyncSettingsService(new TagSyncSettingsRepository($mainDatabase, $logger, $factory), new FixedSettingsConfig(), $schedules, $integration),
            $integration,
            $tagRepository,
            new TagSkipRepository($mainDatabase, $logger, $factory),
            $stack->sends,
            $transaction,
            $stack->reads,
        );

        return new TitleAppTagEditService(
            $mainDatabase,
            $logger,
            $factory,
            new TitleTagService(
                $tagRepository,
                $assignments,
                new UiPresetRepository($mainDatabase, $logger, $resultHandler, $factory),
                new InMemoryTitleTagPinStore(),
                $transaction,
                $stack->sender,
                $stack->changes,
                $stack->sends,
                $resultHandler,
            ),
            $assignments,
            $stack->registry,
            $stack->resolver,
            $stack->mirror,
            new MediaManagerSatelliteRepository($mainDatabase, $logger, $factory, $cache, new MediaIdentityRepository($mainDatabase, $logger, $factory), $resultHandler),
            $stack->reads,
            $stack->changes,
            $stack->sends,
            $stack->status,
            $stack->sender,
            $transaction,
            $resultHandler,
            $links,
        );
    }
}

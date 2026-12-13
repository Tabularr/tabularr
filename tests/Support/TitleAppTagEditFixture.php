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
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushDrainer;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use App\Library\TitleTags\TitleAppTagEditService;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\Library\TitleTags\Sync\TagLinkService;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\MediaTable\Presets\UiPresetRepository;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\TitleTagSyncSchedules;
use App\Tasks\Execution\TaskRegistry;
use Tests\Support\Clock\ZonedScheduleClock;
use Tests\Support\Config\FixedSettingsConfig;

/**
 * Builds a {@see TitleAppTagEditService} over a test database, with one recording gateway for
 * the direct writes, the scoped pull and the inline drain.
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
        $owedPushes = new TitleTagOwedPushRepository($mainDatabase, $logger, $factory);
        $enqueuer = new TitleTagPushEnqueuer($mainDatabase, $logger, $factory, $owedPushes);
        $registry = RemoteTagPushFixture::registry($gateway);
        $resolver = new RemoteTagConnectionResolver($mainDatabase, $logger, $factory, $connections);
        $mirror = new TitleTagSatelliteMirror($mainDatabase, $logger, $factory);
        $resultHandler = new ResultHandler($logger);
        $drainer = new TitleTagPushDrainer($mainDatabase, $logger, $factory, $owedPushes, $registry, $resolver, $mirror, $transaction, $resultHandler, new \Tests\Support\StubMediaServerPause(), RemoteTagPushFixture::satellites($mainDatabase, $logger));
        $assignments = new TitleTagAssignmentRepository($mainDatabase, $logger, $factory);
        $tagRepository = new TitleTagRepository($mainDatabase, $logger, $factory);
        $integration = new TitleTagIntegrationService($mainDatabase, $logger, $factory, $transaction, $owedPushes, $registry);
        $schedules = new TitleTagSyncSchedules(new ScheduleRepository($mainDatabase, $factory, $logger, resultHandler: $resultHandler), new TaskRegistry(), ZonedScheduleClock::in());
        $links = new TagLinkService(
            $mainDatabase,
            $logger,
            $factory,
            new TagSyncSettingsService(new TagSyncSettingsRepository($mainDatabase, $logger, $factory), new FixedSettingsConfig(), $schedules, $integration),
            $integration,
            $tagRepository,
            new TagSkipRepository($mainDatabase, $logger, $factory),
            $owedPushes,
            $transaction,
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
                $enqueuer,
                $drainer,
                $resultHandler,
            ),
            $assignments,
            new TitleTagRuleRepository($mainDatabase, $logger, $factory, resultHandler: $resultHandler),
            $registry,
            $resolver,
            $mirror,
            new MediaManagerSatelliteRepository($mainDatabase, $logger, $factory, $cache, new MediaIdentityRepository($mainDatabase, $logger, $factory), $resultHandler),
            $integration,
            $enqueuer,
            $owedPushes,
            $drainer,
            $transaction,
            $resultHandler,
            $links,
        );
    }
}

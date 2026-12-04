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
use App\MediaTable\Presets\UiPresetRepository;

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

        return new TitleAppTagEditService(
            $mainDatabase,
            $logger,
            $factory,
            new TitleTagService(
                new TitleTagRepository($mainDatabase, $logger, $factory),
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
            new TitleTagIntegrationService($mainDatabase, $logger, $factory, $transaction, $owedPushes, $registry),
            $enqueuer,
            $owedPushes,
            $drainer,
            $transaction,
            $resultHandler,
        );
    }
}

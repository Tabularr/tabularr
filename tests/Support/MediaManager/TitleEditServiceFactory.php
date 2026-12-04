<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\TitleNames\TitleNameRepository;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\MediaManager\MediaManagerTitleEditors;
use App\MediaManager\MediaManagerTitleEditService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\RemoteTagPushFixture;

/**
 * Builds {@see MediaManagerTitleEditService} over a database with the real repositories, the
 * real tag mirror and the real inbound pull, so a test supplies only the editors.
 */
final class TitleEditServiceFactory
{
    public static function create(MainDatabase $main, LoggerInterface $logger, MediaManagerTitleEditors $editors, VersionedCache $cache): MediaManagerTitleEditService
    {
        $factory = new SqliteRunnerFactory();
        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $resultHandler = new ResultHandler($logger);

        return new MediaManagerTitleEditService(
            new MediaManagerTitleRepository($main, $logger, $factory, new TitleNameRepository($main, $logger, $factory)),
            new MediaManagerSatelliteRepository($main, $logger, $factory, $cache, new MediaIdentityRepository($main, $logger, $factory), $resultHandler),
            $editors,
            new TitleTagSatelliteMirror($main, $logger, $factory),
            new TitleTagIntegrationService(
                $main,
                $logger,
                $factory,
                $transaction,
                new TitleTagOwedPushRepository($main, $logger, $factory),
                RemoteTagPushFixture::registry(new RecordingRemoteTagGateway()),
            ),
            $transaction,
            $resultHandler,
        );
    }
}

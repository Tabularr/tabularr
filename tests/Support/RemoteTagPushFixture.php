<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushDrainer;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Builds a {@see TitleTagPushDrainer} over a test database.
 *
 * {@see TitleTagPushDrainer} is final, so a test that only needs one to satisfy a
 * constructor builds a real one. The default gateway records rather than sends and the
 * default registry serves no connection, which makes the drain a no-op for the many
 * tests that are not about pushing.
 */
final class RemoteTagPushFixture
{
    /** A gateway registered for every type it serves. */
    public static function registry(?RemoteTagGateway $gateway = null): RemoteTagGatewayRegistry
    {
        $gateway ??= new RecordingRemoteTagGateway();

        return new RemoteTagGatewayRegistry(array_fill_keys($gateway->types(), $gateway));
    }

    public static function drainer(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
        MediaWriteTransaction $transaction,
        ?TitleTagOwedPushRepository $owedPushes = null,
        ?RecordingRemoteTagGateway $gateway = null,
        ?StubConnectionRegistry $connections = null,
    ): TitleTagPushDrainer {
        $gateway ??= new RecordingRemoteTagGateway();

        return new TitleTagPushDrainer(
            $mainDatabase,
            $logger,
            $runnerFactory,
            $owedPushes ?? new TitleTagOwedPushRepository($mainDatabase, $logger, $runnerFactory),
            RemoteTagPushFixture::registry($gateway),
            new RemoteTagConnectionResolver(
                $mainDatabase,
                $logger,
                $runnerFactory,
                $connections ?? StubConnectionRegistry::empty(),
            ),
            new TitleTagSatelliteMirror($mainDatabase, $logger, $runnerFactory),
            $transaction,
            new ResultHandler($logger),
            new \Tests\Support\StubMediaServerPause(),
            self::satellites($mainDatabase, $logger),
        );
    }

    /** The catalog writer a push drainer records the name an app answered through. */
    public static function satellites(MainDatabase $mainDatabase, LoggerInterface $logger): MediaManagerSatelliteRepository
    {
        $factory = new SqliteRunnerFactory();

        return new MediaManagerSatelliteRepository(
            $mainDatabase,
            $logger,
            $factory,
            new VersionedCache(
                new CacheVersionRepository($mainDatabase, $logger, $factory),
                $logger,
                new DatabaseEpoch(sys_get_temp_dir() . '/tag-link-names-epoch-never-written'),
            ),
            new MediaIdentityRepository($mainDatabase, $logger, $factory),
            new ResultHandler($logger),
        );
    }
}

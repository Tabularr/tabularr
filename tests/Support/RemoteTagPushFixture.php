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
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\State\TitleTagSender;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Builds the {@see TitleTagSender} and the registry of gateways over a test database.
 *
 * {@see TitleTagSender} is final, so a test that only needs one to satisfy a constructor builds
 * a real one through {@see TitleTagStackFactory}. The default gateway records rather than sends and the
 * default registry of connections serves none, which postpones every send in the many tests that
 * are not about sending.
 */
final class RemoteTagPushFixture
{
    /** A gateway registered for every type it serves. */
    public static function registry(?RemoteTagGateway $gateway = null): RemoteTagGatewayRegistry
    {
        $gateway ??= new RecordingRemoteTagGateway();

        return new RemoteTagGatewayRegistry(array_fill_keys($gateway->types(), $gateway));
    }

    /** The sender over a test database, with its own authorities. */
    public static function sender(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
        MediaWriteTransaction $transaction,
        ?RecordingRemoteTagGateway $gateway = null,
        ?StubConnectionRegistry $connections = null,
    ): TitleTagSender {
        return self::stack($mainDatabase, $logger, $runnerFactory, $transaction, $gateway, $connections)->sender;
    }

    /** The authorities of the tag state and the sender over a test database. */
    public static function stack(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
        MediaWriteTransaction $transaction,
        ?RecordingRemoteTagGateway $gateway = null,
        ?StubConnectionRegistry $connections = null,
    ): TitleTagStackFactory {
        return new TitleTagStackFactory($mainDatabase, $logger, $runnerFactory, $transaction, $gateway, $connections);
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

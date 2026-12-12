<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MusicTagIdentityRefiner;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\ScanFence;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;
use App\MediaServer\Sync\MediaServerFillEstimate;
use App\MediaServer\Sync\MediaServerLibraryFills;
use App\MediaServer\Sync\MediaServerSyncPipeline;
use PHPUnit\Framework\TestCase;
use Tests\Support\LargeLibraryTargetRepository;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * Prices each media server's read of the libraries an earlier scan left unsettled, through
 * the pipeline's own scope dispatch over a Plex connection that tracks one movie.
 */
final class MediaServerFillEstimateTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    /** A service that tracks a title under an unsettled library is priced, and one that tracks none is left out. */
    public function testEachServiceIsPricedForTheUnsettledLibrariesItReads(): void
    {
        $fills = self::createStub(MediaServerLibraryFills::class);
        $fills->method('unsettledScopePaths')->willReturn(['plex_main' => ['/media']]);

        $seconds = (new MediaServerFillEstimate($fills, $this->pipeline()))->secondsByService([MediaServerService::from('plex'), MediaServerService::from('jellyfin')], ScanFence::everyLibrary());

        self::assertEqualsWithDelta(['plex' => SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS / 1_000_000], $seconds, 1e-9);
    }

    /**
     * A library an earlier scan left open is read from the title folders of its owed files, so a
     * few owed files in a library of many titles are priced as their own fetches, where the
     * library's root is priced as the walk the dispatch picks for it.
     */
    public function testAnOpenLibrarysTitleFoldersArePricedAsTheirFetchesNotAWalk(): void
    {
        for ($id = 10; $id < 710; $id++) {
            $this->seedTitleChain($id, '/media/Film ' . $id, '/media/Film ' . $id . '/film.mkv');
            $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES ({$id}, 1, 'plex', '1', '{$id}00', 'movie', '2000-01-01 00:00:00', '2000-01-01 00:00:00')");
        }
        $root = self::createStub(MediaServerLibraryFills::class);
        $root->method('unsettledScopePaths')->willReturn(['plex_main' => ['/media']]);
        $titles = self::createStub(MediaServerLibraryFills::class);
        $titles->method('unsettledScopePaths')->willReturn(['plex_main' => ['/media/Film 10', '/media/Film 11']]);
        $plex = [MediaServerService::from('plex')];

        $walk = LargeLibraryTargetRepository::FILES_PER_LIBRARY * SettingsRegistry::PLEX_SCAN_WALK_FILE_COST_MICROSECONDS + SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS;
        self::assertEqualsWithDelta(['plex' => $walk / 1_000_000], (new MediaServerFillEstimate($root, $this->pipeline()))->secondsByService($plex, ScanFence::everyLibrary()), 1e-6);
        self::assertEqualsWithDelta(['plex' => 2 * SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS / 1_000_000], (new MediaServerFillEstimate($titles, $this->pipeline()))->secondsByService($plex, ScanFence::everyLibrary()), 1e-9);
    }

    /** A connection prices only its own unsettled paths, so a path another server owes costs it nothing. */
    public function testAConnectionPricesOnlyItsOwnUnsettledPaths(): void
    {
        $fills = self::createStub(MediaServerLibraryFills::class);
        $fills->method('unsettledScopePaths')->willReturn(['plex_other' => ['/media']]);

        self::assertSame([], (new MediaServerFillEstimate($fills, $this->pipeline()))->secondsByService([MediaServerService::from('plex')], ScanFence::everyLibrary()));
    }

    /** With no unsettled library there is nothing to price. */
    public function testNoUnsettledLibraryPricesNothing(): void
    {
        $fills = self::createStub(MediaServerLibraryFills::class);
        $fills->method('unsettledScopePaths')->willReturn([]);

        self::assertSame([], (new MediaServerFillEstimate($fills, $this->pipeline()))->secondsByService([MediaServerService::from('plex')], ScanFence::everyLibrary()));
    }

    /**
     * The record is read for the folders the scan walks, so a library whose first scan that walk
     * does not finish is not priced, and inside the fence the scan opens, which for a scan of
     * every library that could not open one library path holds every library.
     */
    public function testTheRecordIsReadForTheFoldersTheWalkReads(): void
    {
        $fills = $this->createMock(MediaServerLibraryFills::class);
        $fills->expects(self::exactly(2))->method('unsettledScopePaths')
            ->with(['/s/Shows/Thirty'], self::isInstanceOf(ScanFence::class))
            ->willReturn([]);
        $estimate = new MediaServerFillEstimate($fills, $this->pipeline());

        self::assertSame([], $estimate->secondsByService([MediaServerService::from('plex')], ScanFence::selected(['/s/Shows/Thirty']), ['/s/Shows/Thirty']));
        self::assertSame([], $estimate->secondsByService([MediaServerService::from('plex')], ScanFence::everyLibrary(), ['/s/Shows/Thirty']));
    }

    /** A plan with no media server never reads the record. */
    public function testAPlanWithNoMediaServerReadsNothing(): void
    {
        $fills = $this->createMock(MediaServerLibraryFills::class);
        $fills->expects(self::never())->method('unsettledScopePaths');

        self::assertSame([], (new MediaServerFillEstimate($fills, $this->pipeline()))->secondsByService([], ScanFence::everyLibrary()));
    }

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex', 'plex')");
        $this->seedTitleChain(2, '/media/Film', '/media/Film/film.mkv');
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (2, 1, 'plex', '1', '100', 'movie', '2000-01-01 00:00:00', '2000-01-01 00:00:00')");
    }

    private function pipeline(): MediaServerSyncPipeline
    {
        $logger = self::createStub(LoggerInterface::class);
        $database = $this->mainDatabase();
        $factory = new SqliteRunnerFactory();
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([new Connection('plex_main', 'Plex', 'plex', true, 'plex.local', 32400, false, '', 'tok', '')]);
        $libraryPathCache = self::createStub(LibraryPathCache::class);
        $libraryPathCache->method('getAll')->willReturn(\App\Core\Models\Result::successWithArray([
            ['id' => 1, 'path' => '/media', 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => [1]],
        ]));

        return new MediaServerSyncPipeline(
            $registry,
            new ConnectionRepository($database, $factory, $logger, $this->sweeps(), new \App\Connections\Registry\ConnectionDataClearRepository($database, $logger, $factory)),
            $libraryPathCache,
            $this->libraries(),
            $this->sweeps(),
            $this->largeLibraryTargets(),
            self::createStub(MetadataMergeService::class),
            new ResultHandler($logger),
            $logger,
            self::createStub(MediaServerUnmatchedSyncRepository::class),
            self::createStub(MediaServerOwedReadRepository::class),
            self::createStub(MusicTagIdentityRefiner::class),
            new \App\MediaServer\Repositories\MediaServerTagRepository($database, $factory, $logger),
            self::createStub(\App\MediaServer\MediaServerPause::class),
        );
    }
}

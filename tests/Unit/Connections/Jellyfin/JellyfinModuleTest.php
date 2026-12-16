<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin;

use App\Connections\Jellyfin\Cover\JellyfinFamilyCastPhotoSource;
use App\Connections\Jellyfin\EpisodeOrders\JellyfinFamilyShowOrders;
use App\Connections\Jellyfin\JellyfinModule;
use App\Connections\Jellyfin\Notify\JellyfinFamilyNotifyClient;
use App\Connections\Jellyfin\Probes\JellyfinFamilyConnectionTester;
use App\Connections\Jellyfin\Probes\JellyfinFamilyRootFolders;
use App\Connections\Jellyfin\Probes\JellyfinFamilyWebIdentity;
use App\Connections\Jellyfin\Services\JellyfinFamilyIdentityRefresher;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Jellyfin\Tags\JellyfinFamilyRemoteTagGateway;
use App\Connections\Registry\ApiKeyLocation;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionScopeCosts;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ScanRequests;
use App\Core\Utils\SettingsPath;
use PHPUnit\Framework\TestCase;

/**
 * The Jellyfin module declares Jellyfin and Emby, which share a default port, and lists its
 * media server port services.
 */
final class JellyfinModuleTest extends TestCase
{
    public function testItDeclaresItsTypesWithTodaysLabelsPortsAndFileChangeDefaults(): void
    {
        // TaskKeysLockTest holds the task keys, so this test takes them as declared.
        $keys = array_map(static fn(ConnectionTypeDescriptor $d): array => [$d->updateTaskKey, $d->syncTaskKey], JellyfinModule::descriptors());
        // MatchingSettingsTest holds the answers about names and episode numbers, so this test takes them as declared.
        $answers = array_map(static fn(ConnectionTypeDescriptor $d): array => $d->titleQuestionAnswers, JellyfinModule::descriptors());
        // MediaServerFolderIdsTest holds the ID tags each version of Jellyfin reads, so this test takes them as declared.
        $jellyfin = JellyfinModule::descriptors()[0];
        self::assertEquals(
            [
                new ConnectionTypeDescriptor('jellyfin', ConnectionRole::MediaServer, 'Jellyfin', 8096, 'jellyfin', ScanRequests::Off, scanUnit: 'libraries', scanWeights: new ConnectionScanWeights(plainScan: 4, update: 5, deepUpdate: 54, rereadMediaInfo: 2, baseline: 2, heldAlbumMicroseconds: 81_000), tableAlias: 'j', headerTag: 'JF', incrementalWalk: true, scopeCosts: new ConnectionScopeCosts(380_000, 3_800, 5_340), updateTaskKey: $keys[0][0], syncTaskKey: $keys[0][1], updateTaskIcon: 'fa-house-signal', syncTaskIcon: 'fa-couch', apiKeyLocation: new ApiKeyLocation(SettingsPath::of('Dashboard', 'API Keys'), '/web/#/dashboard/keys'), writesCast: true, changes: [ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::MetadataLocks], fieldsNotGiven: ['collection'], readsAlbumNfo: true, changedFileCategories: ['video', 'audio', 'subtitle', 'text', 'image'], titleQuestionAnswers: $answers[0], folderIdTags: $jellyfin->folderIdTags, earlierFolderIdTags: $jellyfin->earlierFolderIdTags),
                new ConnectionTypeDescriptor('emby', ConnectionRole::MediaServer, 'Emby', 8096, 'emby', ScanRequests::Off, scanUnit: 'libraries', scanWeights: new ConnectionScanWeights(plainScan: 4, update: 7, deepUpdate: 10, rereadMediaInfo: 2, baseline: 2, heldAlbumMicroseconds: 97_000), tableAlias: 'eb', headerTag: null, incrementalWalk: true, scopeCosts: new ConnectionScopeCosts(220_000, 1_350, 2_710), updateTaskKey: $keys[1][0], syncTaskKey: $keys[1][1], updateTaskIcon: 'fa-network-wired', syncTaskIcon: 'fa-ticket', apiKeyLocation: new ApiKeyLocation(SettingsPath::of('Settings', 'API Keys'), '/web/index.html#!/apikeys'), writesCast: true, changes: [ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::MetadataLocks], fieldsNotGiven: ['collection'], changedFileCategories: ['video', 'audio', 'subtitle', 'text', 'image'], titleQuestionAnswers: $answers[1], folderIdTags: ['series' => ['{tvdb-', '[tvdbid-', '[tvdbid='], 'movie' => ['{tmdb-', '[tmdbid-', '[tmdbid=', '{imdb-', '[imdbid-', '[imdbid=']]),
            ],
            JellyfinModule::descriptors(),
        );
    }

    public function testEveryIconItNamesShipsWithTheApp(): void
    {
        foreach (JellyfinModule::descriptors() as $descriptor) {
            self::assertNotNull($descriptor->logo, $descriptor->type);
            self::assertFileExists(dirname(__DIR__, 4) . '/web/assets/img/logos/' . $descriptor->logo . '.svg');
        }
    }

    public function testItListsTheConnectionProbesOfItsTypes(): void
    {
        $services = JellyfinModule::services();
        foreach ([
            JellyfinFamilyConnectionTester::class,
            JellyfinFamilyRootFolders::class,
            JellyfinFamilyWebIdentity::class,
        ] as $service) {
            self::assertContains($service, $services);
        }
    }

    public function testItListsTheMediaServerPortServices(): void
    {
        $services = JellyfinModule::services();
        foreach ([
            JellyfinFamilySyncService::class,
            JellyfinFamilyNotifyClient::class,
            JellyfinFamilyIdentityRefresher::class,
            JellyfinFamilyShowOrders::class,
            JellyfinFamilyRemoteTagGateway::class,
            JellyfinFamilyCastPhotoSource::class,
        ] as $service) {
            self::assertContains($service, $services);
        }
    }

    /**
     * Production's Jellyfin counted 65,536 items in a library where 65,426 were stored and none was
     * new, and the log said something was removed. The line says which way the count went.
     */
    public function testTheCountMismatchLineSaysWhichWayTheCountWent(): void
    {
        self::assertSame(
            'Library "Anime": the server counts 65,536 items, 110 more than the 65,426 stored and 0 new, so it holds items the incremental walk did not return. Tabularr checks a TV library show by show and walks any other library in full.',
            \App\Connections\Jellyfin\Services\JellyfinFamilySyncService::countMismatchMessage('Anime', 65_426, 0, 65_536),
        );
        self::assertSame(
            'Library "Anime": the server counts 65,426 items, 113 fewer than the 65,536 stored and 3 new, so some items were removed. Tabularr checks a TV library show by show and walks any other library in full.',
            \App\Connections\Jellyfin\Services\JellyfinFamilySyncService::countMismatchMessage('Anime', 65_536, 3, 65_426),
        );
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex;

use App\Connections\Plex\Notify\PlexNotifyClient;
use App\Connections\Plex\PlexModule;
use App\Connections\Plex\Probes\PlexConnectionTester;
use App\Connections\Plex\Probes\PlexRootFolders;
use App\Connections\Plex\Probes\PlexWebIdentity;
use App\Connections\Plex\Services\PlexSyncService;
use App\Connections\Registry\ApiKeyLocation;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionScopeCosts;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\MediaServerSyncOption;
use App\Connections\Registry\ScanRequests;
use PHPUnit\Framework\TestCase;

/** The Plex module declares Plex as a media server and lists its media server port services. */
final class PlexModuleTest extends TestCase
{
    public function testItDeclaresItsTypesWithTodaysLabelsPortsAndFileChangeDefaults(): void
    {
        // TaskKeysLockTest holds the task keys, so this test takes them as declared.
        $keys = array_map(static fn(ConnectionTypeDescriptor $d): array => [$d->updateTaskKey, $d->syncTaskKey], PlexModule::descriptors());
        // MatchingSettingsTest holds the answers about names and episode numbers, so this test takes them as declared.
        $answers = array_map(static fn(ConnectionTypeDescriptor $d): array => $d->titleQuestionAnswers, PlexModule::descriptors());
        self::assertEquals(
            [
                new ConnectionTypeDescriptor('plex', ConnectionRole::MediaServer, 'Plex', 32400, 'plex', ScanRequests::Off, scanUnit: 'libraries', scanWeights: new ConnectionScanWeights(plainScan: 1, update: 22, deepUpdate: 8, rereadMediaInfo: 4, baseline: 6, heldAlbumMicroseconds: 12_300), tableAlias: 'p', headerTag: null, remoteIdLabel: 'Rating Key', internalGuidSchemes: ['plex'], tagNoun: 'label', rematchControl: 'Fix Match', credentialName: 'token', metadataDescription: 'Titles, release dates, content ratings, genres, studio, original titles, taglines, collections, and summaries come from Plex. It is the only server with Rotten Tomatoes audience scores.', incrementalWalk: false, updateDescription: 'Plex data is read again in full for every Plex library in scope that overlaps a Tabularr library. No file discovery or MediaInfo runs. Nothing runs when no Plex connection is enabled.', syncOptions: [MediaServerSyncOption::CheckFiles, MediaServerSyncOption::EnrichLeaves], scopeCosts: new ConnectionScopeCosts(175_000, 1_100, 1_940), updateTaskKey: $keys[0][0], syncTaskKey: $keys[0][1], updateTaskIcon: 'fa-server', syncTaskIcon: 'fa-video', writesCast: true, takesBasePath: false, apiKeyLocation: new ApiKeyLocation('Get Info → View XML on any title in Plex Web. The key is the X-Plex-Token value at the end of the address that opens', 'https://support.plex.tv/articles/204059436-finding-an-authentication-token-x-plex-token/'), changes: [ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::LibraryAgents, ConnectionChange::MetadataLocks], keepsEditsByNumber: true, nfoGuidPrefixes: ['tv.plex.agents.nfo', 'local://'], collectionsAreLists: true, changedFileCategories: ['video', 'audio', 'subtitle'], titleQuestionAnswers: $answers[0], ownGroupFields: ['title' => ['not_sent'], 'volume' => ['not_sent'], 'entry' => ['not_sent']], folderIdTags: ['series' => ['{tvdb-', '{tmdb-', '{imdb-', '[imdbid-', '[imdbid='], 'movie' => ['{tmdb-', '{imdb-', '[imdbid-', '[imdbid=']], setsFolderTimes: true),
            ],
            PlexModule::descriptors(),
        );
    }

    /**
     * Plex's changed file kinds leave NFO files and images out while its NFO agent reads them,
     * so the comment beside the kinds names that agent and says why, and never says Plex reads
     * no NFO file.
     */
    public function testTheChangedFileKindsSayWhyTheyLeaveOutWhatItsNfoAgentReads(): void
    {
        $descriptor = PlexModule::descriptors()[0];
        $comment = (string) new \ReflectionClassConstant(PlexModule::class, 'CHANGED_FILE_CATEGORIES')->getDocComment();

        self::assertSame(['video', 'audio', 'subtitle'], $descriptor->changedFileCategories);
        self::assertNotSame([], $descriptor->nfoGuidPrefixes);
        self::assertStringContainsString('`NFO_GUIDS`', $comment);
        self::assertStringContainsString('refresh', $comment);
        self::assertStringNotContainsString('read no NFO', $comment);
    }

    public function testEveryIconItNamesShipsWithTheApp(): void
    {
        foreach (PlexModule::descriptors() as $descriptor) {
            self::assertNotNull($descriptor->logo, $descriptor->type);
            self::assertFileExists(dirname(__DIR__, 4) . '/web/assets/img/logos/' . $descriptor->logo . '.svg');
        }
    }

    public function testItListsTheConnectionProbesOfItsTypes(): void
    {
        $services = PlexModule::services();
        foreach ([
            PlexConnectionTester::class,
            PlexRootFolders::class,
            PlexWebIdentity::class,
            \App\Connections\Plex\SignIn\PlexPinSignIn::class,
        ] as $service) {
            self::assertContains($service, $services);
        }
    }

    public function testItListsItsTitleTagGateway(): void
    {
        self::assertContains(\App\Connections\Plex\Tags\PlexRemoteTagGateway::class, PlexModule::services());
    }

    public function testItListsTheMediaServerPortServices(): void
    {
        $services = PlexModule::services();
        foreach ([
            PlexSyncService::class,
            PlexNotifyClient::class,
        ] as $service) {
            self::assertContains($service, $services);
        }
    }
}

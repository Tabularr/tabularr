<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Probes\ServarrConnectionTester;
use App\Connections\Servarr\Probes\ServarrRootFolders;
use App\Connections\Servarr\Probes\ServarrWebIdentity;
use App\Connections\Servarr\ServarrModule;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Updates\ServarrSyncCoordinator;
use PHPUnit\Framework\TestCase;
use Tests\Support\DeclaredCatalogs;

/** The Servarr module declares the three media managers, in dialog order. */
final class ServarrModuleTest extends TestCase
{
    public function testItDeclaresItsTypesWithTodaysLabelsPortsFileChangeDefaultsAndLibraryKinds(): void
    {
        // MatchingSettingsTest holds the answers about names and episode numbers, so this test takes them as declared.
        $answers = array_map(static fn(ConnectionTypeDescriptor $d): array => $d->titleQuestionAnswers, ServarrModule::descriptors());
        self::assertEquals(
            [
                new ConnectionTypeDescriptor('radarr', ConnectionRole::MediaManager, 'Radarr', 7878, 'radarr', ScanRequests::All, MediaKind::Movie, 'titles', new ConnectionScanWeights(plainScan: 1, update: 22, deepUpdate: 9, rereadMediaInfo: 4, baseline: 5, heldAlbumMicroseconds: 0, forcedTitleMicroseconds: 64_000), headerTag: null, apiKeyLocation: ServarrModule::apiKeyLocation(), changes: [ConnectionChange::FileQualities], changedFileCategories: ['video', 'audio'], titleQuestionAnswers: $answers[0], detailsSource: 'themoviedb', folderFormatName: 'Movie Folder Format', folderIdTokens: ['tmdb' => '{TmdbId}', 'imdb' => '{ImdbId}']),
                new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Sonarr', 8989, 'sonarr', ScanRequests::All, MediaKind::Series, 'titles', new ConnectionScanWeights(plainScan: 1, update: 10, deepUpdate: 4, rereadMediaInfo: 2, baseline: 2, heldAlbumMicroseconds: 0, forcedTitleMicroseconds: 98_000), headerTag: null, versionRefreshes: [ServarrModule::sonarrFiveSeriesDetails()], apiKeyLocation: ServarrModule::apiKeyLocation(), changes: [ConnectionChange::FileQualities], changedFileCategories: ['video', 'audio'], titleQuestionAnswers: $answers[1], detailsSource: 'thetvdb', folderFormatName: 'Series Folder Format', folderIdTokens: ['tvdb' => '{TvdbId}', 'tmdb' => '{TmdbId}', 'imdb' => '{ImdbId}']),
                new ConnectionTypeDescriptor('lidarr', ConnectionRole::MediaManager, 'Lidarr', 8686, 'lidarr', ScanRequests::All, MediaKind::Music, 'albums', new ConnectionScanWeights(plainScan: 3, update: 33, deepUpdate: 13, rereadMediaInfo: 6, baseline: 8, heldAlbumMicroseconds: 72_000, owedReadMicroseconds: 139_000, forcedTitleMicroseconds: 146_000, owedArtistListMicroseconds: 1_450_000), headerTag: null, autoTagRulesOnWrite: false, apiKeyLocation: ServarrModule::apiKeyLocation(), changedFileCategories: ['video', 'audio'], titleQuestionAnswers: $answers[2], detailsSource: 'musicbrainz'),
            ],
            ServarrModule::descriptors(),
        );
    }

    public function testSonarrFiveOwesTheForcedServarrRefreshOfSeriesLibraries(): void
    {
        $declared = ServarrModule::sonarrFiveSeriesDetails();

        self::assertSame(
            ['5.0', 'sonarr_5_series_details', 'force-populate-servarr', [MediaKind::Series], true, false, false],
            [
                $declared->minimumVersion,
                $declared->refresh->key,
                $declared->refresh->preset,
                $declared->refresh->mediaKinds,
                $declared->isMetBy('5.0.0.2742'),
                $declared->isMetBy('4.0.20.3012'),
                $declared->refresh->prerequisite === null,
            ],
        );
    }

    public function testEveryIconItNamesShipsWithTheApp(): void
    {
        foreach (ServarrModule::descriptors() as $descriptor) {
            self::assertNotNull($descriptor->logo, $descriptor->type);
            self::assertFileExists(dirname(__DIR__, 4) . '/web/assets/img/logos/' . $descriptor->logo . '.svg');
        }
    }

    public function testItListsTheConnectionProbesOfItsTypes(): void
    {
        $services = ServarrModule::services();
        foreach ([
            ServarrConnectionTester::class,
            ServarrRootFolders::class,
            ServarrWebIdentity::class,
        ] as $service) {
            self::assertContains($service, $services);
        }
    }

    public function testItListsItsTitleTagGateway(): void
    {
        self::assertContains(\App\Connections\Servarr\Tags\ServarrRemoteTagGateway::class, ServarrModule::services());
    }

    /** The wire facts and the descriptors cover the same types, so no type lacks either. */
    public function testTheWireFactsCoverExactlyTheDeclaredTypes(): void
    {
        self::assertSame(
            array_map(static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type, ServarrModule::descriptors()),
            DeclaredCatalogs::servarrTypes(),
        );
    }

    /**
     * Each media manager port has its Servarr service listed, so the DI providers reach it.
     * The module lists services of other ports too, so the list is checked for these alone.
     */
    public function testItListsAServiceForEachMediaManagerPort(): void
    {
        $services = ServarrModule::services();

        foreach ([ServarrSyncService::class, ServarrPathContexts::class, ServarrSyncCoordinator::class] as $service) {
            self::assertContains($service, $services);
        }
        self::assertSame($services, array_values(array_unique($services)));
    }
}

<?php

declare(strict_types=1);

namespace App\Connections\Servarr;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ApiKeyLocation;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ScanRequests;
use App\Connections\Registry\ServiceVersionRefresh;
use App\Connections\Registry\TitleQuestion;
use App\Connections\Servarr\Cover\ServarrArtworkSource;
use App\Connections\Servarr\Probes\ServarrConnectionTester;
use App\Connections\Servarr\Probes\ServarrDetector;
use App\Connections\Servarr\Probes\ServarrRootFolders;
use App\Connections\Servarr\Probes\ServarrWebIdentity;
use App\Connections\Servarr\Resolution\ServarrTitleListing;
use App\Connections\Servarr\Services\FilenameLayoutPuller;
use App\Connections\Servarr\Services\LidarrFolderRescan;
use App\Connections\Servarr\Services\ServarrFileRecords;
use App\Connections\Servarr\Services\ServarrHistoryFeed;
use App\Connections\Servarr\Services\ServarrLibraryRescan;
use App\Connections\Servarr\Services\ServarrNfoWriter;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\Connections\Servarr\Services\ServarrReleaseEdits;
use App\Connections\Servarr\Services\ServarrReleaseProfiles;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Services\ServarrTitleAdder;
use App\Connections\Servarr\Services\ServarrTitleCommands;
use App\Connections\Servarr\Services\ServarrTitleEdits;
use App\Connections\Servarr\Services\ServarrTitleRecords;
use App\Connections\Servarr\Services\SonarrPlexmatchConsumer;
use App\Connections\Servarr\Services\SonarrSeasonFolders;
use App\Connections\Servarr\Services\SonarrSeriesTypes;
use App\Connections\Servarr\Services\VersionTagCustomFormatPusher;
use App\Connections\Servarr\Tags\ServarrRemoteTagGateway;
use App\Connections\Servarr\Updates\ServarrSyncCoordinator;
use App\Connections\Servarr\Updates\ServarrTitleRemovalProcessor;
use App\Connections\Servarr\Updates\ServarrTrashUnmonitorProcessor;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Files\FileTypeService;
use App\Core\Utils\SettingsPath;

/** The Servarr adapter's connection types: Radarr, Sonarr and Lidarr, the media managers. */
final class ServarrModule implements ConnectionModule
{
    /**
     * Where Sonarr answers each question about a title's name, in Sonarr's own names for its settings.
     *
     * @var array<string, string>
     */
    private const array SONARR_TITLE_ANSWERS = [
        TitleQuestion::Source->value => 'Sonarr has no setting for it, because it always asks TVDB.',
        TitleQuestion::EpisodeOrder->value => 'Sonarr 4 uses TVDB\'s aired order. Sonarr 5 has an "Episode Order" setting for each series, which you choose when you add the series. The Edit button on the series\' page changes it only while the series has no episode files.',
        TitleQuestion::Language->value => 'Sonarr 4 uses English. Sonarr 5 has a language for each series, which the Edit button on the series\' page changes.',
        TitleQuestion::RatingCountry->value => 'Sonarr has no setting for it.',
        TitleQuestion::OriginalTitle->value => 'Sonarr has no setting for it.',
    ];

    /**
     * Where Radarr answers each question about a title's name, in Radarr's own names for its settings.
     *
     * @var array<string, string>
     */
    private const array RADARR_TITLE_ANSWERS = [
        TitleQuestion::Source->value => 'Radarr has no setting for it, because it always asks TMDB.',
        TitleQuestion::EpisodeOrder->value => 'Radarr holds movies only, so it has no episodes to number.',
        TitleQuestion::Language->value => 'The "Movie Info Language" setting, in the Language section of ' . self::RADARR_UI . ' in Radarr.',
        TitleQuestion::RatingCountry->value => 'The "Certification Country" setting, in the Options section of ' . self::RADARR_METADATA . ' in Radarr.',
        TitleQuestion::OriginalTitle->value => 'Radarr has no setting for it.',
    ];

    /** Radarr's own Settings pages, held on one line as `SettingsPath::of()` holds a path, which `SettingsPathTest` checks. */
    private const string RADARR_UI = 'Settings' . SettingsPath::FIRST_ARROW . 'UI';

    private const string RADARR_METADATA = 'Settings' . SettingsPath::FIRST_ARROW . 'Metadata';

    /** A media manager tracks videos and audio, so no other new or changed file makes it read a title again. */
    private const array CHANGED_FILE_CATEGORIES = [FileTypeService::CATEGORY_VIDEO, FileTypeService::CATEGORY_AUDIO];

    public static function descriptors(): array
    {
        return [
            new ConnectionTypeDescriptor('radarr', ConnectionRole::MediaManager, 'Radarr', 7878, 'radarr', ScanRequests::All, MediaKind::Movie, 'titles', new ConnectionScanWeights(plainScan: 1, update: 22, deepUpdate: 9, rereadMediaInfo: 4, baseline: 5, heldAlbumMicroseconds: 0, forcedTitleMicroseconds: 64_000), apiKeyLocation: self::apiKeyLocation(), changes: [ConnectionChange::FileQualities, ConnectionChange::ReleaseProfiles], changedFileCategories: self::CHANGED_FILE_CATEGORIES, titleQuestionAnswers: self::RADARR_TITLE_ANSWERS, detailsSource: 'themoviedb'),
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Sonarr', 8989, 'sonarr', ScanRequests::All, MediaKind::Series, 'titles', new ConnectionScanWeights(plainScan: 1, update: 10, deepUpdate: 4, rereadMediaInfo: 2, baseline: 2, heldAlbumMicroseconds: 0, forcedTitleMicroseconds: 98_000), versionRefreshes: [self::sonarrFiveSeriesDetails()], apiKeyLocation: self::apiKeyLocation(), changes: [ConnectionChange::FileQualities, ConnectionChange::ReleaseProfiles], changedFileCategories: self::CHANGED_FILE_CATEGORIES, titleQuestionAnswers: self::SONARR_TITLE_ANSWERS, detailsSource: 'thetvdb', plainCleanTitlesSince: '5'),
            new ConnectionTypeDescriptor('lidarr', ConnectionRole::MediaManager, 'Lidarr', 8686, 'lidarr', ScanRequests::All, MediaKind::Music, 'albums', new ConnectionScanWeights(plainScan: 3, update: 33, deepUpdate: 13, rereadMediaInfo: 6, baseline: 8, heldAlbumMicroseconds: 72_000, owedReadMicroseconds: 139_000, forcedTitleMicroseconds: 146_000, owedArtistListMicroseconds: 1_450_000), autoTagRulesOnWrite: false, apiKeyLocation: self::apiKeyLocation(), changedFileCategories: self::CHANGED_FILE_CATEGORIES, detailsSource: 'musicbrainz'),
        ];
    }

    /** Each app shows its key under Security on its General settings page. */
    public static function apiKeyLocation(): ApiKeyLocation
    {
        return new ApiKeyLocation(SettingsPath::of('Settings', 'General', 'Security', 'API Key'), '/settings/general');
    }

    /**
     * Sonarr 5 adds translated titles, the episode order and the metadata language to a series.
     *
     * It fetches translations only for a series it refreshed since its upgrade, so Update All
     * comes first. See docs/MEDIA_MANAGERS.md "API versions".
     */
    public static function sonarrFiveSeriesDetails(): ServiceVersionRefresh
    {
        return new ServiceVersionRefresh('5.0', new OwedRefresh(
            key         : 'sonarr_5_series_details',
            preset      : 'force-populate-servarr',
            mediaKinds  : [MediaKind::Series],
            title       : 'Sonarr 5 translated titles and episode orders',
            benefit     : 'Finds a series by the titles Sonarr 5 translates, and shows the episode order and metadata language it keeps.',
            cost        : OwedRefreshCost::Heavy,
            prerequisite: 'Run Update All on the Sonarr Series page first, so Sonarr 5 fetches the translations.',
        ));
    }

    public static function services(): array
    {
        return [
            ServarrConnectionTester::class,
            ServarrRootFolders::class,
            ServarrWebIdentity::class,
            ServarrDetector::class,
            ServarrSyncService::class,
            ServarrPathContexts::class,
            ServarrSyncCoordinator::class,
            ServarrRemoteTagGateway::class,
            ServarrArtworkSource::class,
            ServarrTitleCommands::class,
            LidarrFolderRescan::class,
            ServarrFileRecords::class,
            ServarrTitleRecords::class,
            ServarrTitleListing::class,
            ServarrTitleEdits::class,
            ServarrTitleRemovalProcessor::class,
            ServarrTitleAdder::class,
            ServarrTrashUnmonitorProcessor::class,
            FilenameLayoutPuller::class,
            ServarrLibraryRescan::class,
            ServarrReleaseEdits::class,
            ServarrReleaseProfiles::class,
            VersionTagCustomFormatPusher::class,
            ServarrDeepLink::class,
            ServarrWebhookReader::class,
            ServarrWebhookSetup::class,
            ServarrHistoryFeed::class,
            SonarrPlexmatchConsumer::class,
            SonarrSeriesTypes::class,
            SonarrSeasonFolders::class,
            ServarrNfoWriter::class,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Connections\Plex;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Cover\PlexArtworkSource;
use App\Connections\Plex\Cover\PlexCastPhotoSource;
use App\Connections\Plex\EpisodeOrders\PlexShowOrders;
use App\Connections\Plex\MetadataLocks\PlexMetadataLocks;
use App\Connections\Plex\Notify\PlexNfoReader;
use App\Connections\Plex\Notify\PlexNotifyClient;
use App\Connections\Plex\Plexmatch\PlexPlexmatchReader;
use App\Connections\Plex\Probes\PlexConnectionTester;
use App\Connections\Plex\Probes\PlexDetector;
use App\Connections\Plex\Probes\PlexLibraryFileCounts;
use App\Connections\Plex\Probes\PlexPlaybackProbe;
use App\Connections\Plex\Probes\PlexRootFolders;
use App\Connections\Plex\Probes\PlexWebIdentity;
use App\Connections\Plex\ProviderSetup\PlexProviderSetup;
use App\Connections\Plex\Services\PlexChangeFeed;
use App\Connections\Plex\Services\PlexIdentityRefresher;
use App\Connections\Plex\Services\PlexSyncService;
use App\Connections\Plex\SignIn\PlexPinSignIn;
use App\Connections\Plex\Tags\PlexRemoteTagGateway;
use App\Connections\Plex\WatchHistory\PlexWatchHistory;
use App\Connections\Registry\ApiKeyLocation;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionScopeCosts;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\MediaServerSyncOption;
use App\Connections\Registry\ScanRequests;
use App\Connections\Registry\TitleQuestion;
use App\Library\Extensions\FileTypeService;

/** The Plex adapter's connection type, a media server, and the services of its ports. */
final class PlexModule implements ConnectionModule
{
    /**
     * Where Plex answers each question about a title's name, in Plex's own names for its settings.
     *
     * @var array<string, string>
     */
    private const array TITLE_ANSWERS = [
        TitleQuestion::Source->value => 'The "Agent" setting, in the Advanced section of a library\'s settings in Plex.',
        TitleQuestion::EpisodeOrder->value => 'The "Episode Ordering" setting, in the Advanced section of a library\'s settings in Plex. A show has the same setting in the Advanced section of its own settings.',
        TitleQuestion::Language->value => 'The "Language" setting in a library\'s settings in Plex, next to the library\'s name. A show or a movie has a "Metadata language" setting in the Advanced section of its own settings.',
        TitleQuestion::RatingCountry->value => 'The "Certification Country" setting, in the Advanced section of a library\'s settings in Plex.',
        TitleQuestion::OriginalTitle->value => 'The "Use original titles" setting, in the Advanced section of a library\'s settings in Plex. A show or a movie has a "Use original title" setting in the Advanced section of its own settings.',
    ];

    /**
     * Plex reads videos, audio, and subtitles beside them. Its NFO agent and its local media
     * assets, `NFO_GUIDS`, read NFO files and local images when Plex refreshes an item's
     * metadata. A scan asks Plex for no refresh, and a read of Plex shows only what Plex
     * refreshed, so these kinds leave NFO files and images out.
     */
    private const array CHANGED_FILE_CATEGORIES = [FileTypeService::CATEGORY_VIDEO, FileTypeService::CATEGORY_AUDIO, FileTypeService::CATEGORY_SUBTITLE];

    /**
     * What the GUIDs of items begin with that Plex reads NFO files for. One whose file names no id, or
     * that another agent of a custom agent could not match, stays local.
     */
    private const array NFO_GUIDS = ['tv.plex.agents.nfo', 'local://'];

    /**
     * The ID tags Plex matches a show's or a movie's folder by, rather than by its name, by the
     * library's kind. It reads every ID in braces and an IMDb ID in brackets with either separator,
     * but passes over a TMDB or TheTVDB ID in brackets. See docs/CONNECTIONS.md "Folder IDs".
     */
    private const array FOLDER_ID_TAGS = [
        'series' => ['{tvdb-', '{tmdb-', '{imdb-', '[imdbid-', '[imdbid='],
        'movie'  => ['{tmdb-', '{imdb-', '[imdbid-', '[imdbid='],
    ];

    /**
     * Plex calls its item handle a rating key, and it calls its control that matches a series or a movie again Fix Match.
     * Native agent GUIDs such as `plex://movie/abc` are internal handles with no value to a reader.
     * A forced Plex walk reads every section in full, so its Get Latest action needs no full walk.
     * `PlexSyncService::optionsFor()` reads the file checks and the per-leaf detail.
     * Plex writes a title's cast, as Jellyfin and Emby do.
     */
    public static function descriptors(): array
    {
        return [
            new ConnectionTypeDescriptor(
                'plex',
                ConnectionRole::MediaServer,
                'Plex',
                32400,
                'plex',
                ScanRequests::Off,
                credentialName: 'token',
                scanUnit: 'libraries',
                scanWeights: new ConnectionScanWeights(plainScan: 1, update: 22, deepUpdate: 8, rereadMediaInfo: 4, baseline: 6, heldAlbumMicroseconds: 12_300),
                tableAlias: 'p',
                remoteIdLabel: 'Rating Key',
                internalGuidSchemes: ['plex'],
                nfoGuidPrefixes: self::NFO_GUIDS,
                tagNoun: 'label',
                rematchControl: 'Fix Match',
                metadataDescription: 'Titles, release dates, content ratings, genres, studio, original titles, taglines, collections, and summaries come from Plex. It is the only server with Rotten Tomatoes audience scores.',
                updateDescription: 'Plex data is read again in full for every Plex library in scope that overlaps a Tabularr library. No file discovery or MediaInfo runs. Nothing runs when no Plex connection is enabled.',
                syncOptions: [MediaServerSyncOption::CheckFiles, MediaServerSyncOption::EnrichLeaves],
                scopeCosts: new ConnectionScopeCosts(SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS, SettingsRegistry::PLEX_WALK_FILE_COST_MICROSECONDS, SettingsRegistry::PLEX_SCAN_WALK_FILE_COST_MICROSECONDS),
                updateTaskKey: '035ebe58',
                syncTaskKey: 'e2c0a608',
                updateTaskIcon: 'fa-server',
                syncTaskIcon: 'fa-video',
                writesCast: true,
                keepsEditsByNumber: true,
                collectionsAreLists: true,
                takesBasePath: false,
                apiKeyLocation: new ApiKeyLocation('Get Info → View XML on any title in Plex Web. The key is the X-Plex-Token value at the end of the address that opens', 'https://support.plex.tv/articles/204059436-finding-an-authentication-token-x-plex-token/'),
                changes: [ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::LibraryAgents, ConnectionChange::MetadataLocks],
                changedFileCategories: self::CHANGED_FILE_CATEGORIES,
                titleQuestionAnswers: self::TITLE_ANSWERS,
                // The Not Sent by Tabularr columns, which only the server Tabularr's metadata provider serves has.
                ownGroupFields: ['title' => ['not_sent'], 'volume' => ['not_sent'], 'entry' => ['not_sent']],
                folderIdTags: self::FOLDER_ID_TAGS,
                setsFolderTimes: true,
            ),
        ];
    }

    public static function services(): array
    {
        return [
            PlexConnectionTester::class,
            PlexRootFolders::class,
            PlexLibraryFileCounts::class,
            PlexWebIdentity::class,
            PlexDetector::class,
            PlexPinSignIn::class,
            PlexSyncService::class,
            PlexIdentityRefresher::class,
            PlexNotifyClient::class,
            PlexNfoReader::class,
            PlexRemoteTagGateway::class,
            PlexDeepLink::class,
            PlexArtworkSource::class,
            PlexCastPhotoSource::class,
            PlexPlaybackProbe::class,
            PlexChangeFeed::class,
            PlexWatchHistory::class,
            PlexShowOrders::class,
            PlexMetadataLocks::class,
            PlexProviderSetup::class,
            PlexPlexmatchReader::class,
        ];
    }
}

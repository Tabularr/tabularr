<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkSource;
use App\Connections\Jellyfin\Cover\JellyfinFamilyCastPhotoSource;
use App\Connections\Jellyfin\EpisodeOrders\JellyfinFamilyShowOrders;
use App\Connections\Jellyfin\MetadataLocks\JellyfinFamilyMetadataLocks;
use App\Connections\Jellyfin\Notify\JellyfinFamilyNfoReader;
use App\Connections\Jellyfin\Notify\JellyfinFamilyNotifyClient;
use App\Connections\Jellyfin\Probes\JellyfinFamilyConnectionTester;
use App\Connections\Jellyfin\Probes\JellyfinFamilyDetector;
use App\Connections\Jellyfin\Probes\JellyfinFamilyLibraryFileCounts;
use App\Connections\Jellyfin\Probes\JellyfinFamilyPlaybackProbe;
use App\Connections\Jellyfin\Probes\JellyfinFamilyRootFolders;
use App\Connections\Jellyfin\Probes\JellyfinFamilyWebIdentity;
use App\Connections\Jellyfin\Services\JellyfinFamilyChangeFeed;
use App\Connections\Jellyfin\Services\JellyfinFamilyIdentityRefresher;
use App\Connections\Jellyfin\Services\JellyfinFamilyNfoSavers;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Jellyfin\SignIn\JellyfinFamilyPasswordSignIn;
use App\Connections\Jellyfin\SignIn\JellyfinQuickConnect;
use App\Connections\Jellyfin\Tags\JellyfinFamilyRemoteTagGateway;
use App\Connections\Jellyfin\WatchHistory\JellyfinFamilyWatchHistory;
use App\Connections\Registry\ApiKeyLocation;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionScopeCosts;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ScanRequests;
use App\Connections\Registry\TitleQuestion;
use App\Core\Files\FileTypeService;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * The Jellyfin family adapter's connection types, Jellyfin and Emby, both media servers, and
 * the services of its ports.
 *
 * Both listen on 8096 out of the box. When both run on one host, the user gives one a
 * different port in its connection settings.
 */
final class JellyfinModule implements ConnectionModule
{
    /**
     * Where Jellyfin answers each question about a title's name, in Jellyfin's own names for its settings,
     * as the web client of Jellyfin 10.11 shows them.
     *
     * @var array<string, string>
     */
    private const array JELLYFIN_TITLE_ANSWERS = [
        TitleQuestion::Source->value => 'The lists of metadata downloaders in a library\'s settings in Jellyfin, such as "Metadata downloaders (Movies)". The downloader at the top of a list is asked first, and those below it only fill in what is missing.',
        TitleQuestion::EpisodeOrder->value => 'The "Display order" setting of a show, in the dialog that Edit metadata opens from the show\'s menu in Jellyfin. A library has no setting for it.',
        TitleQuestion::Language->value => 'The "Preferred download language" setting in a library\'s settings in Jellyfin. A show or a movie has the same setting in the ' . NameMark::OPEN . 'Metadata Settings' . NameMark::CLOSE . ' section of the dialog that Edit metadata opens.',
        TitleQuestion::RatingCountry->value => 'The "Country/Region" setting in a library\'s settings in Jellyfin. A show or a movie has the same setting in the ' . NameMark::OPEN . 'Metadata Settings' . NameMark::CLOSE . ' section of the dialog that Edit metadata opens.',
        TitleQuestion::OriginalTitle->value => 'Jellyfin has no setting for it. It keeps a title\'s original name beside the translated one, as "Original title" in the dialog that Edit metadata opens.',
    ];

    /**
     * Where Emby answers each question about a title's name, in Emby's own names for its settings, as
     * the web client of Emby 4.9 shows them. A library calls its rating country "Certification
     * country", and a title's Edit Metadata dialog calls it "Country".
     *
     * @var array<string, string>
     */
    private const array EMBY_TITLE_ANSWERS = [
        TitleQuestion::Source->value => 'The lists of metadata downloaders in a library\'s settings in Emby, such as "Movie Metadata Downloaders". The downloader at the top of a list is asked first, and those below it only fill in what is missing.',
        TitleQuestion::EpisodeOrder->value => 'The "Display order" setting of a show, in the dialog that ' . NameMark::OPEN . 'Edit Metadata' . NameMark::CLOSE . ' opens from the show\'s menu in Emby. A library has no setting for it.',
        TitleQuestion::Language->value => 'The "Preferred metadata download language" setting in a library\'s settings in Emby. A show or a movie has the same setting in the ' . NameMark::OPEN . 'Metadata Settings' . NameMark::CLOSE . ' section at the end of the dialog that ' . NameMark::OPEN . 'Edit Metadata' . NameMark::CLOSE . ' opens.',
        TitleQuestion::RatingCountry->value => 'The "Certification country" setting in a library\'s settings in Emby. A show or a movie has a "Country" setting in the ' . NameMark::OPEN . 'Metadata Settings' . NameMark::CLOSE . ' section at the end of the dialog that ' . NameMark::OPEN . 'Edit Metadata' . NameMark::CLOSE . ' opens.',
        TitleQuestion::OriginalTitle->value => 'Emby has no setting for it.',
    ];

    /** Jellyfin and Emby read videos, audio, subtitles, and the NFO files and images beside them. */
    private const array CHANGED_FILE_CATEGORIES = [FileTypeService::CATEGORY_VIDEO, FileTypeService::CATEGORY_AUDIO, FileTypeService::CATEGORY_SUBTITLE, FileTypeService::CATEGORY_TEXT, FileTypeService::CATEGORY_IMAGE];

    /** An IMDb ID in each spelling of a folder's ID tag. */
    private const array IMDB_TAGS = ['{imdb-', '{imdb=', '{imdbid-', '{imdbid=', '[imdb-', '[imdb=', '[imdbid-', '[imdbid=', '(imdb-', '(imdb=', '(imdbid-', '(imdbid='];

    /** A TMDB ID in each spelling of a folder's ID tag in braces or brackets. */
    private const array TMDB_TAGS = ['{tmdb-', '{tmdb=', '{tmdbid-', '{tmdbid=', '[tmdb-', '[tmdb=', '[tmdbid-', '[tmdbid='];

    /** A TheTVDB ID in each spelling of a folder's ID tag in braces or brackets. */
    private const array TVDB_TAGS = ['{tvdb-', '{tvdb=', '{tvdbid-', '{tvdbid=', '[tvdb-', '[tvdb=', '[tvdbid-', '[tvdbid='];

    /** A TMDB ID in each spelling of a folder's ID tag in parentheses. */
    private const array TMDB_TAGS_IN_PARENTHESES = ['(tmdb-', '(tmdb=', '(tmdbid-', '(tmdbid='];

    /** A TheTVDB ID in each spelling of a folder's ID tag in parentheses. */
    private const array TVDB_TAGS_IN_PARENTHESES = ['(tvdb-', '(tvdb=', '(tvdbid-', '(tvdbid='];

    /**
     * The ID tags Jellyfin 12.0 and later matches a show's or a movie's folder by, rather than by
     * its name, by the library's kind. It reads each ID with and without `id` after the provider,
     * with either separator, in brackets, braces, or parentheses. A movie's folder is never matched
     * by a TheTVDB ID. See docs/CONNECTIONS.md "Folder IDs".
     */
    private const array JELLYFIN_FOLDER_ID_TAGS = [
        'series' => [...self::TVDB_TAGS, ...self::TVDB_TAGS_IN_PARENTHESES, ...self::TMDB_TAGS, ...self::TMDB_TAGS_IN_PARENTHESES, ...self::IMDB_TAGS],
        'movie'  => [...self::TMDB_TAGS, ...self::TMDB_TAGS_IN_PARENTHESES, ...self::IMDB_TAGS],
    ];

    /**
     * What Jellyfin matched a folder by before 12.0, as {@see JELLYFIN_FOLDER_ID_TAGS} are what it
     * reads now. It read a TMDB or TheTVDB ID only in brackets and with `id` after the provider,
     * and an IMDb ID in any spelling.
     */
    private const array JELLYFIN_10_FOLDER_ID_TAGS = [
        'series' => ['[tvdbid-', '[tvdbid=', '[tmdbid-', '[tmdbid=', ...self::IMDB_TAGS],
        'movie'  => ['[tmdbid-', '[tmdbid=', ...self::IMDB_TAGS],
    ];

    /**
     * The ID tags Emby matches a folder by, as {@see JELLYFIN_FOLDER_ID_TAGS} are Jellyfin's. A
     * show's folder is matched only by its TheTVDB ID, and a TMDB or IMDb ID there does not keep the
     * show from being matched by its name, while a movie's folder is matched by its TMDB or IMDb ID.
     * Emby 4.9 and 4.10 read a TMDB or TheTVDB ID in braces and brackets and pass over one in parentheses.
     */
    private const array EMBY_FOLDER_ID_TAGS = [
        'series' => self::TVDB_TAGS,
        'movie'  => [...self::TMDB_TAGS, ...self::IMDB_TAGS],
    ];

    /** Both walk from an incremental baseline, which their Get Latest action distrusts, and both write a title's cast. */
    public static function descriptors(): array
    {
        return [
            new ConnectionTypeDescriptor('jellyfin', ConnectionRole::MediaServer, 'Jellyfin', 8096, 'jellyfin', ScanRequests::Off, scanUnit: 'libraries', scanWeights: new ConnectionScanWeights(plainScan: 4, update: 5, deepUpdate: 54, rereadMediaInfo: 2, baseline: 2, heldAlbumMicroseconds: 81_000), tableAlias: 'j', headerTag: 'JF', incrementalWalk: true, scopeCosts: new ConnectionScopeCosts(SettingsRegistry::JELLYFIN_TARGETED_ITEM_COST_MICROSECONDS, SettingsRegistry::JELLYFIN_WALK_FILE_COST_MICROSECONDS, SettingsRegistry::JELLYFIN_SCAN_WALK_FILE_COST_MICROSECONDS), updateTaskKey: '73a56416', syncTaskKey: '506e6fc9', updateTaskIcon: 'fa-house-signal', syncTaskIcon: 'fa-couch', apiKeyLocation: new ApiKeyLocation(SettingsPath::of('Dashboard', 'API Keys'), '/web/#/dashboard/keys'), writesCast: true, changes: [ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::MetadataLocks], fieldsNotGiven: ['collection'], readsAlbumNfo: true, changedFileCategories: self::CHANGED_FILE_CATEGORIES, titleQuestionAnswers: self::JELLYFIN_TITLE_ANSWERS, folderIdTags: self::JELLYFIN_FOLDER_ID_TAGS, earlierFolderIdTags: ['12.0' => self::JELLYFIN_10_FOLDER_ID_TAGS]),
            new ConnectionTypeDescriptor('emby', ConnectionRole::MediaServer, 'Emby', 8096, 'emby', ScanRequests::Off, scanUnit: 'libraries', scanWeights: new ConnectionScanWeights(plainScan: 4, update: 7, deepUpdate: 10, rereadMediaInfo: 2, baseline: 2, heldAlbumMicroseconds: 97_000), tableAlias: 'eb', incrementalWalk: true, scopeCosts: new ConnectionScopeCosts(SettingsRegistry::EMBY_TARGETED_ITEM_COST_MICROSECONDS, SettingsRegistry::EMBY_WALK_FILE_COST_MICROSECONDS, SettingsRegistry::EMBY_SCAN_WALK_FILE_COST_MICROSECONDS), updateTaskKey: 'b299c95a', syncTaskKey: '17fdcb5c', updateTaskIcon: 'fa-network-wired', syncTaskIcon: 'fa-ticket', apiKeyLocation: new ApiKeyLocation(SettingsPath::of('Settings', 'API Keys'), '/web/index.html#!/apikeys'), writesCast: true, changes: [ConnectionChange::WatchHistory, ConnectionChange::EpisodeOrders, ConnectionChange::MetadataLocks], fieldsNotGiven: ['collection'], changedFileCategories: self::CHANGED_FILE_CATEGORIES, titleQuestionAnswers: self::EMBY_TITLE_ANSWERS, folderIdTags: self::EMBY_FOLDER_ID_TAGS),
        ];
    }

    public static function services(): array
    {
        return [
            JellyfinFamilyConnectionTester::class,
            JellyfinFamilyRootFolders::class,
            JellyfinFamilyLibraryFileCounts::class,
            JellyfinFamilyWebIdentity::class,
            JellyfinFamilyDetector::class,
            JellyfinQuickConnect::class,
            JellyfinFamilyPasswordSignIn::class,
            JellyfinFamilySyncService::class,
            JellyfinFamilyNotifyClient::class,
            JellyfinFamilyNfoReader::class,
            JellyfinFamilyIdentityRefresher::class,
            JellyfinFamilyDeepLink::class,
            JellyfinFamilyArtworkSource::class,
            JellyfinFamilyPlaybackProbe::class,
            JellyfinFamilyChangeFeed::class,
            JellyfinFamilyWatchHistory::class,
            JellyfinFamilyNfoSavers::class,
            JellyfinFamilyMetadataLocks::class,
            JellyfinFamilyShowOrders::class,
            JellyfinFamilyRemoteTagGateway::class,
            JellyfinFamilyCastPhotoSource::class,
        ];
    }
}

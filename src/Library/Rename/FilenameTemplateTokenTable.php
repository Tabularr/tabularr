<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Config\Model\MediaKind;
use App\Core\Utils\NameMark;

/**
 * The Sonarr, Radarr and Lidarr file-token catalog this engine knows.
 *
 * Each `ENTRIES` row is one `{Token}`: the canonical spelling, the simplified context key,
 * the column it reads, and whether this app can fill it. Unknown `{…}` stays literal.
 *
 * `builderScopes()` is the same catalog ordered for the template builder, one scope per
 * {@see MediaKind}, so the picker and the engine's token list are one list rather than
 * two that drift.
 *
 * @phpstan-type TokenRow array{token: string, key: string, column: string, format: string, unfillable: bool}
 * @phpstan-type CatalogRow array{insert: string, key: string, sample: string, required?: bool, blank?: string, modifiers?: list<string>}
 * @phpstan-type BuilderRow array{insert: string, key: string, sample: string, required: bool, unfillable: bool, blank: string, modifiers: list<string>}
 * @phpstan-type BuilderCategory array{key: string, label: string, note: string, rows: list<BuilderRow>}
 * @phpstan-type BuilderScope array{label: string, required: list<string>, categories: list<BuilderCategory>}
 */
final class FilenameTemplateTokenTable
{
    /**
     * Path and JSON-blob `{group.field}` ids that skip the file rather than writing a
     * path or a document into a name.
     *
     * @var list<string>
     */
    public const array BLOCKED_FIELDS = [
        'file.file_path',
        'file.folder_path',
        'file.root_dir',
        'title.title_path',
    ];

    /**
     * Column names that are JSON documents in every mediainfo group.
     *
     * @var list<string>
     */
    public const array BLOCKED_COLUMN_NAMES = [
        'extra',
        'misc',
    ];

    /**
     * Column names that hold a web address in every group that has them, whose slashes and colons
     * no file name can hold. They are a metadata provider's homepage, and the links, the trailers,
     * and the sources a title is based on that a provider's Details keep.
     *
     * @var list<string>
     */
    public const array BLOCKED_ADDRESS_NAMES = [
        'homepage',
        'official_site',
        'facebook',
        'instagram',
        'twitter',
        'youtube',
        'reddit',
        'tiktok',
        'trailers',
        'based_on',
    ];

    /** The key of the episode number token, which a file of two or more episodes writes as a range. */
    public const string EPISODE_KEY = 'episode';

    /**
     * The numbers a template that names them needs for every media kind, so a film or a file in
     * a work folder with none skips rather than renders the letters around them, as `SE`.
     *
     * @var list<string>
     */
    public const array NEEDED_NUMBER_KEYS = ['season', self::EPISODE_KEY];

    /** The key of the air date token, which stands for the episode's number in a format such as Sonarr's Daily one. */
    public const string AIR_DATE_KEY = 'airdate';

    /**
     * The tokens that number an episode. A template that names its air date and none of these
     * tells the episodes apart by the date alone, so a file with no air date skips, and so does a
     * file of two or more episodes, whose name would hold the first date alone. A season is the
     * same for many episodes, so it is not among them.
     *
     * @var list<string>
     */
    public const array EPISODE_NUMBER_KEYS = [self::EPISODE_KEY, 'absolute'];

    /**
     * Context keys that print a number, which a `:00` formatter pads rather than truncates.
     *
     * @var list<string>
     */
    public const array NUMBER_KEYS = [
        'season',
        'episode',
        'absolute',
        'medium',
        'track',
    ];

    /**
     * @return list<TokenRow>
     */
    public static function entries(): array
    {
        return self::ENTRIES;
    }

    /**
     * @return array<string, TokenRow>
     */
    public static function byKey(): array
    {
        /** @var array<string, TokenRow>|null $map */
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $built = [];
        foreach (self::ENTRIES as $row) {
            $built[$row['key']] = $row;
        }

        return $map = $built;
    }

    public static function isKnown(string $name): bool
    {
        $key = self::simplify($name);

        return $key !== '' && isset(self::byKey()[$key]);
    }

    public static function simplify(string $name): string
    {
        $stripped = preg_replace('/[\s_\W]+/', '', $name);

        return strtolower(is_string($stripped) ? $stripped : $name);
    }

    public static function isBlockedField(string $groupField): bool
    {
        if (in_array($groupField, self::BLOCKED_FIELDS, true)) {
            return true;
        }
        $dot = strpos($groupField, '.');
        if ($dot === false) {
            return false;
        }
        $group = substr($groupField, 0, $dot);
        $field = substr($groupField, $dot + 1);
        if (in_array($field, self::BLOCKED_COLUMN_NAMES, true) || in_array($field, self::BLOCKED_ADDRESS_NAMES, true)) {
            return true;
        }

        return str_starts_with($group, 'calc_');
    }

    public static function blockedSkipReason(string $groupField): string
    {
        if (in_array($groupField, self::BLOCKED_FIELDS, true)) {
            return 'This template includes a file path.';
        }
        $dot = strpos($groupField, '.');
        $field = $dot === false ? $groupField : substr($groupField, $dot + 1);
        if (in_array($field, self::BLOCKED_COLUMN_NAMES, true)) {
            return 'This template includes a JSON document.';
        }
        if (in_array($field, self::BLOCKED_ADDRESS_NAMES, true)) {
            return 'This template includes a web address, which a file name cannot hold.';
        }

        return 'This template includes a calculated field.';
    }

    /**
     * The builder's token list, keyed by the {@see MediaKind} value of each scope.
     *
     * Series carries Sonarr's categories in Sonarr's order, Movie Radarr's and Music
     * Lidarr's. A row names the text the builder puts between the braces, the sample it
     * falls back to when no file context is loaded, and the modifiers the engine
     * implements for it. `required` lists the context keys whose blank value skips a file
     * of that scope. The app's own `{group.field}` columns are a further category the
     * caller adds.
     *
     * @return array<string, BuilderScope>
     */
    public static function builderScopes(): array
    {
        /** @var array<string, BuilderScope>|null $built */
        static $built = null;
        if ($built !== null) {
            return $built;
        }
        $scopes = [];
        foreach ([MediaKind::Series, MediaKind::Movie, MediaKind::Music] as $kind) {
            $categories = self::scopeCategories($kind);
            $scopes[$kind->value] = [
                'label' => $kind->label(),
                'required' => self::requiredKeysOf($categories),
                'categories' => $categories,
            ];
        }

        return $built = $scopes;
    }

    /**
     * The context keys whose blank value skips a file of this scope, in builder order.
     *
     * A file with no scope requires none.
     *
     * @return list<string>
     */
    public static function requiredKeys(?MediaKind $scope): array
    {
        return $scope === null ? [] : self::builderScopes()[$scope->value]['required'];
    }

    /**
     * @return list<BuilderCategory>
     */
    private static function scopeCategories(MediaKind $kind): array
    {
        return match ($kind) {
            MediaKind::Series => self::seriesCategories(),
            MediaKind::Movie  => self::movieCategories(),
            MediaKind::Music  => self::musicCategories(),
        };
    }

    /**
     * @param list<BuilderCategory> $categories
     * @return list<string>
     */
    private static function requiredKeysOf(array $categories): array
    {
        $keys = [];
        foreach ($categories as $category) {
            foreach ($category['rows'] as $row) {
                if ($row['required'] && !in_array($row['key'], $keys, true)) {
                    $keys[] = $row['key'];
                }
            }
        }

        return $keys;
    }

    /**
     * @return list<BuilderCategory>
     */
    private static function seriesCategories(): array
    {
        return [
            self::category('series', 'Series', self::SERIES_ROWS, self::TITLE_NOTE),
            self::category('series_id', 'Series ID', self::SERIES_ID_ROWS),
            self::category('season', 'Season', self::SEASON_ROWS, 'A series file with no season number is skipped.'),
            self::category('episode', 'Episode', self::EPISODE_ROWS, self::EPISODE_NOTE),
            self::category('air_date', 'Air Date', self::AIR_DATE_ROWS),
            self::category('episode_title', 'Episode Title', self::EPISODE_TITLE_ROWS),
            self::category('quality', 'Quality', self::SERIES_QUALITY_ROWS),
            self::category('media_info', 'Media Info', self::mediaInfoRows(false), self::MEDIA_INFO_NOTE),
            self::category('other', 'Other', self::SERIES_OTHER_ROWS, self::CUSTOM_FORMAT_NOTE),
            self::category('original', 'Original', self::SERIES_ORIGINAL_ROWS, self::ORIGINAL_NOTE),
        ];
    }

    /**
     * @return list<BuilderCategory>
     */
    private static function movieCategories(): array
    {
        return [
            self::category('movie', 'Movie', self::MOVIE_ROWS, self::TITLE_NOTE),
            self::category('movie_id', 'Movie ID', self::MOVIE_ID_ROWS),
            self::category('quality', 'Quality', self::MOVIE_QUALITY_ROWS),
            self::category('media_info', 'Media Info', self::mediaInfoRows(true), self::MEDIA_INFO_NOTE),
            self::category('release_group', 'Release Group', self::MOVIE_RELEASE_GROUP_ROWS),
            self::category('edition', 'Edition', self::MOVIE_EDITION_ROWS),
            self::category('custom_formats', 'Custom Formats', self::MOVIE_CUSTOM_FORMAT_ROWS, self::CUSTOM_FORMAT_NOTE),
            self::category('original', 'Original', self::MOVIE_ORIGINAL_ROWS, self::ORIGINAL_NOTE),
        ];
    }

    /**
     * @return list<BuilderCategory>
     */
    private static function musicCategories(): array
    {
        return [
            self::category('artist', 'Artist', self::ARTIST_ROWS),
            self::category('album', 'Album', self::ALBUM_ROWS),
            self::category('release_date', 'Release Date', self::RELEASE_DATE_ROWS),
            self::category('medium', 'Medium', self::MEDIUM_ROWS),
            self::category('track', 'Track', self::TRACK_ROWS),
            self::category('track_title', 'Track Title', self::TRACK_TITLE_ROWS),
        ];
    }

    /**
     * Fills each row's `unfillable` flag and the reason its sample is blank from `ENTRIES`.
     *
     * @param list<CatalogRow> $rows
     * @return BuilderCategory
     */
    private static function category(string $key, string $label, array $rows, string $note = ''): array
    {
        $built = [];
        foreach ($rows as $row) {
            $unfillable = self::byKey()[$row['key']]['unfillable'] ?? false;
            $blank = $row['blank'] ?? '';
            if ($blank === '') {
                $blank = $unfillable ? 'not stored by Tabularr' : 'blank for this file';
            }
            $built[] = [
                'insert' => $row['insert'],
                'key' => $row['key'],
                'sample' => $row['sample'],
                'required' => $row['required'] ?? false,
                'unfillable' => $unfillable,
                'blank' => $blank,
                'modifiers' => $row['modifiers'] ?? ['wrap'],
            ];
        }

        return ['key' => $key, 'label' => $label, 'note' => $note, 'rows' => $built];
    }

    /**
     * @return list<CatalogRow>
     */
    private static function mediaInfoRows(bool $movie): array
    {
        $rows = self::MEDIA_INFO_ROWS;
        if ($movie) {
            $rows[] = ['insert' => 'MediaInfo 3D', 'key' => 'mediainfo3d', 'sample' => '3D'];
        }

        return $rows;
    }

    private const string TITLE_NOTE = 'Clean drops punctuation. The moves a leading article to the end.';

    private const string EPISODE_NOTE = 'A series file with no episode number is skipped. A file of several episodes in a row takes a range such as E01-E03, which needs an E or x right before {episode}.';

    private const string MEDIA_INFO_NOTE = 'AudioLanguages leaves out English when it is the only language. AudioLanguagesAll keeps it.';

    private const string CUSTOM_FORMAT_NOTE = 'Custom Format prints one named format.';

    private const string ORIGINAL_NOTE = 'Scene names are not stored, so these are always blank.';

    /** @var list<string> */
    private const array TEXT_MODIFIERS = ['wrap', 'truncate'];

    /** @var list<CatalogRow> */
    private const array SERIES_ROWS = [
        ['insert' => 'Series Title', 'key' => 'seriestitle', 'sample' => "The Series Title's!", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series CleanTitle', 'key' => 'seriescleantitle', 'sample' => "The Series Title's!", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series TitleYear', 'key' => 'seriestitleyear', 'sample' => "The Series Title's! (2010)", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series CleanTitleYear', 'key' => 'seriescleantitleyear', 'sample' => "The Series Title's! 2010", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series TitleWithoutYear', 'key' => 'seriestitlewithoutyear', 'sample' => "The Series Title's!", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series CleanTitleWithoutYear', 'key' => 'seriescleantitlewithoutyear', 'sample' => "The Series Title's!", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series TitleThe', 'key' => 'seriestitlethe', 'sample' => "Series Title's!, The", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series CleanTitleThe', 'key' => 'seriescleantitlethe', 'sample' => "Series Title's!, The", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series TitleTheYear', 'key' => 'seriestitletheyear', 'sample' => "Series Title's!, The (2010)", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series CleanTitleTheYear', 'key' => 'seriescleantitletheyear', 'sample' => "Series Title's!, The 2010", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series TitleTheWithoutYear', 'key' => 'seriestitlethewithoutyear', 'sample' => "Series Title's!, The", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series CleanTitleTheWithoutYear', 'key' => 'seriescleantitlethewithoutyear', 'sample' => "Series Title's!, The", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Series TitleFirstCharacter', 'key' => 'seriestitlefirstcharacter', 'sample' => 'S'],
        ['insert' => 'Series Year', 'key' => 'seriesyear', 'sample' => '2010'],
    ];

    /** @var list<CatalogRow> */
    private const array SERIES_ID_ROWS = [
        ['insert' => 'ImdbId', 'key' => 'imdbid', 'sample' => 'tt12345', 'modifiers' => ['wrap', 'imdb']],
        ['insert' => 'TvdbId', 'key' => 'tvdbid', 'sample' => '12345', 'modifiers' => ['wrap', 'tvdb']],
        ['insert' => 'TmdbId', 'key' => 'tmdbid', 'sample' => '11223', 'modifiers' => ['wrap', 'tmdb']],
        ['insert' => 'TvMazeId', 'key' => 'tvmazeid', 'sample' => '54321'],
    ];

    /** @var list<CatalogRow> */
    private const array SEASON_ROWS = [
        ['insert' => 'season:0', 'key' => 'season', 'sample' => '1', 'required' => true],
        ['insert' => 'season:00', 'key' => 'season', 'sample' => '01', 'required' => true],
    ];

    /** @var list<CatalogRow> */
    private const array EPISODE_ROWS = [
        ['insert' => 'episode:0', 'key' => 'episode', 'sample' => '1', 'required' => true],
        ['insert' => 'episode:00', 'key' => 'episode', 'sample' => '01', 'required' => true],
        ['insert' => 'absolute:000', 'key' => 'absolute', 'sample' => '001'],
    ];

    /** @var list<CatalogRow> */
    private const array AIR_DATE_ROWS = [
        ['insert' => 'Air-Date', 'key' => 'airdate', 'sample' => '2016-03-20'],
        ['insert' => 'Air Date', 'key' => 'airdate', 'sample' => '2016 03 20'],
    ];

    /** @var list<CatalogRow> */
    private const array EPISODE_TITLE_ROWS = [
        ['insert' => 'Episode Title', 'key' => 'episodetitle', 'sample' => "Episode's Title", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Episode CleanTitle', 'key' => 'episodecleantitle', 'sample' => 'Episodes Title', 'modifiers' => self::TEXT_MODIFIERS],
    ];

    /** @var list<CatalogRow> */
    private const array SERIES_QUALITY_ROWS = [
        ['insert' => 'Quality Full', 'key' => 'qualityfull', 'sample' => 'WEBDL-1080p Proper'],
        ['insert' => 'Quality Title', 'key' => 'qualitytitle', 'sample' => 'WEBDL-1080p'],
    ];

    /** @var list<CatalogRow> */
    private const array MEDIA_INFO_ROWS = [
        ['insert' => 'MediaInfo Simple', 'key' => 'mediainfosimple', 'sample' => 'x264 DTS'],
        ['insert' => 'MediaInfo Full', 'key' => 'mediainfofull', 'sample' => 'x264 DTS [EN+DE]'],
        ['insert' => 'MediaInfo AudioCodec', 'key' => 'mediainfoaudiocodec', 'sample' => 'DTS'],
        ['insert' => 'MediaInfo AudioChannels', 'key' => 'mediainfoaudiochannels', 'sample' => '5.1'],
        ['insert' => 'MediaInfo AudioLanguages', 'key' => 'mediainfoaudiolanguages', 'sample' => '[EN+DE]', 'blank' => 'blank, English only'],
        ['insert' => 'MediaInfo AudioLanguagesAll', 'key' => 'mediainfoaudiolanguagesall', 'sample' => '[EN]'],
        ['insert' => 'MediaInfo SubtitleLanguages', 'key' => 'mediainfosubtitlelanguages', 'sample' => '[DE]'],
        ['insert' => 'MediaInfo VideoCodec', 'key' => 'mediainfovideocodec', 'sample' => 'x264'],
        ['insert' => 'MediaInfo VideoBitDepth', 'key' => 'mediainfovideobitdepth', 'sample' => '10'],
        ['insert' => 'MediaInfo VideoDynamicRange', 'key' => 'mediainfovideodynamicrange', 'sample' => 'HDR'],
        ['insert' => 'MediaInfo VideoDynamicRangeType', 'key' => 'mediainfovideodynamicrangetype', 'sample' => 'DV HDR10'],
    ];

    /** @var list<CatalogRow> */
    private const array SERIES_OTHER_ROWS = [
        ['insert' => 'Release Group', 'key' => 'releasegroup', 'sample' => 'Rls Grp', 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Custom Formats', 'key' => 'customformats', 'sample' => 'iNTERNAL'],
        ['insert' => 'Custom Format:FormatName', 'key' => 'customformat', 'sample' => 'AMZN', 'modifiers' => ['wrap', 'name']],
    ];

    /** @var list<CatalogRow> */
    private const array SERIES_ORIGINAL_ROWS = [
        ['insert' => 'Original Title', 'key' => 'originaltitle', 'sample' => "The.Series.Title's!.S01E01.WEBDL.1080p.x264-EVOLVE"],
        ['insert' => 'Original Filename', 'key' => 'originalfilename', 'sample' => "the.series.title's!.s01e01.webdl.1080p.x264-EVOLVE"],
    ];

    /** @var list<CatalogRow> */
    private const array MOVIE_ROWS = [
        ['insert' => 'Movie Title', 'key' => 'movietitle', 'sample' => "Movie's Title", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Movie CleanTitle', 'key' => 'moviecleantitle', 'sample' => 'Movies Title', 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Movie TitleThe', 'key' => 'movietitlethe', 'sample' => "Movie's Title, The", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Movie CleanTitleThe', 'key' => 'moviecleantitlethe', 'sample' => 'Movies Title, The', 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Movie OriginalTitle', 'key' => 'movieoriginaltitle', 'sample' => 'Τίτλος ταινίας', 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Movie CleanOriginalTitle', 'key' => 'moviecleanoriginaltitle', 'sample' => 'Τίτλος ταινίας', 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Movie TitleFirstCharacter', 'key' => 'movietitlefirstcharacter', 'sample' => 'M'],
        ['insert' => 'Movie Collection', 'key' => 'moviecollection', 'sample' => "The Movie's Collection", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Movie CollectionThe', 'key' => 'moviecollectionthe', 'sample' => "Movie's Collection, The", 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Movie CleanCollectionThe', 'key' => 'moviecleancollectionthe', 'sample' => 'Movies Collection, The', 'modifiers' => self::TEXT_MODIFIERS],
        ['insert' => 'Movie Certification', 'key' => 'moviecertification', 'sample' => 'R'],
        ['insert' => 'Release Year', 'key' => 'releaseyear', 'sample' => '2009'],
    ];

    /** @var list<CatalogRow> */
    private const array MOVIE_ID_ROWS = [
        ['insert' => 'ImdbId', 'key' => 'imdbid', 'sample' => 'tt12345', 'modifiers' => ['wrap', 'imdb']],
        ['insert' => 'TmdbId', 'key' => 'tmdbid', 'sample' => '123456', 'modifiers' => ['wrap', 'tmdb']],
    ];

    /** @var list<CatalogRow> */
    private const array MOVIE_QUALITY_ROWS = [
        ['insert' => 'Quality Full', 'key' => 'qualityfull', 'sample' => 'HDTV-720p Proper'],
        ['insert' => 'Quality Title', 'key' => 'qualitytitle', 'sample' => 'HDTV-720p'],
    ];

    /** @var list<CatalogRow> */
    private const array MOVIE_RELEASE_GROUP_ROWS = [
        ['insert' => 'Release Group', 'key' => 'releasegroup', 'sample' => 'Rls Grp', 'modifiers' => self::TEXT_MODIFIERS],
    ];

    /** @var list<CatalogRow> */
    private const array MOVIE_EDITION_ROWS = [
        ['insert' => 'Edition Tags', 'key' => 'editiontags', 'sample' => 'IMAX', 'modifiers' => ['wrap', 'truncate', 'edition']],
    ];

    /** @var list<CatalogRow> */
    private const array MOVIE_CUSTOM_FORMAT_ROWS = [
        ['insert' => 'Custom Formats', 'key' => 'customformats', 'sample' => 'Surround Sound x264'],
        ['insert' => 'Custom Format:FormatName', 'key' => 'customformat', 'sample' => 'AMZN', 'modifiers' => ['wrap', 'name']],
    ];

    /** @var list<CatalogRow> */
    private const array MOVIE_ORIGINAL_ROWS = [
        ['insert' => 'Original Title', 'key' => 'originaltitle', 'sample' => 'Movie.Title.HDTV.x264-EVOLVE'],
        ['insert' => 'Original Filename', 'key' => 'originalfilename', 'sample' => 'movie title hdtv.x264-Evolve'],
    ];

    /** @var list<CatalogRow> */
    private const array ARTIST_ROWS = [
        ['insert' => 'Artist Name', 'key' => 'artistname', 'sample' => 'Artist Name', 'modifiers' => self::TEXT_MODIFIERS],
    ];

    /** @var list<CatalogRow> */
    private const array ALBUM_ROWS = [
        ['insert' => 'Album Title', 'key' => 'albumtitle', 'sample' => 'Album Title', 'modifiers' => self::TEXT_MODIFIERS],
    ];

    /** @var list<CatalogRow> */
    private const array RELEASE_DATE_ROWS = [
        ['insert' => 'Release Year', 'key' => 'releaseyear', 'sample' => '2016'],
    ];

    /** @var list<CatalogRow> */
    private const array MEDIUM_ROWS = [
        ['insert' => 'medium:0', 'key' => 'medium', 'sample' => '1'],
        ['insert' => 'medium:00', 'key' => 'medium', 'sample' => '01'],
    ];

    /** @var list<CatalogRow> */
    private const array TRACK_ROWS = [
        ['insert' => 'track:0', 'key' => 'track', 'sample' => '1'],
        ['insert' => 'track:00', 'key' => 'track', 'sample' => '01'],
    ];

    /** @var list<CatalogRow> */
    private const array TRACK_TITLE_ROWS = [
        ['insert' => 'Track Title', 'key' => 'tracktitle', 'sample' => 'Track Title', 'modifiers' => self::TEXT_MODIFIERS],
    ];

    /**
     * @var list<TokenRow>
     */
    private const array ENTRIES = [
        ['token' => 'Series Title', 'key' => 'seriestitle', 'column' => 'title.title', 'format' => 'Raw title.', 'unfillable' => false],
        ['token' => 'Series CleanTitle', 'key' => 'seriescleantitle', 'column' => 'title.title', 'format' => 'Sonarr CleanTitle.', 'unfillable' => false],
        ['token' => 'Series TitleYear', 'key' => 'seriestitleyear', 'column' => 'title.title, title.release_year', 'format' => 'Title (Year).', 'unfillable' => false],
        ['token' => 'Series CleanTitleYear', 'key' => 'seriescleantitleyear', 'column' => 'title.title, title.release_year', 'format' => 'CleanTitle and the year, without parentheses.', 'unfillable' => false],
        ['token' => 'Series TitleWithoutYear', 'key' => 'seriestitlewithoutyear', 'column' => 'title.title', 'format' => 'Trailing (Year) stripped.', 'unfillable' => false],
        ['token' => 'Series CleanTitleWithoutYear', 'key' => 'seriescleantitlewithoutyear', 'column' => 'title.title', 'format' => 'CleanTitle without year.', 'unfillable' => false],
        ['token' => 'Series TitleThe', 'key' => 'seriestitlethe', 'column' => 'title.title', 'format' => 'The X becomes X, The.', 'unfillable' => false],
        ['token' => 'Series CleanTitleThe', 'key' => 'seriescleantitlethe', 'column' => 'title.title', 'format' => 'CleanTitle plus The.', 'unfillable' => false],
        ['token' => 'Series TitleTheYear', 'key' => 'seriestitletheyear', 'column' => 'title.title, title.release_year', 'format' => 'TitleThe (Year).', 'unfillable' => false],
        ['token' => 'Series CleanTitleTheYear', 'key' => 'seriescleantitletheyear', 'column' => 'title.title, title.release_year', 'format' => 'CleanTitleThe and the year, without parentheses.', 'unfillable' => false],
        ['token' => 'Series TitleTheWithoutYear', 'key' => 'seriestitlethewithoutyear', 'column' => 'title.title', 'format' => 'TitleThe without year.', 'unfillable' => false],
        ['token' => 'Series CleanTitleTheWithoutYear', 'key' => 'seriescleantitlethewithoutyear', 'column' => 'title.title', 'format' => 'CleanTitleThe without year.', 'unfillable' => false],
        ['token' => 'Series TitleFirstCharacter', 'key' => 'seriestitlefirstcharacter', 'column' => 'title.title', 'format' => 'First alphanumeric.', 'unfillable' => false],
        ['token' => 'Series Year', 'key' => 'seriesyear', 'column' => 'title.release_year', 'format' => 'Four-digit year.', 'unfillable' => false],
        ['token' => 'Season', 'key' => 'season', 'column' => 'volume.number', 'format' => 'Padding via :00.', 'unfillable' => false],
        ['token' => 'Episode', 'key' => 'episode', 'column' => 'entry.number', 'format' => 'Padding via :00.', 'unfillable' => false],
        ['token' => 'Absolute', 'key' => 'absolute', 'column' => 'entry.absolute_number', 'format' => 'Padding via :000.', 'unfillable' => false],
        ['token' => 'Air Date', 'key' => 'airdate', 'column' => 'entry.release_date', 'format' => 'Spaces, separator rewrites.', 'unfillable' => false],
        ['token' => 'Episode Title', 'key' => 'episodetitle', 'column' => 'entry.name', 'format' => 'Raw episode name.', 'unfillable' => false],
        ['token' => 'Episode CleanTitle', 'key' => 'episodecleantitle', 'column' => 'entry.name', 'format' => 'Sonarr CleanTitle.', 'unfillable' => false],
        ['token' => 'Original Title', 'key' => 'originaltitle', 'column' => '', 'format' => 'Empty. Scene name is not stored.', 'unfillable' => true],
        ['token' => 'Original Filename', 'key' => 'originalfilename', 'column' => '', 'format' => 'Empty. Scene filename is not stored.', 'unfillable' => true],
        ['token' => 'Release Group', 'key' => 'releasegroup', 'column' => 'mediamanager_file.release_group, release.release_group', 'format' => 'Media manager, then release.', 'unfillable' => false],
        ['token' => 'Release Hash', 'key' => 'releasehash', 'column' => '', 'format' => 'Empty.', 'unfillable' => true],
        ['token' => 'Quality Full', 'key' => 'qualityfull', 'column' => 'mediamanager_file.quality_name, release.quality_name', 'format' => 'Title plus Proper.', 'unfillable' => false],
        ['token' => 'Quality Title', 'key' => 'qualitytitle', 'column' => 'mediamanager_file.quality_name, release.quality_name', 'format' => 'WEBDL-1080p.', 'unfillable' => false],
        ['token' => 'Quality Proper', 'key' => 'qualityproper', 'column' => 'release.proper, release.version', 'format' => 'Proper or v2.', 'unfillable' => false],
        ['token' => 'Quality Real', 'key' => 'qualityreal', 'column' => '', 'format' => 'Empty. REAL is not stored.', 'unfillable' => true],
        ['token' => 'MediaInfo Video', 'key' => 'mediainfovideo', 'column' => 'video.format', 'format' => 'x264 not AVC.', 'unfillable' => false],
        ['token' => 'MediaInfo VideoCodec', 'key' => 'mediainfovideocodec', 'column' => 'video.format', 'format' => 'Same as MediaInfo Video.', 'unfillable' => false],
        ['token' => 'MediaInfo VideoBitDepth', 'key' => 'mediainfovideobitdepth', 'column' => 'video.bit_depth', 'format' => '8 when missing.', 'unfillable' => false],
        ['token' => 'MediaInfo Audio', 'key' => 'mediainfoaudio', 'column' => 'audio.format', 'format' => 'EAC3 not E-AC-3.', 'unfillable' => false],
        ['token' => 'MediaInfo AudioCodec', 'key' => 'mediainfoaudiocodec', 'column' => 'audio.format', 'format' => 'Same as MediaInfo Audio.', 'unfillable' => false],
        ['token' => 'MediaInfo AudioChannels', 'key' => 'mediainfoaudiochannels', 'column' => 'audio.channels', 'format' => '5.1 from channel count.', 'unfillable' => false],
        ['token' => 'MediaInfo AudioLanguages', 'key' => 'mediainfoaudiolanguages', 'column' => 'audio.language_normalized', 'format' => 'ISO codes, skip English-only.', 'unfillable' => false],
        ['token' => 'MediaInfo AudioLanguagesAll', 'key' => 'mediainfoaudiolanguagesall', 'column' => 'audio.language_normalized', 'format' => 'ISO codes, keep English.', 'unfillable' => false],
        ['token' => 'MediaInfo SubtitleLanguages', 'key' => 'mediainfosubtitlelanguages', 'column' => 'text.language_normalized', 'format' => 'ISO codes over every text stream.', 'unfillable' => false],
        ['token' => 'MediaInfo SubtitleLanguagesAll', 'key' => 'mediainfosubtitlelanguagesall', 'column' => 'text.language_normalized', 'format' => 'Same as SubtitleLanguages.', 'unfillable' => false],
        ['token' => 'MediaInfo Simple', 'key' => 'mediainfosimple', 'column' => 'video.format, audio.format', 'format' => 'Video codec then audio codec.', 'unfillable' => false],
        ['token' => 'MediaInfo Full', 'key' => 'mediainfofull', 'column' => 'video.format, audio.format, languages', 'format' => 'Codecs plus language tags.', 'unfillable' => false],
        ['token' => 'MediaInfo VideoDynamicRange', 'key' => 'mediainfovideodynamicrange', 'column' => 'video.hdr_format', 'format' => 'HDR or empty.', 'unfillable' => false],
        ['token' => 'MediaInfo VideoDynamicRangeType', 'key' => 'mediainfovideodynamicrangetype', 'column' => 'video.hdr_format', 'format' => 'DV HDR10Plus and kin.', 'unfillable' => false],
        ['token' => 'MediaInfo 3D', 'key' => 'mediainfo3d', 'column' => '', 'format' => 'Empty. Multi-view is not stored.', 'unfillable' => true],
        ['token' => 'Custom Formats', 'key' => 'customformats', 'column' => 'mediamanager_file.custom_formats', 'format' => 'Included names, sorted by name.', 'unfillable' => false],
        ['token' => 'Custom Format', 'key' => 'customformat', 'column' => 'mediamanager_file.custom_formats', 'format' => '{Custom Format:Name} one name.', 'unfillable' => false],
        ['token' => 'Preferred Words', 'key' => 'preferredwords', 'column' => '', 'format' => 'Empty. Sonarr v3 leftover.', 'unfillable' => true],
        ['token' => 'ImdbId', 'key' => 'imdbid', 'column' => 'title.imdb_id, mediamanager_title.imdb_id', 'format' => 'tt ID.', 'unfillable' => false],
        ['token' => 'TvdbId', 'key' => 'tvdbid', 'column' => 'title.tvdb_id, mediamanager_title.tvdb_id', 'format' => 'Integer ID.', 'unfillable' => false],
        ['token' => 'TmdbId', 'key' => 'tmdbid', 'column' => 'title.tmdb_id, mediamanager_title.tmdb_id', 'format' => 'Integer ID.', 'unfillable' => false],
        ['token' => 'TvMazeId', 'key' => 'tvmazeid', 'column' => 'title.tvmaze_id, mediamanager_title.tvmaze_id', 'format' => 'Integer ID.', 'unfillable' => false],
        ['token' => 'Movie Title', 'key' => 'movietitle', 'column' => 'title.title', 'format' => 'Raw title.', 'unfillable' => false],
        ['token' => 'Movie CleanTitle', 'key' => 'moviecleantitle', 'column' => 'title.title', 'format' => 'Sonarr CleanTitle.', 'unfillable' => false],
        ['token' => 'Movie TitleThe', 'key' => 'movietitlethe', 'column' => 'title.title', 'format' => 'The X becomes X, The.', 'unfillable' => false],
        ['token' => 'Movie CleanTitleThe', 'key' => 'moviecleantitlethe', 'column' => 'title.title', 'format' => 'CleanTitle plus The.', 'unfillable' => false],
        ['token' => 'Movie TitleFirstCharacter', 'key' => 'movietitlefirstcharacter', 'column' => 'title.title', 'format' => 'First alphanumeric.', 'unfillable' => false],
        ['token' => 'Movie OriginalTitle', 'key' => 'movieoriginaltitle', 'column' => 'mediamanager_title.original_title', 'format' => NameMark::OPEN . 'Original title' . NameMark::CLOSE . ' when stored.', 'unfillable' => false],
        ['token' => 'Movie CleanOriginalTitle', 'key' => 'moviecleanoriginaltitle', 'column' => 'mediamanager_title.original_title', 'format' => 'CleanTitle of original title.', 'unfillable' => false],
        ['token' => 'Movie Certification', 'key' => 'moviecertification', 'column' => 'title.certification, mediamanager_title.certification', 'format' => 'Rating string.', 'unfillable' => false],
        ['token' => 'Movie Collection', 'key' => 'moviecollection', 'column' => 'title.collection', 'format' => 'Collection name.', 'unfillable' => false],
        ['token' => 'Movie CollectionThe', 'key' => 'moviecollectionthe', 'column' => 'title.collection', 'format' => 'The X becomes X, The.', 'unfillable' => false],
        ['token' => 'Movie CleanCollectionThe', 'key' => 'moviecleancollectionthe', 'column' => 'title.collection', 'format' => 'CleanTitle plus The.', 'unfillable' => false],
        ['token' => 'Release Year', 'key' => 'releaseyear', 'column' => 'title.release_year', 'format' => 'Four-digit year.', 'unfillable' => false],
        ['token' => 'Edition Tags', 'key' => 'editiontags', 'column' => 'mediamanager_file.edition, release.edition', 'format' => 'Title case edition.', 'unfillable' => false],
        ['token' => 'Artist Name', 'key' => 'artistname', 'column' => 'title.artist', 'format' => 'Raw artist name.', 'unfillable' => false],
        ['token' => 'Album Title', 'key' => 'albumtitle', 'column' => 'title.title', 'format' => 'Raw album title.', 'unfillable' => false],
        ['token' => 'Medium', 'key' => 'medium', 'column' => 'volume.number', 'format' => 'Padding via :00.', 'unfillable' => false],
        ['token' => 'Track', 'key' => 'track', 'column' => 'entry.number', 'format' => 'Padding via :00.', 'unfillable' => false],
        ['token' => 'Track Title', 'key' => 'tracktitle', 'column' => 'entry.name', 'format' => 'Raw track name.', 'unfillable' => false],
    ];
}

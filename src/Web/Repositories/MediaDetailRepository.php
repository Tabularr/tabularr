<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeColumn;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleNormalizer;
use App\Library\Identity\MediaItemKind;
use App\Library\Statistics\LibraryAddedDates;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Fields\MediaFieldColumns;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\MetadataProvider\Support\ShownTitleIdentity;

/**
 * Reads one file, title or path by its id or path: the detail panel's file and title
 * payloads, the title lookups and whether a path holds a live file.
 *
 * @phpstan-type MediaFileRow = array{
 *     id: int,
 *     cast_count?: int,
 *     filename: string,
 *     file_path: string,
 *     file_extension: string,
 *     file_size: int,
 *     file_mtime: int,
 *     container: string,
 *     video_codec: string,
 *     resolution: string,
 *     duration: float,
 *     created_at: string,
 *     added_at?: int|null,
 *     title: string,
 *     basepath: string,
 *     group_label: string,
 *     media_type: string, kind?: string|null,
 *     title_path?: string, title_slug?: string, release_year?: string|null,
 *     status?: string, tvdb_id?: string|null, tmdb_id?: string|null,
 *     imdb_id?: string, tvmaze_id?: string|null, servarr_title_id?: int|null, lidarr_album_id?: string|null, studio?: string|null, media_title_id?: int|null, connection_id?: int,
 *     plex_remote_id?: string|null, plex_connection_id?: int|null,
 *     servarr_artwork_flags?: int|null, plex_artwork_flags?: int|null,
 *     artist?: string|null, release_kind?: string|null,
 *     musicbrainz_artist_id?: string|null, musicbrainz_release_group_id?: string|null,
 *     musicbrainz_release_id?: string|null, musicbrainz_recording_id?: string|null,
 *     musicbrainz_work_id?: string|null,
 *     music_album?: string|null, music_album_performer?: string|null, music_track_title?: string|null,
 *     music_track_position?: int|null, music_track_total?: int|null, music_disc_position?: int|null,
 *     music_label?: string|null, music_genre?: string|null, album_disc_count?: int|null,
 *     library_name?: string|null, title_certification?: string|null, metadata_sources_json?: string|null
 * }
 * @phpstan-type TitleRow = array{
 *     id: int, title: string, title_path: string, file_count: int, season_count: int, episode_count: int,
 *     release_year: string|null, status: string,
 *     tvdb_id: string|null, tmdb_id: string|null, imdb_id: string,
 *     tvmaze_id?: string|null,
 *     title_slug: string, duration: float|null,
 *     original_language: string, servarr_title_id: int|null, cast_count?: int,
 *     mediamanager_tags: string, lidarr_album_id?: string|null, studio?: string|null, media_type: string, plex_remote_id?: string|null,
 *     plex_connection_id?: int|null, servarr_artwork_flags?: int|null, plex_artwork_flags?: int|null,
 *     artist?: string|null, release_kind?: string|null,
 *     musicbrainz_artist_id?: string|null, musicbrainz_release_group_id?: string|null,
 *     musicbrainz_release_id?: string|null, album_disc_count?: int|null,
 *     library_name?: string|null, library_id?: int|null, title_certification?: string|null,
 *     metadata_sources_json?: string|null
 * }
 */
class MediaDetailRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                     $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $sqliteRunnerFactory,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<array<mixed>> */

    public function fetchTitleById(int $titleId): Result
    {
        if ($titleId < 1) {
            return Result::invalidArgumentFailure('title_id must be > 0.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $startedAt = $this->monotonicClock->now();
        $mediaServers = self::mediaServerTitleBlocks('mt.id');

        /* sql-identifier: the media-server blocks are built by mediaServerTitleBlocks() from the service enum, and the shown ids by shownIds() from code literals */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT
                mt.id,
                COALESCE(mt.title, '') AS title,
                mt.title_path,
                " . ShownTitleIdentity::titleYearSql() . " AS release_year,
                mtd.status,
                " . self::shownIds() . ",
                mt.imdb_id,
                mt.tvmaze_id,
                mmt.slug AS title_slug,
                mtd.duration,
                mtd.original_language,
                mt.kind,
                (SELECT COUNT(*) FROM media_title_people mtp WHERE mtp.media_title_id = mt.id AND mtp.role_kind = 'actor' AND " . ConnectionInUseSql::creditCounts('mtp') . ") AS cast_count,
                mt.artist,
                mtd.release_kind,
                mt.musicbrainz_artist_id,
                mt.musicbrainz_release_group_id,
                mt.musicbrainz_release_id,
                mmt.remote_id AS servarr_title_id,
                mmt.musicbrainz_release_group_id AS lidarr_album_id,
                mmt.studio,
                mmt.tags_json AS mediamanager_tags,
                mmt.connection_id,
                mmt.artwork_flags AS servarr_artwork_flags,
                sc.name AS media_manager_connection_name,
                " . ConnectionInUseSql::predicate('mmt.connection_id') . " AS media_manager_connection_in_use,
                sc.type AS media_manager_type,
                mmt.title AS mediamanager_title,
                mmt.title_sort AS media_manager_sort_title,
                mmt.original_title AS media_manager_original_title,
                mmt.id AS media_manager_row_id,
                (SELECT json_group_array(json_object('kind', n.kind, 'language', n.language, 'name', n.name))
                   FROM (SELECT kind, language, name FROM media_title_names
                          WHERE media_title_id = mmt.media_title_id AND connection_id = mmt.connection_id
                          ORDER BY id) n) AS media_manager_names,
                mmt.episode_order_name AS media_manager_episode_order_name,
                mmt.tvdb_id AS media_manager_tvdb_id,
                mmt.tmdb_id AS media_manager_tmdb_id,
                mmt.metadata_language AS media_manager_metadata_language,
                mmt.status AS media_manager_status,
                mmt.year AS media_manager_year,
                mmt.release_date AS media_manager_release_date,
                mmt.home_release_date AS media_manager_home_release_date,
                mmt.collection AS media_manager_collection,
                mmt.duration AS media_manager_duration,
                mmt.certification AS media_manager_certification,
                mmt.genres_json AS media_manager_genres,
                (SELECT value FROM shared_strings WHERE id = mtd.summary_id) AS title_summary,
                (SELECT value FROM shared_strings WHERE id = mmt.summary_id) AS media_manager_summary,
                mmt.monitored AS media_manager_monitored,
                mmt.quality_profile AS media_manager_quality_profile,
                mmt.rating_imdb AS media_manager_rating_imdb,
                mmt.rating_tmdb AS media_manager_rating_tmdb,
                mmt.rating_metacritic AS media_manager_rating_metacritic,
                mmt.rating_rt_critic AS media_manager_rating_rt_critic,
                mmt.rating_community AS media_manager_rating_community,
                mmt.remote_added_at AS media_manager_added_at,
                mmt.remote_updated_at AS media_manager_updated_at,
                {$mediaServers['select']},
                (SELECT COUNT(DISTINCT mm.part_position)
                    FROM mediainfo_music_tags mm
                    INNER JOIN media_files mft ON mft.id = mm.media_file_id AND mft.deleted_at IS NULL
                    INNER JOIN media_items mit ON mit.id = mft.media_item_id
                    WHERE mit.media_title_id = mt.id
                      AND mm.part_position IS NOT NULL AND mm.part_position > 0
                ) AS album_disc_count,
                mtd.certification AS title_certification,
                mtd.metadata_sources_json,
                (SELECT lib.name FROM media_items mil
                    INNER JOIN media_files mfl ON mfl.media_item_id = mil.id AND mfl.deleted_at IS NULL
                    INNER JOIN libraries lib ON lib.id = mfl.library_id
                    WHERE mil.media_title_id = mt.id
                    LIMIT 1) AS library_name,
                COUNT(DISTINCT mf.id) AS file_count,
                COUNT(DISTINCT CASE WHEN mf.id IS NOT NULL THEN mv.id END) AS season_count,
                COUNT(DISTINCT CASE WHEN mf.id IS NOT NULL THEN me.id END) AS episode_count,
                'unknown' AS media_type
            FROM media_titles mt
            LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
            LEFT JOIN mediamanager_titles mmt ON mmt.id = " . self::shownManagerTitleIdSql() . "
            LEFT JOIN connections sc ON sc.id = mmt.connection_id
            {$mediaServers['joins']}
            LEFT JOIN media_items mi ON mi.media_title_id = mt.id
            LEFT JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
            LEFT JOIN media_entry_items mei ON mei.media_item_id = mi.id
            LEFT JOIN media_entries me ON me.id = mei.media_entry_id
            LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id
            WHERE mt.id = :title_id
            GROUP BY mt.id",
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'fetchTitleById',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = $fetchResult->getValue();
        if ($rows === []) {
            return Result::fileNotFoundFailure('No media title with id=' . $titleId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var TitleRow $row */
        $row = $rows[0];

        $this->logger->debug(sprintf(
            'Title detail query completed in %.2fms for title_id=%d.',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            $titleId,
        ), LogCategory::forClass(self::class));

        return Result::successWithArray([
            'id'                => (int) ($row['id'] ?? 0),
            'title'             => (string) ($row['title'] ?? '-'),
            'title_path'        => (string) ($row['title_path'] ?? ''),
            'folder_path'       => (string) ($row['title_path'] ?? ''),
            'file_path'         => '',
            'file_count'        => (int) ($row['file_count'] ?? 0),
            'season_count'      => (int) ($row['season_count'] ?? 0),
            'episode_count'     => (int) ($row['episode_count'] ?? 0),
            'release_year'      => $row['release_year'] !== null ? (string) $row['release_year'] : '',
            'status'            => (string) ($row['status'] ?? ''),
            'tvdb_id'           => $row['tvdb_id'] !== null ? (string) $row['tvdb_id'] : '',
            'tmdb_id'           => $row['tmdb_id'] !== null ? (string) $row['tmdb_id'] : '',
            'imdb_id'           => (string) ($row['imdb_id'] ?? ''),
            'tvmaze_id'         => (string) ($row['tvmaze_id'] ?? ''),
            'title_slug'        => (string) ($row['title_slug'] ?? ''),
            'duration'           => $row['duration'] !== null ? (float) $row['duration'] : null,
            'original_language' => (string) ($row['original_language'] ?? ''),
            'kind'              => (string) ($row['kind'] ?? ''),
            'cast_count'        => RowCast::int($row['cast_count'] ?? null),
            'servarr_title_id'  => $row['servarr_title_id'] !== null ? (int) $row['servarr_title_id'] : null,
            'lidarr_album_id'   => (string) ($row['lidarr_album_id'] ?? ''),
            'mediamanager_tags'      => (string) ($row['mediamanager_tags'] ?? ''),
            'studio'            => (string) ($row['studio'] ?? ''),
            'connection_id'     => isset($row['connection_id']) ? RowCast::int($row['connection_id']) : null,
            'plex_rating_key'   => RowCast::nullableInt($row['plex_remote_id'] ?? null),
            'plex_connection_id' => isset($row['plex_connection_id']) ? RowCast::int($row['plex_connection_id']) : null,
            'servarr_artwork_flags' => isset($row['servarr_artwork_flags']) ? RowCast::int($row['servarr_artwork_flags']) : null,
            'plex_artwork_flags' => isset($row['plex_artwork_flags']) ? RowCast::int($row['plex_artwork_flags']) : null,
            // A placeholder. The media type is a fact about the library configuration
            // covering title_path rather than about any row this query read, so
            // MediaTableService resolves it one layer up through MediaRowEnricher, which
            // is the one owner of the path-to-media_type mapping in the web layer.
            'media_type'        => (string) ($row['media_type'] ?? 'unknown'),
            'artist'            => (string) ($row['artist'] ?? ''),
            'release_kind'      => (string) ($row['release_kind'] ?? ''),
            'disc_total'        => isset($row['album_disc_count']) ? (int) $row['album_disc_count'] : 0,
            'musicbrainz_ids'   => [
                'artist'        => (string) ($row['musicbrainz_artist_id'] ?? ''),
                'release_group' => (string) ($row['musicbrainz_release_group_id'] ?? ''),
                'release'       => (string) ($row['musicbrainz_release_id'] ?? ''),
            ],
            'media_manager_details'   => self::mediaManagerDetailsFromRow($row),
            'summary'           => RowCast::string($row['title_summary'] ?? null),
            'library_name'      => RowCast::string($row['library_name'] ?? null),
            'certification'     => RowCast::string($row['title_certification'] ?? null),
            'metadata_sources_json' => RowCast::string($row['metadata_sources_json'] ?? null),
        ] + self::mediaServerDetailKeys($row), 'Title detail query complete for id=' . $titleId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The name and current folder of a title, which a title place in the Media Table resolves
     * to on every request, and the label of its crumb in the path bar. An empty array means no
     * title has the id, or it has no folder.
     *
     * The crumb names the title, and names its folder instead when another title of the same kind
     * and year has the same name, because two copies of one series, such as a dub kept beside the
     * original, read the same in the path bar otherwise, while a movie and an album of one name, or
     * two movies of one name from two years, read apart. An album's crumb follows its artist's, so
     * only another album of the same artist makes it name its folder. {@see sharesName()} and
     * {@see albumSharesName()} answer that through an index, because the table asks on every fetch.
     *
     * @return Result<array{id: int, name: string, path: string, crumb: string}|array{}>
     */
    public function fetchTitlePlace(int $titleId): Result
    {
        if ($titleId < 1) {
            return Result::successWithArray([], 'No title ID to look up.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            /* sql-identifier: the shown year is a literal ShownTitleIdentity builds from the provider catalog */
            "SELECT mt.id, COALESCE(NULLIF(mt.title, ''), mt.artist, '') AS name, mt.title, mt.artist, mt.title_path, mt.kind,
                    " . ShownTitleIdentity::titleYearSql('mt') . " AS shown_year
               FROM media_titles mt
              WHERE mt.id = :id",
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'fetchTitlePlace',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage());
        }

        $row = $fetchResult->getValue();
        $path = is_array($row) ? RowCast::string($row['title_path'] ?? null) : '';
        if (!is_array($row) || $path === '') {
            return Result::successWithArray([], 'No title place for id=' . $titleId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $name = RowCast::string($row['name'] ?? null);
        $kind = RowCast::nullableString($row['kind'] ?? null);
        $year = RowCast::nullableInt($row['shown_year'] ?? null);
        $album = MediaKind::fromTitleKind($kind) === MediaKind::Music && RowCast::string($row['title'] ?? null) !== '';
        $shares = match (true) {
            $name === '' => Result::successWithBool(false),
            $album       => $this->albumSharesName($titleId, $name, RowCast::string($row['artist'] ?? null), $kind, $year),
            default      => $this->sharesName($titleId, $name, $kind, $year),
        };
        if ($shares->isFailure()) {
            return $shares;
        }

        return Result::successWithArray([
            'id'    => RowCast::int($row['id'] ?? null),
            'name'  => $name,
            'path'  => $path,
            'crumb' => $shares->getValue() === true ? PathNormalizer::baseName($path) : $name,
        ], 'Title place loaded for id=' . $titleId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a title other than `$titleId` of kind `$kind` and year `$year` has the name `$name`,
     * its title or, with no title, its artist, compared without letter case or accents, as the top
     * search compares the names of its rows. The year is the one a person sees, which
     * {@see ShownTitleIdentity} reads, and two titles with no kind or no year count as alike in
     * that, because nothing tells them apart. A title of that name and kind is found through the
     * index of the titles' search names, which are the keys {@see TitleNormalizer} makes of the
     * names, and one named by its artist through the index of the artists, so the check never reads
     * every title and reads the year only of the few titles of that name.
     *
     * @return Result<bool>
     */
    private function sharesName(int $titleId, string $name, ?string $kind, ?int $year): Result
    {
        $found = $this->sqliteStatementRunner->fetchOne(
            /* sql-identifier: the shown year is a literal ShownTitleIdentity builds from the provider catalog */
            "SELECT EXISTS (
                        SELECT 1 FROM media_titles other
                         WHERE other.title_normalized = :normalized AND other.kind IS :kind
                           AND COALESCE(other.title, '') <> '' AND other.id <> :id
                           AND " . ShownTitleIdentity::titleYearSql('other') . " IS :year
                    ) OR EXISTS (
                        SELECT 1 FROM media_titles other
                         WHERE other.artist = :name COLLATE NOCASE AND other.kind IS :kind
                           AND COALESCE(other.title, '') = '' AND other.id <> :id
                           AND " . ShownTitleIdentity::titleYearSql('other') . " IS :year
                    ) AS shares_name",
            [
                ':normalized' => [TitleNormalizer::normalize($name), SQLITE3_TEXT],
                ':name'       => [$name, SQLITE3_TEXT],
                ':kind'       => [$kind, $kind === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':year'       => [$year, $year === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':id'         => [$titleId, SQLITE3_INTEGER],
            ],
            'sharesName',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return Result::databaseFailure($found->getMessage());
        }
        $row = $found->getValue();

        return Result::successWithBool(is_array($row) && RowCast::bool($row['shares_name'] ?? null));
    }

    /**
     * The title's TheTVDB and TMDB ids as the detail panel shows and links them, aliased
     * `tvdb_id` and `tmdb_id`, with `mt` the title. See {@see MetadataProviderWinningRow::shownIdSql()}.
     */
    private static function shownIds(): string
    {
        return MetadataProviderWinningRow::shownIdSql(ExternalIdScheme::Tvdb, 'mt.id', 'mt.tvdb_id') . ' AS tvdb_id, '
            . MetadataProviderWinningRow::shownIdSql(ExternalIdScheme::Tmdb, 'mt.id', 'mt.tmdb_id') . ' AS tmdb_id';
    }

    /**
     * Whether an album other than `$titleId` of kind `$kind` and year `$year` has the name `$name`
     * and the artist `$artist`, each compared without letter case or accents, as {@see sharesName()}
     * compares the names of titles. The albums of that name are found through the index of the
     * titles' search names, and only their artists are compared here, because the artist the path
     * bar shows before the album already tells apart two albums of one name by two artists.
     *
     * @return Result<bool>
     */
    private function albumSharesName(int $titleId, string $name, string $artist, ?string $kind, ?int $year): Result
    {
        $found = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: the shown year is a literal ShownTitleIdentity builds from the provider catalog */
            "SELECT other.artist FROM media_titles other
              WHERE other.title_normalized = :normalized AND other.kind IS :kind
                AND COALESCE(other.title, '') <> '' AND other.id <> :id
                AND " . ShownTitleIdentity::titleYearSql('other') . ' IS :year',
            [
                ':normalized' => [TitleNormalizer::normalize($name), SQLITE3_TEXT],
                ':kind'       => [$kind, $kind === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':year'       => [$year, $year === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':id'         => [$titleId, SQLITE3_INTEGER],
            ],
            'albumSharesName',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return Result::databaseFailure($found->getMessage());
        }
        $key = TitleNormalizer::normalize($artist);

        return Result::successWithBool(array_any(
            $found->getValue(),
            static fn(array $row): bool => TitleNormalizer::normalize(RowCast::string($row['artist'] ?? null)) === $key,
        ));
    }

    /**
     * The row of each metadata provider for one title, in the catalog's type order, with the
     * connection's name, the title's kind and the media manager's TheTVDB and TMDB ids. Each is the
     * row of the lowest connection of its type that is on, which the merge reads, so the Sources tab
     * and the overview of a provider show what the title shows. A provider whose every connection is
     * off still shows its lowest row here.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function fetchMetadataProviderDetails(int $titleId): Result
    {
        if ($titleId < 1) {
            return Result::successWithArray([], 'No title ID to look up.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: the winning row subquery and connectionIsOn() are literals MediaManagerWinningRow and MetadataProviderWinningRow build from their own constants */
            'SELECT p.*, (SELECT value FROM shared_strings WHERE id = p.summary_id) AS summary,
                    c.name AS connection_name, ' . MetadataProviderWinningRow::connectionIsOn('p.connection_id') . ' AS connection_in_use, mt.kind AS title_kind,
                    st.tvdb_id AS manager_tvdb_id, st.tmdb_id AS manager_tmdb_id
               FROM metadataprovider_titles p
               JOIN media_titles mt ON mt.id = p.media_title_id
               LEFT JOIN connections c ON c.id = p.connection_id
               LEFT JOIN mediamanager_titles st ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . '
              WHERE p.media_title_id = :id
              ORDER BY ' . MetadataProviderWinningRow::connectionIsOn('p.connection_id') . ' DESC, p.connection_id, p.id',
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'fetchMetadataProviderDetails',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $winners = [];
        foreach ($fetchResult->getValue() as $row) {
            $winners[RowCast::string($row['service'] ?? null)] ??= $row;
        }
        $details = [];
        foreach (MetadataProviderColumnGroups::types() as $type) {
            if (isset($winners[$type])) {
                $details[] = $winners[$type];
            }
        }

        return Result::successWithArray($details, 'Metadata provider details loaded for id=' . $titleId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The Details of one `metadataprovider_titles` row, which the detail panel shows under its
     * provider: each field the provider type fills mapped to its items, in the order and with the
     * text a table cell of the field shows, because both read
     * {@see MetadataProviderDetailFields::selectSql()}. A field the row holds nothing in is left
     * out, so a connection that keeps Standard gives an empty map.
     *
     * @return Result<array<string, list<string>>>
     */
    public function fetchMetadataProviderDetailItems(int $providerTitleId, string $type): Result
    {
        $fields = MetadataProviderDetailFields::panelFields($type);
        if ($providerTitleId < 1 || $fields === []) {
            return Result::successWithArray([], 'No provider row to read the Details of.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $selects = [];
        foreach (array_values($fields) as $index => $field) {
            $selects[] = MetadataProviderDetailFields::selectSql($field, 'p', 'f' . $index);
        }
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: each select is a literal MetadataProviderDetailFields builds from its own constants */
            'SELECT ' . implode(', ', $selects) . ' FROM metadataprovider_titles p WHERE p.id = :id',
            [':id' => [$providerTitleId, SQLITE3_INTEGER]],
            'fetchMetadataProviderDetailItems',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $row = $fetchResult->getValue()[0] ?? [];
        $items = [];
        foreach (array_values($fields) as $index => $field) {
            $text = RowCast::string($row['f' . $index] ?? null);
            if ($text !== '') {
                $items[$field] = explode(MetadataProviderDetailFields::SEPARATOR, $text);
            }
        }

        return Result::successWithArray($items, 'Provider Details loaded for row ' . $providerTitleId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Looks up a media_title by its title_path.  The caller should resolve
     * the path via TitlePathResolver::getTitlePath() first to handle title_depth
     * correctly (e.g. clicking a "Season 01" breadcrumb resolves to the
     * show-level title).
     *
     * @return Result<array<mixed>>
     */
    public function fetchTitleByPath(string $path): Result
    {
        $normalizedPath = PathNormalizer::normalize($path);
        if ($normalizedPath === '') {
            return Result::successWithArray([], 'Empty title path lookup.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $startedAt = $this->monotonicClock->now();

        /* sql-identifier: the winning subquery uses a static title correlation, and the shown ids are built by shownIds() from code literals */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT
                mt.id,
                COALESCE(mt.title, '') AS title,
                mt.title_path,
                " . ShownTitleIdentity::titleYearSql() . " AS release_year,
                mtd.status,
                " . self::shownIds() . ",
                mt.imdb_id,
                mmt.slug AS title_slug,
                mtd.duration,
                mtd.original_language,
                mmt.remote_id AS servarr_title_id,
                mmt.musicbrainz_release_group_id AS lidarr_album_id,
                mmt.studio,
                mmt.tags_json AS mediamanager_tags,
                mmt.connection_id,
                mmt.artwork_flags AS servarr_artwork_flags,
                mt.kind,
                COUNT(DISTINCT mf.id) AS file_count,
                COUNT(DISTINCT CASE WHEN mf.id IS NOT NULL THEN mv.id END) AS season_count,
                COUNT(DISTINCT CASE WHEN mf.id IS NOT NULL THEN me.id END) AS episode_count,
                'unknown' AS media_type
            FROM media_titles mt
            LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
            LEFT JOIN mediamanager_titles mmt ON mmt.id = " . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . "
            LEFT JOIN media_items mi ON mi.media_title_id = mt.id
            LEFT JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
            LEFT JOIN media_entry_items mei ON mei.media_item_id = mi.id
            LEFT JOIN media_entries me ON me.id = mei.media_entry_id
            LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id
            WHERE mt.title_path = :title_path
            GROUP BY mt.id
            ORDER BY mt.id DESC",
            [':title_path' => [$normalizedPath, SQLITE3_TEXT]],
            'fetchTitleByPath',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $items = [];
        foreach ($fetchResult->getValue() as $row) {
            /** @var TitleRow $row */
            $items[] = [
                'id'                => (int) ($row['id'] ?? 0),
                'title'             => (string) ($row['title'] ?? '-'),
                'title_path'        => (string) ($row['title_path'] ?? ''),
                'folder_path'       => (string) ($row['title_path'] ?? ''),
                'file_path'         => '',
                'file_count'        => (int) ($row['file_count'] ?? 0),
                'season_count'      => (int) ($row['season_count'] ?? 0),
                'episode_count'     => (int) ($row['episode_count'] ?? 0),
                'kind'              => (string) ($row['kind'] ?? ''),
                'release_year'      => $row['release_year'] !== null ? (string) $row['release_year'] : '',
                'status'            => (string) ($row['status'] ?? ''),
                'tvdb_id'           => $row['tvdb_id'] !== null ? (string) $row['tvdb_id'] : '',
                'tmdb_id'           => $row['tmdb_id'] !== null ? (string) $row['tmdb_id'] : '',
                'imdb_id'           => (string) ($row['imdb_id'] ?? ''),
                'title_slug'        => (string) ($row['title_slug'] ?? ''),
                'duration'           => $row['duration'] !== null ? (float) $row['duration'] : null,
                'original_language' => (string) ($row['original_language'] ?? ''),
                'servarr_title_id'  => $row['servarr_title_id'] !== null ? (int) $row['servarr_title_id'] : null,
                'lidarr_album_id'   => (string) ($row['lidarr_album_id'] ?? ''),
                'mediamanager_tags'      => (string) ($row['mediamanager_tags'] ?? ''),
                'studio'            => (string) ($row['studio'] ?? ''),
                'connection_id'     => isset($row['connection_id']) ? RowCast::int($row['connection_id']) : null,
                'servarr_artwork_flags' => isset($row['servarr_artwork_flags']) ? RowCast::int($row['servarr_artwork_flags']) : null,
                // A placeholder. MediaTableService resolves it from the library config.
                'media_type'        => (string) ($row['media_type'] ?? 'unknown'),
            ];
        }

        $this->logger->debug(sprintf(
            'Title-by-path query completed in %.2fms (path=%s rows=%s).',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            LogText::path($normalizedPath),
            CountFormatter::format(count($items)),
        ), LogCategory::forClass(self::class));

        return Result::successWithArray($items, 'Title(s) loaded by path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<mixed>> */

    public function pathExistsInDatabase(string $path): Result
    {
        $normalizedPath = PathNormalizer::normalize($path);
        if ($normalizedPath === '') {
            return Result::successWithArray(['exists' => false], 'Empty path existence lookup.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Two short-circuiting probes rather than one join filtered by four ORs. The join
        // form uses an index for none of them, because LIKE is invisible to the BINARY path
        // b-trees, so it walks all 137k live rows and resolves both joins for each, at
        // about 45 ms on every folder-page load. Each probe drives from a path-index seek and
        // stops at the first row, at 0.01 ms, and the second usually never runs.
        //
        // Both halves keep the `deleted_at IS NULL` requirement the join form imposed.
        // `path_exists = false` is what makes the detail panel auto-queue a scoped scan, in
        // detail-panel.js, so a folder whose rows are all soft-deleted keeps reading as
        // absent. Otherwise a folder refilled on disk outside the app would never be
        // rescanned. That is why the title probe joins down to a live file rather than
        // asking media_titles alone, even though a title row is durable identity that
        // outlives its files. See docs/MEDIA_IDENTITY.md.
        //
        // They are two statements rather than two EXISTS in one, because
        // SqlPlaceholderAllocator guarantees unique names only within a single fragment and
        // composing two independently allocated scopes into one statement would collide on
        // `:v1`.
        $fileHit = $this->pathScopeHasRow(
            $normalizedPath,
            PathScopeColumn::FilePath,
            'SELECT 1 AS hit FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' WHERE deleted_at IS NULL AND (%s)',
        );
        if ($fileHit->isFailure()) {
            return Result::databaseFailure($fileHit->getMessage());
        }

        $exists = $fileHit->getValue() === true;
        if (!$exists) {
            // A live file whose own path is elsewhere still makes its title's path exist,
            // which is the case the join form was reaching for.
            $titleHit = $this->pathScopeHasRow(
                $normalizedPath,
                PathScopeColumn::TitlePath,
                'SELECT 1 AS hit FROM media_titles mt' . PathScopeCondition::TITLE_SCOPE_INDEX_HINT
                . ' JOIN media_items mi ON mi.media_title_id = mt.id'
                . ' JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL'
                . ' WHERE (%s)',
            );
            if ($titleHit->isFailure()) {
                return Result::databaseFailure($titleHit->getMessage());
            }
            $exists = $titleHit->getValue() === true;
        }

        return Result::successWithArray(['exists' => $exists], 'Path existence checked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether any row matches "$path or anything under it" on the given column.
     *
     * `$sqlTemplate` takes one `%s`, the scope predicate. It carries no LIMIT, because
     * fetchOne() appends its own.
     *
     * @return Result<bool>
     */
    private function pathScopeHasRow(string $path, PathScopeColumn $column, string $sqlTemplate): Result
    {
        $scope = PathScopeCondition::chunks([$path], [], $column)[0] ?? null;
        if ($scope === null) {
            return Result::successWithBool(false, 'Empty path scope.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /* sql-identifier: the template is a literal at each call site and the scope is a SqlFragment */
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            sprintf($sqlTemplate, $scope->sql),
            $scope->bindings,
            'pathScopeHasRow',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage());
        }

        return Result::successWithBool(
            $fetchResult->getValue() !== null,
            'Path scope probed.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<mixed>> */

    public function fetchDetailByMediaFileId(int $mediaFileId): Result
    {
        $startedAt = $this->monotonicClock->now();
        $mediaServers = self::mediaServerTitleBlocks('mt.id');

        /* sql-identifier: the media-server blocks are built by mediaServerTitleBlocks() from the service enum, the added date is a LibraryAddedDates constant, and the shown ids are built by shownIds() from code literals */
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            "SELECT
                mf.id,
                mf.filename,
                mf.file_path,
                mf.file_extension,
                mf.file_size,
                mf.file_mtime,
                mf.created_at,
                " . LibraryAddedDates::FILE_SQL . " AS added_at,
                COALESCE(mg.format, '-') AS container,
                COALESCE(mv.codec_id, mv.format, '-') AS video_codec,
                CASE
                    WHEN mv.width IS NOT NULL AND mv.height IS NOT NULL THEN printf('%dx%d', mv.width, mv.height)
                    ELSE '-'
                END AS resolution,
                COALESCE(mg.duration, 0) AS duration,
                CASE
                    WHEN mt.title IS NOT NULL AND mt.title <> '' THEN mt.title
                    WHEN mf.filename IS NOT NULL AND mf.filename <> '' THEN mf.filename
                    ELSE '-'
                END AS title,
                mmt.remote_id AS servarr_title_id,
                mmt.musicbrainz_release_group_id AS lidarr_album_id,
                mmt.studio,
                mt.id AS media_title_id,
                mt.kind,
                (SELECT COUNT(*) FROM media_title_people mtp WHERE mtp.media_title_id = mt.id AND mtp.role_kind = 'actor' AND " . ConnectionInUseSql::creditCounts('mtp') . ") AS cast_count,
                " . self::shownIds() . ",
                mt.imdb_id,
                mt.tvmaze_id,
                mt.title_path,
                mmt.slug AS title_slug,
                " . ShownTitleIdentity::titleYearSql() . " AS release_year,
                mtd.status,
                mmt.connection_id,
                mmt.artwork_flags AS servarr_artwork_flags,
                mmt.tags_json AS mediamanager_tags,
                sc.name AS media_manager_connection_name,
                " . ConnectionInUseSql::predicate('mmt.connection_id') . " AS media_manager_connection_in_use,
                sc.type AS media_manager_type,
                mmt.title AS mediamanager_title,
                mmt.title_sort AS media_manager_sort_title,
                mmt.original_title AS media_manager_original_title,
                mmt.id AS media_manager_row_id,
                (SELECT json_group_array(json_object('kind', n.kind, 'language', n.language, 'name', n.name))
                   FROM (SELECT kind, language, name FROM media_title_names
                          WHERE media_title_id = mmt.media_title_id AND connection_id = mmt.connection_id
                          ORDER BY id) n) AS media_manager_names,
                mmt.episode_order_name AS media_manager_episode_order_name,
                mmt.tvdb_id AS media_manager_tvdb_id,
                mmt.tmdb_id AS media_manager_tmdb_id,
                mmt.metadata_language AS media_manager_metadata_language,
                mmt.status AS media_manager_status,
                mmt.year AS media_manager_year,
                mmt.release_date AS media_manager_release_date,
                mmt.home_release_date AS media_manager_home_release_date,
                mmt.collection AS media_manager_collection,
                mmt.duration AS media_manager_duration,
                mmt.certification AS media_manager_certification,
                mmt.genres_json AS media_manager_genres,
                (SELECT value FROM shared_strings WHERE id = mtd.summary_id) AS title_summary,
                (SELECT value FROM shared_strings WHERE id = mmt.summary_id) AS media_manager_summary,
                mmt.monitored AS media_manager_monitored,
                mmt.quality_profile AS media_manager_quality_profile,
                mmt.rating_imdb AS media_manager_rating_imdb,
                mmt.rating_tmdb AS media_manager_rating_tmdb,
                mmt.rating_metacritic AS media_manager_rating_metacritic,
                mmt.rating_rt_critic AS media_manager_rating_rt_critic,
                mmt.rating_community AS media_manager_rating_community,
                mmt.remote_added_at AS media_manager_added_at,
                mmt.remote_updated_at AS media_manager_updated_at,
                mt.artist,
                mtd.release_kind,
                mt.musicbrainz_artist_id,
                mt.musicbrainz_release_group_id,
                mt.musicbrainz_release_id,
                mm.album AS music_album,
                mm.album_performer AS music_album_performer,
                mm.track_title AS music_track_title,
                mm.track_position AS music_track_position,
                mm.track_position_total AS music_track_total,
                mm.part_position AS music_disc_position,
                (SELECT COUNT(DISTINCT mm2.part_position)
                    FROM mediainfo_music_tags mm2
                    INNER JOIN media_files mf2 ON mf2.id = mm2.media_file_id AND mf2.deleted_at IS NULL
                    INNER JOIN media_items mi2 ON mi2.id = mf2.media_item_id
                    WHERE mi2.media_title_id = mt.id
                      AND mm2.part_position IS NOT NULL AND mm2.part_position > 0
                ) AS album_disc_count,
                mm.label AS music_label,
                mm.genre AS music_genre,
                mm.musicbrainz_recording_id,
                mm.musicbrainz_work_id,
                mtd.certification AS title_certification,
                mtd.metadata_sources_json,
                lib.name AS library_name,
                mf.library_id,
                {$mediaServers['select']},
                CASE WHEN EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id) THEN 'episode' WHEN mi.id IS NOT NULL THEN 'unknown' ELSE 'other' END AS media_type
            FROM media_files mf
            LEFT JOIN media_items mi ON mi.id = mf.media_item_id
            LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
            LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
            LEFT JOIN mediamanager_titles mmt ON mmt.id = " . self::shownManagerTitleIdSql() . "
            LEFT JOIN connections sc ON sc.id = mmt.connection_id
            {$mediaServers['joins']}
            LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
            LEFT JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id
            LEFT JOIN libraries lib ON lib.id = mf.library_id
            LEFT JOIN mediainfo_video_tracks mv ON mv.id = (
                SELECT mv2.id
                FROM mediainfo_video_tracks mv2
                WHERE mv2.media_file_id = mf.id
                ORDER BY mv2.id
                LIMIT 1
            )
            WHERE mf.id = :media_file_id",
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'fetchDetailByMediaFileId',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::fileNotFoundFailure('Media file not found for id=' . $mediaFileId, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var MediaFileRow $row */

        $entriesResult = $this->fetchFileEntries($mediaFileId);
        if ($entriesResult->isFailure()) {
            return $entriesResult;
        }
        $entries = $entriesResult->getValue();

        $seriesCounts = ['season_count' => 0, 'episode_count' => 0];
        if (MediaKind::fromTitleKind(RowCast::string($row['kind'] ?? null)) === MediaKind::Series && isset($row['media_title_id'])) {
            $countsResult = $this->fetchSeriesCounts((int) $row['media_title_id']);
            if ($countsResult->isFailure()) {
                return $countsResult;
            }
            $seriesCounts = $countsResult->getValue();
        }

        $this->logger->debug(sprintf(
            'Detail query completed in %.2fms for media_file_id=%d.',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            $mediaFileId,
        ), LogCategory::forClass(self::class));

        return Result::successWithArray([
            ...$seriesCounts,
            'id'               => (int) ($row['id'] ?? 0),
            'title'            => (string) ($row['title'] ?? '-'),
            'filename'         => (string) ($row['filename'] ?? '-'),
            'file_path'        => (string) ($row['file_path'] ?? '-'),
            'folder_path'      => dirname((string) ($row['file_path'] ?? '')),
            'file_extension'   => (string) ($row['file_extension'] ?? '-'),
            'file_size'        => (int) ($row['file_size'] ?? 0),
            'file_mtime'       => (int) ($row['file_mtime'] ?? 0),
            'created_at'       => (string) ($row['created_at'] ?? '-'),
            'added_at'         => isset($row['added_at']) ? (int) $row['added_at'] : null,
            'container'        => (string) ($row['container'] ?? '-'),
            'video_codec'      => (string) ($row['video_codec'] ?? '-'),
            'resolution'       => (string) ($row['resolution'] ?? '-'),
            'duration'         => (float) ($row['duration'] ?? 0),
            'servarr_title_id' => isset($row['servarr_title_id']) ? (int) $row['servarr_title_id'] : null,
            'lidarr_album_id'  => isset($row['lidarr_album_id']) ? (string) $row['lidarr_album_id'] : '',
            'media_title_id'   => isset($row['media_title_id']) ? (int) $row['media_title_id'] : null,
            'cast_count'        => RowCast::int($row['cast_count'] ?? null),
            'tvdb_id'          => (string) ($row['tvdb_id'] ?? ''),
            'tmdb_id'          => (string) ($row['tmdb_id'] ?? ''),
            'imdb_id'          => (string) ($row['imdb_id'] ?? ''),
            'tvmaze_id'        => (string) ($row['tvmaze_id'] ?? ''),
            'title_path'       => (string) ($row['title_path'] ?? ''),
            'title_slug'       => (string) ($row['title_slug'] ?? ''),
            'release_year'     => (string) ($row['release_year'] ?? ''),
            'status'           => (string) ($row['status'] ?? ''),
            'media_type'       => (string) ($row['media_type'] ?? ''),
            'kind'             => (string) ($row['kind'] ?? ''),
            'connection_id'    => isset($row['connection_id']) ? (int) $row['connection_id'] : null,
            'plex_rating_key'  => RowCast::nullableInt($row['plex_remote_id'] ?? null),
            'plex_connection_id' => isset($row['plex_connection_id']) ? (int) $row['plex_connection_id'] : null,
            'servarr_artwork_flags' => isset($row['servarr_artwork_flags']) ? (int) $row['servarr_artwork_flags'] : null,
            'plex_artwork_flags' => isset($row['plex_artwork_flags']) ? (int) $row['plex_artwork_flags'] : null,
            'studio'           => (string) ($row['studio'] ?? ''),
            'artist'           => (string) ($row['artist'] ?? ''),
            'release_kind'     => (string) ($row['release_kind'] ?? ''),
            'album'            => (string) ($row['music_album'] ?? ''),
            'album_performer'  => (string) ($row['music_album_performer'] ?? ''),
            'track_title'      => (string) ($row['music_track_title'] ?? ''),
            'track_position'   => isset($row['music_track_position']) ? (int) $row['music_track_position'] : null,
            'track_total'      => isset($row['music_track_total']) ? (int) $row['music_track_total'] : null,
            'disc_position'    => isset($row['music_disc_position']) ? (int) $row['music_disc_position'] : null,
            'disc_total'       => isset($row['album_disc_count']) ? (int) $row['album_disc_count'] : 0,
            'music_label'      => (string) ($row['music_label'] ?? ''),
            'music_genre'      => (string) ($row['music_genre'] ?? ''),
            'musicbrainz_ids'  => [
                'artist'        => (string) ($row['musicbrainz_artist_id'] ?? ''),
                'release_group' => (string) ($row['musicbrainz_release_group_id'] ?? ''),
                'release'       => (string) ($row['musicbrainz_release_id'] ?? ''),
                'recording'     => (string) ($row['musicbrainz_recording_id'] ?? ''),
                'work'          => (string) ($row['musicbrainz_work_id'] ?? ''),
            ],
            'media_manager_details'  => self::mediaManagerDetailsFromRow($row),
            'library_name'     => RowCast::string($row['library_name'] ?? null),
            'library_id'       => RowCast::int($row['library_id'] ?? 0),
            'certification'    => RowCast::string($row['title_certification'] ?? null),
            'metadata_sources_json' => RowCast::string($row['metadata_sources_json'] ?? null),
            'summary'          => RowCast::string($row['title_summary'] ?? null),
            'entries'          => $entries,
        ] + self::mediaServerDetailKeys($row), 'Detail query complete for id=' . $mediaFileId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The episodes or tracks a file holds, in their order in the file, so a double episode
     * holds two. Each carries its group and member numbers, its name and air date, and its
     * summary, which the band writes the code from and the sheet's Overview shows. The summary is
     * the merged one, or the first a source has until a merge has filled it. `server_ids` holds the ids each media server
     * sends for the episode, by service, from the row the media table shows.
     *
     * @return Result<list<array{volume: int|null, number: int|null, name: string, release_date: string, duration: float|null, summary: string, server_ids: array<string, array{tvdb_id: int|null, tmdb_id: int|null, imdb_id: string}>}>>
     */
    private function fetchFileEntries(int $mediaFileId): Result
    {
        $idColumns = '';
        $idJoins = '';
        foreach (MediaServerService::cases() as $service) {
            $alias = MediaServerColumnGroups::alias($service, 'entry');
            foreach (['tvdb_id', 'tmdb_id', 'imdb_id'] as $column) {
                $idColumns .= ', ' . $alias . '.' . $column . ' AS ' . $service->value . '_' . $column;
            }
            $idJoins .= ' LEFT JOIN mediaserver_entries ' . $alias . ' ON ' . $alias . '.id = '
                . MediaServerWinningRow::subRowWinningIdSubquery('mediaserver_entries', 'p.media_entry_id = me.id' . MediaServerWinningRow::servicePredicate('p', $service));
        }
        $result = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: the columns and joins are literals built from the service catalog */
            "SELECT mv.number AS volume_number,
                    me.number AS entry_number,
                    COALESCE(me.name, '') AS entry_name,
                    COALESCE(me.release_date, '') AS release_date,
                    me.duration,
                    COALESCE(
                        (SELECT s.value FROM shared_strings s WHERE s.id = me.summary_id),
                        (SELECT s.value FROM mediamanager_entries mme JOIN shared_strings s ON s.id = mme.summary_id
                          WHERE mme.media_entry_id = me.id AND " . ConnectionInUseSql::predicate('mme.connection_id') . "
                          ORDER BY mme.id LIMIT 1),
                        (SELECT s.value FROM mediaserver_entries mse JOIN shared_strings s ON s.id = mse.summary_id
                          WHERE mse.media_entry_id = me.id AND " . ConnectionInUseSql::predicate('mse.connection_id') . "
                          ORDER BY mse.id LIMIT 1),
                        ''
                    ) AS summary {$idColumns}
             FROM media_files mf
             INNER JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
             INNER JOIN media_entries me ON me.id = mei.media_entry_id
             LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id
             {$idJoins}
             WHERE mf.id = :media_file_id
             ORDER BY mei.position, me.number",
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'fetchFileEntries',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $entries = [];
        foreach ($result->getValue() as $row) {
            $serverIds = [];
            foreach (MediaServerService::cases() as $service) {
                $serverIds[$service->value] = [
                    'tvdb_id' => RowCast::nullableInt($row[$service->value . '_tvdb_id'] ?? null),
                    'tmdb_id' => RowCast::nullableInt($row[$service->value . '_tmdb_id'] ?? null),
                    'imdb_id' => RowCast::string($row[$service->value . '_imdb_id'] ?? null),
                ];
            }
            $entries[] = [
                'volume' => RowCast::nullableInt($row['volume_number'] ?? null),
                'number' => RowCast::nullableInt($row['entry_number'] ?? null),
                'name' => RowCast::string($row['entry_name'] ?? null),
                'release_date' => RowCast::string($row['release_date'] ?? null),
                'duration' => RowCast::nullableFloat($row['duration'] ?? null),
                'summary' => RowCast::string($row['summary'] ?? null),
                'server_ids' => $serverIds,
            ];
        }

        return Result::successWithArray($entries);
    }

    /**
     * Count distinct seasons and episodes with live files for one show.
     *
     * @return Result<array{season_count: int, episode_count: int}>
     */
    private function fetchSeriesCounts(int $titleId): Result
    {
        /* sql-identifier: MediaItemKind::holdsItsEntriesSql() is literal SQL over a literal alias */
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(DISTINCT me.media_volume_id) AS season_count, COUNT(DISTINCT me.id) AS episode_count
             FROM media_entries me
             WHERE me.media_title_id = :title_id
               AND EXISTS (
                   SELECT 1 FROM media_entry_items mei
                   JOIN media_items hi ON hi.id = mei.media_item_id AND ' . MediaItemKind::holdsItsEntriesSql('hi') . '
                   INNER JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
                   WHERE mei.media_entry_id = me.id
               )',
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'fetchSeriesCounts',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }
        $row = $result->getValue();
        return Result::successWithArray([
            'season_count' => RowCast::int($row['season_count'] ?? 0),
            'episode_count' => RowCast::int($row['episode_count'] ?? 0),
        ]);
    }

    /**
     * Build the Servarr payload that the detail panel's connection chip tooltip shows.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function mediaManagerDetailsFromRow(array $row): array
    {
        $monitored = RowCast::nullableInt($row['media_manager_monitored'] ?? null);

        return [
            'id' => RowCast::int($row['media_manager_row_id'] ?? null),
            'connection_name' => RowCast::string($row['media_manager_connection_name'] ?? null),
            // Whether the connection is on and not deleted, which a title without the source counts as.
            'connection_in_use' => RowCast::nullableInt($row['media_manager_connection_in_use'] ?? null) !== 0,
            'type' => strtolower(RowCast::string($row['media_manager_type'] ?? null)),
            'title_id' => RowCast::nullableInt($row['servarr_title_id'] ?? null),
            'title' => RowCast::string($row['mediamanager_title'] ?? null),
            'title_slug' => RowCast::string($row['title_slug'] ?? null),
            'sort_title' => RowCast::string($row['media_manager_sort_title'] ?? null),
            'original_title' => RowCast::string($row['media_manager_original_title'] ?? null),
            'names' => RowCast::string($row['media_manager_names'] ?? null),
            'episode_order_name' => RowCast::string($row['media_manager_episode_order_name'] ?? null),
            'tvdb_id' => RowCast::nullableInt($row['media_manager_tvdb_id'] ?? null),
            'tmdb_id' => RowCast::nullableInt($row['media_manager_tmdb_id'] ?? null),
            'metadata_language' => RowCast::string($row['media_manager_metadata_language'] ?? null),
            'status' => RowCast::string($row['media_manager_status'] ?? null),
            'year' => RowCast::nullableInt($row['media_manager_year'] ?? null),
            'release_date' => RowCast::string($row['media_manager_release_date'] ?? null),
            'home_release_date' => RowCast::string($row['media_manager_home_release_date'] ?? null),
            'collection' => RowCast::string($row['media_manager_collection'] ?? null),
            'duration' => RowCast::nullableFloat($row['media_manager_duration'] ?? null),
            'certification' => RowCast::string($row['media_manager_certification'] ?? null),
            'genres' => RowCast::string($row['media_manager_genres'] ?? null),
            'tags' => RowCast::string($row['mediamanager_tags'] ?? null),
            'summary' => RowCast::string($row['media_manager_summary'] ?? null),
            'monitored' => $monitored === null ? null : $monitored === 1,
            'quality_profile' => RowCast::string($row['media_manager_quality_profile'] ?? null),
            'rating_imdb' => RowCast::nullableFloat($row['media_manager_rating_imdb'] ?? null),
            'rating_tmdb' => RowCast::nullableFloat($row['media_manager_rating_tmdb'] ?? null),
            'rating_metacritic' => RowCast::nullableInt($row['media_manager_rating_metacritic'] ?? null),
            'rating_rt_critic' => RowCast::nullableInt($row['media_manager_rating_rt_critic'] ?? null),
            'rating_community' => RowCast::nullableFloat($row['media_manager_rating_community'] ?? null),
            'added_at' => RowCast::string($row['media_manager_added_at'] ?? null),
            'updated_at' => RowCast::string($row['media_manager_updated_at'] ?? null),
        ];
    }

    /**
     * The media manager row a title's panel shows: the one the merge reads, from the lowest
     * connection that is on, or else the lowest row of a connection that is off, which the panel
     * still shows and says is not used. `mt` is the title.
     */
    private static function shownManagerTitleIdSql(): string
    {
        return 'COALESCE(' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id')
            . ', ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id', everyConnection: true) . ')';
    }

    /**
     * SELECT list and JOINs for one media server's winning title row, aliased under the
     * service's own `<service>_*` prefix (`plex_title`, `jellyfin_title`, …).
     *
     * The detail panel shows every linked server side by side, so the query carries one of
     * these per {@see MediaServerService} case rather than one Plex-scoped block. They are
     * generated from the alias and winning-row authorities the catalog groups use, so a new
     * service reaches the panel without another copy of 30 column aliases.
     *
     * @return array{select: string, join: string}
     */
    private static function mediaServerTitleSql(MediaServerService $service, string $titleIdExpr): array
    {
        $alias = MediaServerColumnGroups::alias($service, 'title');
        $prefix = $service->value . '_';
        // `library_title` is the only pseudo-column here: every library of the service that
        // holds the title, as the Media Table's Library column lists them, or else the libraries
        // of a connection that is off, as the row falls back. Each other name is
        // a field key, and its column comes from MediaFieldColumns.
        $columns = [
            'remote_id', 'connection_id', 'artwork_flags', 'library_type', 'guid', 'title',
            'title_sort', 'original_title', 'artist_title', 'studio', 'content_rating', 'year',
            'originally_available_at', 'summary', 'tagline', 'rating_critic', 'rating_audience',
            'rating_imdb', 'rating_tmdb', 'rating_rt_critic', 'rating_rt_audience', 'genres',
            'labels', 'collections', 'leaf_count', 'child_count', 'has_trailer', 'episode_order',
            'remote_added_at', 'remote_updated_at',
        ];

        $select = [
            'COALESCE(' . MediaServerWinningRow::titleLibrariesSubquery($titleIdExpr, $service)
                . ', ' . MediaServerWinningRow::titleLibrariesSubquery($titleIdExpr, $service, everyConnection: true) . ') AS ' . $prefix . 'library_title',
            ConnectionInUseSql::predicate($alias . '.connection_id') . ' AS ' . $prefix . 'connection_in_use',
        ];
        foreach ($columns as $column) {
            $select[] = MediaFieldColumns::valueSql('mediaserver_titles', $column, $alias) . ' AS ' . $prefix . $column;
        }

        return [
            'select' => implode(",\n                ", $select),
            // The row the merge reads, or else the row of a connection that is off, which the panel
            // still shows and says is not used.
            'join' => 'LEFT JOIN mediaserver_titles ' . $alias . ' ON ' . $alias . '.id = COALESCE('
                . MediaServerWinningRow::titleWinningIdSubquery($titleIdExpr, $service)
                . ', ' . MediaServerWinningRow::titleWinningIdSubquery($titleIdExpr, $service, everyConnection: true) . ')',
        ];
    }

    /**
     * The combined SELECT fragment and JOIN block covering every media server, ready to
     * splice into a detail query.
     *
     * @return array{select: string, joins: string}
     */
    private static function mediaServerTitleBlocks(string $titleIdExpr): array
    {
        $selects = [];
        $joins = [];
        foreach (MediaServerService::cases() as $service) {
            $sql = self::mediaServerTitleSql($service, $titleIdExpr);
            $selects[] = $sql['select'];
            $joins[] = $sql['join'];
        }

        return [
            'select' => implode(",\n                ", $selects),
            'joins' => implode("\n            ", $joins),
        ];
    }

    /**
     * Build one media server's payload for the detail panel's connection chip tooltip.
     *
     * `remote_id` stays a string: Plex rating keys are integers, but Jellyfin item ids
     * are 32-character hex GUIDs that a numeric cast would flatten to 0.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function mediaServerDetailsFromRow(array $row, MediaServerService $service): array
    {
        $prefix = $service->value . '_';
        $hasTrailer = RowCast::nullableInt($row[$prefix . 'has_trailer'] ?? null);

        return [
            'service' => $service->value,
            'label' => $service->label(),
            'connection_id' => RowCast::nullableInt($row[$prefix . 'connection_id'] ?? null),
            // Whether the connection is on and not deleted, which a title without the server counts as.
            'connection_in_use' => RowCast::nullableInt($row[$prefix . 'connection_in_use'] ?? null) !== 0,
            'remote_id' => RowCast::string($row[$prefix . 'remote_id'] ?? null),
            'artwork_flags' => RowCast::nullableInt($row[$prefix . 'artwork_flags'] ?? null),
            'section_title' => RowCast::string($row[$prefix . 'library_title'] ?? null),
            'section_type' => RowCast::string($row[$prefix . 'library_type'] ?? null),
            'guid' => RowCast::string($row[$prefix . 'guid'] ?? null),
            'title' => RowCast::string($row[$prefix . 'title'] ?? null),
            'title_sort' => RowCast::string($row[$prefix . 'title_sort'] ?? null),
            'original_title' => RowCast::string($row[$prefix . 'original_title'] ?? null),
            'artist_title' => RowCast::string($row[$prefix . 'artist_title'] ?? null),
            'studio' => RowCast::string($row[$prefix . 'studio'] ?? null),
            'content_rating' => RowCast::string($row[$prefix . 'content_rating'] ?? null),
            'year' => RowCast::nullableInt($row[$prefix . 'year'] ?? null),
            'originally_available_at' => RowCast::string($row[$prefix . 'originally_available_at'] ?? null),
            'summary' => RowCast::string($row[$prefix . 'summary'] ?? null),
            'tagline' => RowCast::string($row[$prefix . 'tagline'] ?? null),
            'rating_critic' => RowCast::nullableFloat($row[$prefix . 'rating_critic'] ?? null),
            'rating_audience' => RowCast::nullableFloat($row[$prefix . 'rating_audience'] ?? null),
            'rating_imdb' => RowCast::nullableFloat($row[$prefix . 'rating_imdb'] ?? null),
            'rating_tmdb' => RowCast::nullableFloat($row[$prefix . 'rating_tmdb'] ?? null),
            'rating_rt_critic' => RowCast::nullableInt($row[$prefix . 'rating_rt_critic'] ?? null),
            'rating_rt_audience' => RowCast::nullableInt($row[$prefix . 'rating_rt_audience'] ?? null),
            'genres' => RowCast::string($row[$prefix . 'genres'] ?? null),
            'labels' => RowCast::string($row[$prefix . 'labels'] ?? null),
            'collections' => RowCast::string($row[$prefix . 'collections'] ?? null),
            'leaf_count' => RowCast::nullableInt($row[$prefix . 'leaf_count'] ?? null),
            'child_count' => RowCast::nullableInt($row[$prefix . 'child_count'] ?? null),
            'has_trailer' => $hasTrailer === null ? null : $hasTrailer === 1,
            'episode_order' => RowCast::string($row[$prefix . 'episode_order'] ?? null),
            'added_at' => RowCast::string($row[$prefix . 'remote_added_at'] ?? null),
            'updated_at' => RowCast::string($row[$prefix . 'remote_updated_at'] ?? null),
        ];
    }

    /**
     * `<service>_details` for every media server, keyed the way the detail payload
     * carries them.
     *
     * @param array<string, mixed> $row
     * @return array<string, array<string, mixed>>
     */
    private static function mediaServerDetailKeys(array $row): array
    {
        $details = [];
        foreach (MediaServerService::cases() as $service) {
            $details[$service->value . '_details'] = self::mediaServerDetailsFromRow($row, $service);
        }

        return $details;
    }
}

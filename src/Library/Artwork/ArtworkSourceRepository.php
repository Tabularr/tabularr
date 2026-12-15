<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MetadataProvider\Support\SearchMatchHold;

/**
 * Resolves the per-source artwork coordinates for a canonical `media_title_id`
 * (docs/METADATA_SOURCES.md "The merge rule"): the winning media manager title id and each media
 * server's winning remote id, both scoped to their connection, so the artwork proxy can
 * walk `metadata.source_precedence` without knowing table shapes. The media manager's
 * winning row is the lowest `connection_id`, matching the merge tiebreak, and a media
 * server's is {@see MediaServerWinningRow}'s.
 */
final class ArtworkSourceRepository
{
    /**
     * The file names of an album's cover image in its folder, lowercase, in the order one is chosen
     * over another.
     */
    public const array FOLDER_COVER_NAMES = ['cover.jpg', 'cover.jpeg', 'cover.png', 'folder.jpg', 'folder.jpeg', 'folder.png'];

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $sqliteRunnerFactory, LoggerInterface $logger)
    {
        /** @var SqliteConnection $db */
        $db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The winning media manager row of a title, or null when it has none.
     *
     * @return array{servarr_title_id: int, servarr_artist_id: int|null, connection_id: int, artwork_flags: int|null}|null
     */
    public function resolveServarrSource(int $mediaTitleId): ?array
    {
        return $mediaTitleId < 1 ? null : $this->servarrSourcesOf([$mediaTitleId])[$mediaTitleId] ?? null;
    }

    /**
     * The winning media manager row of each title, which is the row of the lowest connection in use
     * that names a remote id. A title whose winning row names no usable id has no entry, as a title
     * of no media manager has none.
     *
     * @param list<int> $mediaTitleIds
     * @return array<int, array{servarr_title_id: int, servarr_artist_id: int|null, connection_id: int, artwork_flags: int|null}>
     */
    public function servarrSourcesOf(array $mediaTitleIds): array
    {
        $ids = self::titleIds($mediaTitleIds);
        if ($ids === []) {
            return [];
        }
        $in = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias, and the list is bound placeholders */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT media_title_id, remote_id, artist_remote_id, connection_id, artwork_flags FROM mediamanager_titles
              WHERE media_title_id IN (' . $in->sql . ') AND remote_id IS NOT NULL AND ' . ConnectionInUseSql::predicate('connection_id') . '
              ORDER BY media_title_id, connection_id',
            $in->bindings,
            'servarrSourcesOf',
            LogCategory::forClass(self::class),
        );
        $sources = [];
        $seen = [];
        foreach ($fetch->isSuccess() ? $fetch->getValue() : [] as $row) {
            $mediaTitleId = RowCast::int($row['media_title_id'] ?? null);
            if (isset($seen[$mediaTitleId])) {
                continue;
            }
            $seen[$mediaTitleId] = true;
            // The remote ids are TEXT columns read back as the ints the Servarr cover route takes.
            $servarrTitleId = RowCast::int($row['remote_id'] ?? null);
            $servarrArtistId = RowCast::nullableInt($row['artist_remote_id'] ?? null);
            $connectionId = RowCast::int($row['connection_id'] ?? null);
            if ($servarrTitleId < 1 || $connectionId < 1) {
                continue;
            }
            $sources[$mediaTitleId] = [
                'servarr_title_id' => $servarrTitleId,
                'servarr_artist_id' => $servarrArtistId !== null && $servarrArtistId > 0 ? $servarrArtistId : null,
                'connection_id' => $connectionId,
                'artwork_flags' => RowCast::nullableInt($row['artwork_flags'] ?? null),
            ];
        }

        return $sources;
    }

    /**
     * The winning satellite row for one media server, with its remote id as TEXT.
     *
     * The remote id stays TEXT, because a Jellyfin id is 32 hex characters that an int cast
     * turns into 0. Each server's artwork source reads the id in its own shape, as Plex
     * reads its integer rating key. An album's row also names its artist's id, null for any
     * other title. `remote_updated_at` is when the server last changed the item, as of the last
     * sync, which Plex and Emby give.
     *
     * @return array{remote_id: string, artist_remote_id: string|null, connection_id: int, artwork_flags: int|null, remote_updated_at: string|null}|null
     */
    public function resolveMediaServerSource(int $mediaTitleId, MediaServerService $service): ?array
    {
        return $mediaTitleId < 1 ? null : $this->mediaServerSourcesOf([$mediaTitleId])[$mediaTitleId][$service->value] ?? null;
    }

    /**
     * The winning satellite row of each title on each media server, by the server's type, as
     * {@see resolveMediaServerSource()} gives one. A server whose winning row names no usable id
     * has no entry.
     *
     * @param list<int> $mediaTitleIds
     * @return array<int, array<string, array{remote_id: string, artist_remote_id: string|null, connection_id: int, artwork_flags: int|null, remote_updated_at: string|null}>>
     */
    public function mediaServerSourcesOf(array $mediaTitleIds): array
    {
        $ids = self::titleIds($mediaTitleIds);
        if ($ids === []) {
            return [];
        }
        $in = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $services = implode(', ', array_map(static fn(MediaServerService $service): string => $service->sqlLiteral(), MediaServerService::cases()));
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT p.media_title_id, p.service, p.remote_id, p.artist_remote_id, p.connection_id, p.artwork_flags, p.remote_updated_at
               FROM mediaserver_titles p
               JOIN media_titles mt ON mt.id = p.media_title_id
              WHERE p.media_title_id IN (' . $in->sql . ') AND p.remote_id IS NOT NULL AND +p.service IN (' . $services . ')'
            /* sql-identifier: the service list comes from the service enum, the list is bound placeholders, and the winning row builders give static SQL over literal aliases */
            . MediaServerWinningRow::usedPredicate('p')
            . MediaServerWinningRow::inUsePredicate('p')
            . ' ORDER BY p.media_title_id, p.service, ' . MediaServerWinningRow::titleOrderBy('p', 'mt.kind'),
            $in->bindings,
            'mediaServerSourcesOf',
            LogCategory::forClass(self::class),
        );
        $sources = [];
        $seen = [];
        foreach ($fetch->isSuccess() ? $fetch->getValue() : [] as $row) {
            $mediaTitleId = RowCast::int($row['media_title_id'] ?? null);
            $service = RowCast::string($row['service'] ?? null);
            if (isset($seen[$mediaTitleId][$service])) {
                continue;
            }
            $seen[$mediaTitleId][$service] = true;
            $remoteId = trim(RowCast::string($row['remote_id'] ?? null));
            $connectionId = RowCast::int($row['connection_id'] ?? null);
            // '0' is the zero placeholder the linked-predicate also rejects, never a real id.
            if ($remoteId === '' || $remoteId === '0' || $connectionId < 1) {
                continue;
            }
            $artistRemoteId = trim(RowCast::string($row['artist_remote_id'] ?? null));
            $sources[$mediaTitleId][$service] = [
                'remote_id' => $remoteId,
                'artist_remote_id' => $artistRemoteId !== '' && $artistRemoteId !== '0' ? $artistRemoteId : null,
                'connection_id' => $connectionId,
                'artwork_flags' => RowCast::nullableInt($row['artwork_flags'] ?? null),
                'remote_updated_at' => RowCast::nullableString($row['remote_updated_at'] ?? null),
            ];
        }

        return $sources;
    }

    /**
     * The metadata provider rows of a title that answered with artwork, lowest connection first,
     * with their connection's key and type and the image paths they hold.
     *
     * @return list<array{connection_id: int, config_key: string, type: string, poster_path: string, backdrop_path: string, banner_path: string}>
     */
    public function resolveProviderSources(int $mediaTitleId): array
    {
        return $mediaTitleId < 1 ? [] : $this->providerSourcesOf([$mediaTitleId])[$mediaTitleId] ?? [];
    }

    /**
     * {@see resolveProviderSources()} of each title, and no entry for a title no provider answered
     * with artwork.
     *
     * @param list<int> $mediaTitleIds
     * @return array<int, list<array{connection_id: int, config_key: string, type: string, poster_path: string, backdrop_path: string, banner_path: string}>>
     */
    public function providerSourcesOf(array $mediaTitleIds): array
    {
        $ids = self::titleIds($mediaTitleIds);
        if ($ids === []) {
            return [];
        }
        $in = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT p.media_title_id, p.connection_id, c.config_key, c.type, p.poster_path, p.backdrop_path, p.banner_path
               FROM metadataprovider_titles p
               JOIN connections c ON c.id = p.connection_id AND c.deleted_at IS NULL
              WHERE p.media_title_id IN (' . $in->sql . ') AND p.fetched_at IS NOT NULL AND p.artwork_flags > 0
              ORDER BY p.media_title_id, p.connection_id',
            $in->bindings,
            'providerSourcesOf',
            LogCategory::forClass(self::class),
        );
        $sources = [];
        foreach ($fetch->isSuccess() ? $fetch->getValue() : [] as $row) {
            $sources[RowCast::int($row['media_title_id'] ?? null)][] = [
                'connection_id' => RowCast::int($row['connection_id'] ?? null),
                'config_key'    => RowCast::string($row['config_key'] ?? null),
                'type'          => RowCast::string($row['type'] ?? null),
                'poster_path'   => RowCast::string($row['poster_path'] ?? null),
                'backdrop_path' => RowCast::string($row['backdrop_path'] ?? null),
                'banner_path'   => RowCast::string($row['banner_path'] ?? null),
            ];
        }

        return $sources;
    }

    /**
     * The albums among the titles.
     *
     * @param list<int> $mediaTitleIds
     * @return list<int>
     */
    public function albumsAmong(array $mediaTitleIds): array
    {
        $ids = self::titleIds($mediaTitleIds);
        if ($ids === []) {
            return [];
        }
        $in = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT id FROM media_titles WHERE id IN (' . $in->sql . ') AND kind = :album',
            $in->bindings + [':album' => [MediaKind::Music->titleKind(), SQLITE3_TEXT]],
            'albumsAmong',
            LogCategory::forClass(self::class),
        );

        return array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $fetch->isSuccess() ? $fetch->getValue() : []);
    }

    /**
     * The cover art each album holds in its own folder, read from what the library already knows, so
     * no folder or file is opened. An image named in {@see self::FOLDER_COVER_NAMES} that sits in the
     * album folder itself comes first, in that order, and otherwise the album's first music file, by
     * path, whose MediaInfo records an embedded cover. A movie, a series, and an album with neither
     * have no entry. `stamp` changes when the file does, so a changed cover is read again.
     *
     * @param list<int> $mediaTitleIds
     * @return array<int, array{path: string, embedded: bool, stamp: string}>
     */
    public function folderCoversOf(array $mediaTitleIds): array
    {
        $ids = self::titleIds($mediaTitleIds);
        if ($ids === []) {
            return [];
        }
        $in = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $names = SqlFragment::placeholders(self::FOLDER_COVER_NAMES, new SqlPlaceholderAllocator('n'), SQLITE3_TEXT);
        // An album holds dozens of covered music files and only its first one by path can win, so
        // SQLite gives that one alone, as MIN() takes the other columns from the row it picks.
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the cover images of the albums asked, a page of cards at most */ mt.id AS media_title_id, mt.title_path, mf.file_path, mf.filename, mf.edge_hash, mf.file_size, mf.file_mtime, 0 AS embedded
               FROM media_titles mt
               JOIN media_items mi ON mi.media_title_id = mt.id
               JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              WHERE mt.id IN (' . $in->sql . ') AND mt.kind = :album AND LOWER(mf.filename) IN (' . $names->sql . ')
             UNION ALL
             SELECT /* bulk-read-allow: the first covered music file of each album asked */ mt.id, mt.title_path, MIN(mf.file_path), mf.filename, mf.edge_hash, mf.file_size, mf.file_mtime, 1
               FROM media_titles mt
               JOIN media_items mi ON mi.media_title_id = mt.id
               JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
               JOIN mediainfo_music_tags tags ON tags.media_file_id = mf.id AND tags.cover = 1
              WHERE mt.id IN (' . $in->sql . ') AND mt.kind = :album
              GROUP BY mt.id
              ORDER BY 1, 3',
            $in->bindings + $names->bindings + [':album' => [MediaKind::Music->titleKind(), SQLITE3_TEXT]],
            'folderCoversOf',
            LogCategory::forClass(self::class),
        );
        /** @var array<int, array{rank: int, path: string, embedded: bool, stamp: string}> $best */
        $best = [];
        foreach ($fetch->isSuccess() ? $fetch->getValue() : [] as $row) {
            $id = RowCast::int($row['media_title_id'] ?? null);
            $path = RowCast::string($row['file_path'] ?? null);
            $rank = array_search(strtolower(RowCast::string($row['filename'] ?? null)), self::FOLDER_COVER_NAMES, true);
            $inFolder = $rank !== false && PathNormalizer::equalsOnDisk(dirname($path), RowCast::string($row['title_path'] ?? null));
            if (!$inFolder && RowCast::int($row['embedded'] ?? null) !== 1) {
                continue;
            }
            // An image in the folder outranks every embedded cover, which ranks after the last name.
            $candidate = [
                'rank'     => $inFolder ? (int) $rank : count(self::FOLDER_COVER_NAMES),
                'path'     => $path,
                'embedded' => !$inFolder,
                'stamp'    => RowCast::string($row['edge_hash'] ?? null) . ':' . RowCast::int($row['file_size'] ?? null) . ':' . RowCast::string($row['file_mtime'] ?? null),
            ];
            if (!isset($best[$id]) || $candidate['rank'] < $best[$id]['rank']) {
                $best[$id] = $candidate;
            }
        }

        return array_map(static fn(array $cover): array => ['path' => $cover['path'], 'embedded' => $cover['embedded'], 'stamp' => $cover['stamp']], $best);
    }

    /**
     * The connections whose provider row of the title may give a file its image, because their match
     * is no search match or a person confirmed its ID, as {@see SearchMatchHold::rowFeedsFilesSql()}
     * decides. Write Artwork Files
     * reads a provider's image only from these, while the pages show every provider's.
     *
     * @return list<int>
     */
    public function providerConnectionsFeedingFiles(int $mediaTitleId): array
    {
        $fetch = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: SearchMatchHold gives a static test over the literal alias */
            'SELECT p.connection_id FROM metadataprovider_titles p WHERE p.media_title_id = :id AND ' . SearchMatchHold::rowFeedsFilesSql('p'),
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'providerConnectionsFeedingFiles',
            LogCategory::forClass(self::class),
        );

        return array_map(static fn(array $row): int => RowCast::int($row['connection_id'] ?? null), $fetch->isSuccess() ? $fetch->getValue() : []);
    }

    /**
     * The poster of one season of a title from each metadata provider that holds one, lowest
     * connection first. A provider's season counts where the episode map marked it as the files'
     * own, as the merge joins it.
     *
     * @return list<array{connection_id: int, config_key: string, type: string, path: string}>
     */
    public function resolveProviderSeasonSources(int $mediaTitleId, int $seasonNumber): array
    {
        if ($mediaTitleId < 1 || $seasonNumber < 0) {
            return [];
        }

        return self::providerImageRows($this->sqliteStatementRunner->fetchAll(
            'SELECT p.connection_id, c.config_key, c.type, v.poster_path AS path
               FROM metadataprovider_titles p
               JOIN connections c ON c.id = p.connection_id AND c.deleted_at IS NULL
               JOIN metadataprovider_volumes v ON v.media_title_id = p.media_title_id AND v.connection_id = p.connection_id
                    AND v.season_number = :season AND v.joined = 1
              WHERE p.media_title_id = :id AND p.episodes_fetched_at IS NOT NULL AND v.poster_path IS NOT NULL
              ORDER BY p.connection_id',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER], ':season' => [$seasonNumber, SQLITE3_INTEGER]],
            'resolveProviderSeasonSources',
            LogCategory::forClass(self::class),
        ));
    }

    /**
     * The still of one episode of a title from each metadata provider that holds one, lowest
     * connection first, joined to the episode by the episode map as the merge joins it.
     *
     * @return list<array{connection_id: int, config_key: string, type: string, path: string}>
     */
    public function resolveProviderEpisodeSources(int $mediaTitleId, int $seasonNumber, int $episodeNumber): array
    {
        if ($mediaTitleId < 1 || $seasonNumber < 0 || $episodeNumber < 1) {
            return [];
        }

        return self::providerImageRows($this->sqliteStatementRunner->fetchAll(
            'SELECT p.connection_id, c.config_key, c.type, e.still_path AS path
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.joined = 1
               JOIN metadataprovider_titles p ON p.media_title_id = me.media_title_id AND p.service = m.service AND p.episodes_fetched_at IS NOT NULL
               JOIN connections c ON c.id = p.connection_id AND c.deleted_at IS NULL
               JOIN metadataprovider_entries e ON e.media_title_id = me.media_title_id AND e.connection_id = p.connection_id AND e.provider_id = m.provider_id
              WHERE me.media_title_id = :id AND mv.number = :season AND me.number = :episode AND e.still_path IS NOT NULL
              ORDER BY p.connection_id, e.season_number, e.episode_number, e.position',
            [
                ':id'      => [$mediaTitleId, SQLITE3_INTEGER],
                ':season'  => [$seasonNumber, SQLITE3_INTEGER],
                ':episode' => [$episodeNumber, SQLITE3_INTEGER],
            ],
            'resolveProviderEpisodeSources',
            LogCategory::forClass(self::class),
        ));
    }

    /**
     * The `media_volumes` id of a title's season, or null when the title has no such season.
     */
    public function resolveVolumeId(int $mediaTitleId, int $seasonNumber): ?int
    {
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM media_volumes WHERE media_title_id = :id AND number = :season ORDER BY id',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER], ':season' => [$seasonNumber, SQLITE3_INTEGER]],
            'resolveVolumeId',
            LogCategory::forClass(self::class),
        );
        $id = $fetch->isFailure() ? 0 : RowCast::int($fetch->getValue()['id'] ?? null);

        return $id > 0 ? $id : null;
    }

    /**
     * The `media_entries` id of a title's episode, or null when the title has no such episode.
     */
    public function resolveEntryId(int $mediaTitleId, int $seasonNumber, int $episodeNumber): ?int
    {
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT me.id FROM media_entries me JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE me.media_title_id = :id AND mv.number = :season AND me.number = :episode ORDER BY me.id',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER], ':season' => [$seasonNumber, SQLITE3_INTEGER], ':episode' => [$episodeNumber, SQLITE3_INTEGER]],
            'resolveEntryId',
            LogCategory::forClass(self::class),
        );
        $id = $fetch->isFailure() ? 0 : RowCast::int($fetch->getValue()['id'] ?? null);

        return $id > 0 ? $id : null;
    }

    /** Whether any media server connection in use holds the season, so its image is the media server's to give. */
    public function mediaServerHoldsVolume(int $mediaVolumeId): bool
    {
        /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
        return $mediaVolumeId > 0 && self::found($this->sqliteStatementRunner->fetchOne(
            'SELECT 1 FROM mediaserver_volumes WHERE media_volume_id = :id AND remote_id IS NOT NULL AND remote_id NOT IN (\'\', \'0\')'
                . MediaServerWinningRow::inUsePredicate('mediaserver_volumes'),
            [':id' => [$mediaVolumeId, SQLITE3_INTEGER]],
            'mediaServerHoldsVolume',
            LogCategory::forClass(self::class),
        ));
    }

    /** Whether any media server connection in use holds the episode, so its image is the media server's to give. */
    public function mediaServerHoldsEntry(int $mediaEntryId): bool
    {
        /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
        return $mediaEntryId > 0 && self::found($this->sqliteStatementRunner->fetchOne(
            'SELECT 1 FROM mediaserver_entries WHERE media_entry_id = :id AND remote_id IS NOT NULL AND remote_id NOT IN (\'\', \'0\')'
                . MediaServerWinningRow::inUsePredicate('mediaserver_entries'),
            [':id' => [$mediaEntryId, SQLITE3_INTEGER]],
            'mediaServerHoldsEntry',
            LogCategory::forClass(self::class),
        ));
    }

    /** The winning episode row, ordered by the same connection and id rule as other subrows.
     * @return array{remote_id: string, connection_id: int}|null
     */
    public function resolveEntrySource(int $mediaEntryId, MediaServerService $service): ?array
    {
        if ($mediaEntryId < 1) {
            return null;
        }
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT p.remote_id, p.connection_id FROM mediaserver_entries p WHERE p.media_entry_id = :id AND p.remote_id IS NOT NULL'
            /* sql-identifier: MediaServerWinningRow builds both fragments from the service catalog and literal alias */
            . MediaServerWinningRow::servicePredicate('p', $service)
            . MediaServerWinningRow::inUsePredicate('p')
            . ' ORDER BY ' . MediaServerWinningRow::subRowOrderBy('p', 'mediaserver_entries'),
            [':id' => [$mediaEntryId, SQLITE3_INTEGER]],
            'resolveEpisodeArtworkSource',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure() || $fetch->getValue() === null) {
            return null;
        }
        $row = $fetch->getValue();
        $remoteId = trim(RowCast::string($row['remote_id'] ?? null));
        $connectionId = RowCast::int($row['connection_id'] ?? null);
        return $remoteId === '' || $remoteId === '0' || $connectionId < 1 ? null : ['remote_id' => $remoteId, 'connection_id' => $connectionId];
    }

    /**
     * @param Result<list<array<string, mixed>>> $fetch
     * @return list<array{connection_id: int, config_key: string, type: string, path: string}>
     */
    private static function providerImageRows(Result $fetch): array
    {
        if ($fetch->isFailure()) {
            return [];
        }

        return array_map(static fn(array $row): array => [
            'connection_id' => RowCast::int($row['connection_id'] ?? null),
            'config_key'    => RowCast::string($row['config_key'] ?? null),
            'type'          => RowCast::string($row['type'] ?? null),
            'path'          => RowCast::string($row['path'] ?? null),
        ], $fetch->getValue());
    }

    /**
     * The distinct ids of real titles, in their order.
     *
     * @param list<int> $mediaTitleIds
     * @return list<int>
     */
    private static function titleIds(array $mediaTitleIds): array
    {
        return array_values(array_unique(array_filter($mediaTitleIds, static fn(int $id): bool => $id > 0)));
    }

    /** @param Result<array<string, mixed>|null> $fetch */
    private static function found(Result $fetch): bool
    {
        return $fetch->isSuccess() && $fetch->getValue() !== null;
    }

    /**
     * The title identity and kind at an authoritative title path.
     * @return array{id: int, kind: MediaKind}|null
     */
    public function resolveTitle(string $titlePath): ?array
    {
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, kind FROM media_titles WHERE title_path = :path',
            [':path' => [$titlePath, SQLITE3_TEXT]],
            'resolveArtworkTitle',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure() || $fetch->getValue() === null) {
            return null;
        }
        $row = $fetch->getValue();
        $kind = MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null));
        return $kind === null ? null : ['id' => RowCast::int($row['id'] ?? null), 'kind' => $kind];
    }

    /** The winning season row, ordered by the same connection and id rule as other subrows.
     * @return array{remote_id: string, connection_id: int}|null
     */
    public function resolveSeasonSource(int $mediaVolumeId, MediaServerService $service): ?array
    {
        if ($mediaVolumeId < 1) {
            return null;
        }
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT p.remote_id, p.connection_id FROM mediaserver_volumes p WHERE p.media_volume_id = :id AND p.remote_id IS NOT NULL'
            /* sql-identifier: MediaServerWinningRow builds both fragments from the service catalog and literal alias */
            . MediaServerWinningRow::servicePredicate('p', $service)
            . MediaServerWinningRow::inUsePredicate('p')
            . ' ORDER BY ' . MediaServerWinningRow::subRowOrderBy('p', 'mediaserver_volumes'),
            [':id' => [$mediaVolumeId, SQLITE3_INTEGER]],
            'resolveSeasonArtworkSource',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure() || $fetch->getValue() === null) {
            return null;
        }
        $row = $fetch->getValue();
        $remoteId = trim(RowCast::string($row['remote_id'] ?? null));
        $connectionId = RowCast::int($row['connection_id'] ?? null);
        return $remoteId === '' || $remoteId === '0' || $connectionId < 1 ? null : ['remote_id' => $remoteId, 'connection_id' => $connectionId];
    }
}

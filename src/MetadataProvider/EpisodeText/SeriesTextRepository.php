<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Identity\TitleCastEcho;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\MetadataProvider\Support\TitleIdConflicts;

/**
 * Reads the series a file belongs to and the providers' text the episode map joins to its entries.
 * It writes nothing, and every read is a seek by a file name, a title id, or an entry id.
 */
class SeriesTextRepository
{
    /** The rows read for one file name and path, an episode each. */
    private const int FILE_ROWS = 50;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $runnerFactory, LoggerInterface $logger)
    {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The titles of a kind that hold a live file whose path ends with this one, whole folder names only.
     *
     * A server names the file from its library's folder, so the path has no drive that tells its
     * system. A server on Linux or macOS separates the folder and the file with a slash, which no
     * Windows name can hold, so a path that holds backslashes and no slash comes from Windows.
     *
     * @param string $path A folder and a file name at least, as a media server gives it.
     * @return Result<list<SeriesFile>>
     */
    public function seriesOfFile(string $path, MediaKind $kind = MediaKind::Series): Result
    {
        $path = str_contains($path, '/') ? PathNormalizer::toUnix($path) : str_replace('\\', '/', $path);
        $suffix = '/' . ltrim(PathNormalizer::composed($path), '/');
        $name = substr($suffix, (int) strrpos($suffix, '/') + 1);
        if ($name === '' || substr_count($suffix, '/') < 2) {
            return Result::successWithArray([], 'A path names no folder.', LogLevel::Debug);
        }
        // CROSS JOIN keeps the read at the one file name. Without it the planner may walk the series.
        $rows = $this->runner->fetchAll(
            'SELECT mt.id, mt.created_at, mt.tvdb_id, mt.tmdb_id, mv.number AS season_number, me.number
               FROM media_files mf
              CROSS JOIN media_items mi ON mi.id = mf.media_item_id
              CROSS JOIN media_titles mt ON mt.id = mi.media_title_id AND mt.kind = :kind
               LEFT JOIN media_entry_items mei ON mei.media_item_id = mi.id
               LEFT JOIN media_entries me ON me.id = mei.media_entry_id
               LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE mf.filename = :filename COLLATE NOCASE AND mf.deleted_at IS NULL
                AND substr(mf.file_path, -length(:suffix)) = :suffix COLLATE NOCASE
              ORDER BY mt.id, mei.position
              LIMIT :limit',
            [
                ':kind'     => [$kind->titleKind(), SQLITE3_TEXT],
                ':filename' => [$name, SQLITE3_TEXT],
                ':suffix'   => [$suffix, SQLITE3_TEXT],
                ':limit'    => [self::FILE_ROWS, SQLITE3_INTEGER],
            ],
            'series of a file',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $series = [];
        $episodes = [];
        foreach ($rows->getValue() as $row) {
            $key = self::key($row);
            $series[$key->titleId] = $key;
            $season = RowCast::nullableInt($row['season_number'] ?? null);
            if ($season !== null) {
                $episodes[$key->titleId][] = ['season' => $season, 'number' => RowCast::int($row['number'] ?? null)];
            }
        }

        return Result::successWithArray(
            array_values(array_map(static fn(SeriesKey $key): SeriesFile => new SeriesFile($key, $episodes[$key->titleId] ?? []), $series)),
            'Series of a file read.',
            LogLevel::Debug,
        );
    }

    /** @return Result<?SeriesKey> The title of that id and kind, or null for none. */
    public function series(int $titleId, MediaKind $kind = MediaKind::Series): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT id, created_at, tvdb_id, tmdb_id FROM media_titles WHERE id = :id AND kind = :kind',
            [':id' => [$titleId, SQLITE3_INTEGER], ':kind' => [$kind->titleKind(), SQLITE3_TEXT]],
            'series of an id',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject(is_array($found) ? self::key($found) : null, SeriesKey::class, 'Series read.', LogLevel::Debug);
    }

    /**
     * What {@see HandOnRule} needs to know of each provider's rows of these titles: the row the merge
     * reads a title's text from, the lowest connection of the provider that is on, and the row it reads
     * seasons and episodes from, the lowest such connection that holds episodes, as
     * {@see MetadataProviderWinningRow} picks them. Each says whether the connection's own key fetched
     * it and whether the app is sure of the match.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array<string, array{title: ?ProviderRowFacts, episodes: ?ProviderRowFacts}>>> By title id, then by provider type.
     */
    public function providerFacts(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No titles.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('p.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: connectionIsOn() and TitleIdConflicts give literal SQL over literal columns */
        $rows = $this->runner->fetchAll(
            'SELECT p.media_title_id, p.service, c.config_key, p.own_key, p.episodes_own_key, p.match_kind, ' . TitleIdConflicts::providerSql('p') . ' AS id_conflict, p.episodes_fetched_at
               FROM metadataprovider_titles p
               JOIN connections c ON c.id = p.connection_id
              WHERE ' . $in->sql . ' AND ' . MetadataProviderWinningRow::connectionIsOn('p.connection_id') . '
              ORDER BY p.media_title_id, p.service, p.connection_id, p.id',
            $in->bindings,
            'provider facts of titles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $facts = [];
        foreach ($rows->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $service = RowCast::string($row['service'] ?? null);
            $kind = RowCast::string($row['match_kind'] ?? null);
            $fact = new ProviderRowFacts(
                RowCast::string($row['config_key'] ?? null),
                RowCast::int($row['own_key'] ?? null) === 1,
                RowCast::int($row['episodes_own_key'] ?? null) === 1,
                $kind === 'user' || ($kind !== 'search' && RowCast::int($row['id_conflict'] ?? null) === 0),
            );
            $facts[$titleId][$service]['title'] ??= $fact;
            $facts[$titleId][$service]['episodes'] ??= RowCast::string($row['episodes_fetched_at'] ?? null) !== '' ? $fact : null;
        }

        return Result::successWithArray($facts, 'Provider facts read.', LogLevel::Debug);
    }

    /**
     * The credits of these titles in the roles Plex lists, as the Media page shows them, each with its
     * source: the type of the metadata provider whose connection gave it, `nfo` for an NFO file's, and
     * `mediaserver` for a media server's. `echo` says that a media server's cast only repeats what
     * Tabularr gave the server, see {@see TitleCastEcho}, so it is no source of its own. A credit of a
     * metadata provider connection that is off is left out, as the Media page leaves it out.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<array{name: string, role: string, character: ?string, source: string, echo: bool}>>> By title id.
     */
    public function credits(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No titles.', LogLevel::Debug);
        }
        $in = SqlBoundList::in('t.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: TitleCastEcho builds static SQL over a literal column, and the IN list is a SqlFragment */
        $rows = $this->runner->fetchAll(
            "SELECT t.media_title_id, p.name, t.role_kind, t.character_name, t.provider_connection_id, c.type AS service,
                    " . TitleCastEcho::predicate('t.media_title_id') . " AS echo
               FROM media_title_people t
               JOIN people p ON p.id = t.person_id
               LEFT JOIN connections c ON c.id = t.provider_connection_id
              WHERE " . $in->sql . " AND t.role_kind IN ('actor', 'director', 'writer', 'producer') AND " . ConnectionInUseSql::creditCounts('t') . "
              ORDER BY t.media_title_id, t.role_kind, t.sort_order, t.id",
            $in->bindings,
            'credits of titles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $credits = [];
        foreach ($rows->getValue() as $row) {
            $connectionId = RowCast::nullableInt($row['provider_connection_id'] ?? null);
            $credits[RowCast::int($row['media_title_id'] ?? null)][] = [
                'name'      => RowCast::string($row['name'] ?? null),
                'role'      => RowCast::string($row['role_kind'] ?? null),
                'character' => RowCast::nullableString($row['character_name'] ?? null),
                'source'    => match (true) {
                    $connectionId === null => 'mediaserver',
                    $connectionId === 0    => MetadataSource::NFO,
                    default                => RowCast::string($row['service'] ?? null),
                },
                'echo'      => $connectionId === null && RowCast::int($row['echo'] ?? null) === 1,
            ];
        }

        return Result::successWithArray($credits, 'Credits read.', LogLevel::Debug);
    }

    /**
     * How sure the episode map is of each provider's episode of these entries, where it joined one.
     *
     * @param list<int> $entryIds
     * @return Result<array<int, array<string, string>>> The state by media entry id, then by provider type.
     */
    public function entryStates(array $entryIds): Result
    {
        $states = [];
        foreach (array_chunk(array_values(array_unique($entryIds)), 500) as $chunk) {
            $in = SqlFragment::inList('m.media_entry_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT m.media_entry_id, m.service, m.state FROM metadataprovider_entry_matches m WHERE ' . $in->sql . ' AND m.joined = 1',
                $in->bindings,
                'entry match states',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $states[RowCast::int($row['media_entry_id'] ?? null)][RowCast::string($row['service'] ?? null)] = RowCast::string($row['state'] ?? null);
            }
        }

        return Result::successWithArray($states, 'Entry match states read.', LogLevel::Debug);
    }

    /**
     * The texts of these shared strings, by id.
     *
     * @param list<int> $ids
     * @return Result<array<int, string>>
     */
    public function texts(array $ids): Result
    {
        $texts = [];
        foreach (array_chunk(array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0))), 500) as $chunk) {
            $in = SqlFragment::inList('s.id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll('SELECT s.id, s.value FROM shared_strings s WHERE ' . $in->sql, $in->bindings, 'shared texts', LogCategory::forClass(self::class));
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $texts[RowCast::int($row['id'] ?? null)] = RowCast::string($row['value'] ?? null);
            }
        }

        return Result::successWithArray($texts, 'Texts read.', LogLevel::Debug);
    }

    /**
     * The rows of a series that its providers answered for a match the app is sure of: one a person
     * confirmed, or one an id settled and nothing contradicts. A match found by name alone is neither.
     * Each provider's row is the one {@see MetadataProviderWinningRow} picks for the merge too, the
     * lowest connection that is on, so a lower connection that is off or deleted leaves the series to
     * the next one, and a provider none of whose connections is on gives nothing.
     *
     * @return Result<list<array{connection_id: int, config_key: string, own_key: bool, episodes_own_key: bool, has_episodes: bool, service: string, title: string, date: ?string, year: ?int, summary: ?string, tagline: ?string, original_title: ?string}>>
     */
    public function sources(int $titleId): Result
    {
        /* sql-identifier: rowIdSql() and TitleIdConflicts give literal SQL over literal columns */
        $rows = $this->runner->fetchAll(
            "SELECT p.connection_id, c.config_key, p.service, p.title, p.release_date, p.year, p.own_key, p.episodes_own_key, p.episodes_fetched_at, s.value AS summary,
                    p.tagline, p.original_title
               FROM metadataprovider_titles p
               JOIN connections c ON c.id = p.connection_id
               LEFT JOIN shared_strings s ON s.id = p.summary_id
              WHERE p.media_title_id = :media_title_id AND p.fetched_at IS NOT NULL
                AND (p.match_kind = 'user' OR (p.match_kind <> 'search' AND NOT " . TitleIdConflicts::providerSql('p') . '))
                AND p.id = ' . MetadataProviderWinningRow::rowIdSql('p.media_title_id', 'p.service') . '
              ORDER BY p.connection_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'series text sources',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): array => [
            'connection_id'    => RowCast::int($row['connection_id'] ?? null),
            'config_key'       => RowCast::string($row['config_key'] ?? null),
            'own_key'          => RowCast::int($row['own_key'] ?? null) === 1,
            'episodes_own_key' => RowCast::int($row['episodes_own_key'] ?? null) === 1,
            'has_episodes'     => RowCast::string($row['episodes_fetched_at'] ?? null) !== '',
            'service'          => RowCast::string($row['service'] ?? null),
            'title'            => RowCast::string($row['title'] ?? null),
            'date'             => RowCast::nullableString($row['release_date'] ?? null),
            'year'             => RowCast::nullableInt($row['year'] ?? null),
            'summary'          => RowCast::nullableString($row['summary'] ?? null),
            'tagline'          => RowCast::nullableString($row['tagline'] ?? null),
            'original_title'   => RowCast::nullableString($row['original_title'] ?? null),
        ], $rows->getValue()), 'Text sources read.', LogLevel::Debug);
    }

    /**
     * The connections of a series' providers that hold its episodes, from connections that are on and
     * rows of a match the app is sure of, as {@see sources()} reads them, the lowest connection of each
     * provider first. An episode's directors, writers, and still are read from each of them, so a
     * provider's title row that holds no episodes leaves them to its next connection that does.
     *
     * @return Result<list<array{connection_id: int, config_key: string, service: string, episodes_own_key: bool}>>
     */
    public function episodeConnections(int $titleId): Result
    {
        /* sql-identifier: connectionIsOn() and TitleIdConflicts give literal SQL over literal columns */
        $rows = $this->runner->fetchAll(
            "SELECT p.connection_id, c.config_key, p.service, p.episodes_own_key
               FROM metadataprovider_titles p
               JOIN connections c ON c.id = p.connection_id
              WHERE p.media_title_id = :media_title_id AND p.fetched_at IS NOT NULL AND p.episodes_fetched_at IS NOT NULL
                AND (p.match_kind = 'user' OR (p.match_kind <> 'search' AND NOT " . TitleIdConflicts::providerSql('p') . '))
                AND ' . MetadataProviderWinningRow::connectionIsOn('p.connection_id') . '
              ORDER BY p.service, p.connection_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'series episode connections',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): array => [
            'connection_id'    => RowCast::int($row['connection_id'] ?? null),
            'config_key'       => RowCast::string($row['config_key'] ?? null),
            'service'          => RowCast::string($row['service'] ?? null),
            'episodes_own_key' => RowCast::int($row['episodes_own_key'] ?? null) === 1,
        ], $rows->getValue()), 'Episode connections read.', LogLevel::Debug);
    }

    /**
     * Which of the providers' episodes each entry of these seasons is, where the map is sure, over
     * the first `$limit` entries of each season.
     *
     * @param non-empty-list<int> $seasons
     * @param non-empty-list<string> $services
     * @return Result<list<array{season: int, number: int, service: string, ids: non-empty-list<string>}>>
     */
    public function matches(int $titleId, array $seasons, array $services, int $limit): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::inList('m.service', $services, $allocator);
        $ofSeasons = SqlFragment::inList('mv.number', $seasons, $allocator);
        $states = self::sureStates($allocator);
        $rows = $this->runner->fetchAll(
            'SELECT me.season, me.number, m.service, m.provider_id, m.provider_ids_json
               FROM (SELECT e.id, mv.number AS season, e.number,
                            ROW_NUMBER() OVER (PARTITION BY mv.id ORDER BY e.number) AS place
                       FROM media_volumes mv
                      CROSS JOIN media_entries e ON e.media_volume_id = mv.id
                      WHERE mv.media_title_id = :media_title_id AND ' . $ofSeasons->sql . ') me
              CROSS JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.joined = 1 AND m.provider_id IS NOT NULL
                AND ' . $states->sql . ' AND ' . $in->sql . '
              WHERE me.place <= :limit
              ORDER BY me.season, me.number',
            [
                ':media_title_id' => [$titleId, SQLITE3_INTEGER],
                ':limit'          => [$limit, SQLITE3_INTEGER],
            ] + $in->bindings + $ofSeasons->bindings + $states->bindings,
            'series text matches',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $matches = [];
        foreach ($rows->getValue() as $row) {
            $ids = array_values(array_filter(Json::decodeArrayOrEmpty(RowCast::string($row['provider_ids_json'] ?? null)), is_string(...)));
            $matches[] = [
                'season'  => RowCast::int($row['season'] ?? null),
                'number'  => RowCast::int($row['number'] ?? null),
                'service' => RowCast::string($row['service'] ?? null),
                'ids'     => $ids === [] ? [RowCast::string($row['provider_id'] ?? null)] : $ids,
            ];
        }

        return Result::successWithArray($matches, 'Matches read.', LogLevel::Debug);
    }

    /**
     * A provider's own episodes by their ids. An order that lists an episode twice gives its first place.
     *
     * @param non-empty-list<string> $ids
     * @return Result<array<string, array{name: string, date: ?string, summary: ?string, directors: list<string>, writers: list<string>, still: ?string}>>
     */
    public function episodes(int $titleId, int $connectionId, array $ids): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT x.provider_id, x.name, x.air_date, s.value AS summary, x.directors_json, x.writers_json, x.still_path
               FROM json_each(:ids) j
              CROSS JOIN metadataprovider_entries x ON x.media_title_id = :media_title_id AND x.connection_id = :connection_id AND x.provider_id = j.value
               LEFT JOIN shared_strings s ON s.id = x.summary_id
              ORDER BY x.season_number, x.episode_number, x.position',
            [
                ':ids'            => [Json::encodeValue($ids) ?? '[]', SQLITE3_TEXT],
                ':media_title_id' => [$titleId, SQLITE3_INTEGER],
                ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
            ],
            'series text episodes',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $episodes = [];
        foreach ($rows->getValue() as $row) {
            $episodes[RowCast::string($row['provider_id'] ?? null)] ??= [
                'name'      => RowCast::string($row['name'] ?? null),
                'date'      => RowCast::nullableString($row['air_date'] ?? null),
                'summary'   => RowCast::nullableString($row['summary'] ?? null),
                'directors' => self::names($row['directors_json'] ?? null),
                'writers'   => self::names($row['writers_json'] ?? null),
                'still'     => RowCast::nullableString($row['still_path'] ?? null),
            ];
        }

        return Result::successWithArray($episodes, 'Episodes read.', LogLevel::Debug);
    }

    /**
     * How many series of these providers were fetched without the connection's own key.
     *
     * @param non-empty-list<string> $services
     * @return Result<int>
     */
    public function seriesWithoutOwnKey(array $services): Result
    {
        $in = SqlFragment::inList('p.service', $services, new SqlPlaceholderAllocator());

        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM metadataprovider_titles p
               JOIN connections c ON c.id = p.connection_id AND ' . ConnectionInUseSql::row('c') . '
              WHERE ' . $in->sql . ' AND p.episodes_fetched_at IS NOT NULL AND p.episodes_own_key IS NOT 1',
            $in->bindings,
            'series text without the own key',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The names a crew column lists, each a non-empty string, in its order.
     *
     * @return list<string>
     */
    private static function names(mixed $json): array
    {
        $names = array_map(trim(...), array_filter(Json::decodeArrayOrEmpty(RowCast::string($json)), is_string(...)));

        return array_values(array_filter($names, static fn(string $name): bool => $name !== ''));
    }

    private static function sureStates(SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return SqlFragment::inList('m.state', [EpisodeMatchState::Sure->value, EpisodeMatchState::Person->value], $allocator);
    }

    /** @param array<array-key, mixed> $row */
    private static function key(array $row): SeriesKey
    {
        return new SeriesKey(
            RowCast::int($row['id'] ?? null),
            RowCast::string($row['created_at'] ?? null),
            RowCast::nullableInt($row['tvdb_id'] ?? null),
            RowCast::nullableInt($row['tmdb_id'] ?? null),
        );
    }
}

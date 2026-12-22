<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SharedStrings;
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
use App\Core\Utils\RowCast;
use App\Library\Identity\TitleCastEcho;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\PickedTitle;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerNfoEcho;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * Reads what a title's NFO files are written from: the values the merge picks, the plots, the people,
 * and the ids of its episodes.
 *
 * An episode's id is written only when it is sure to be that episode's own, because Plex keeps watched
 * state by it and an id that repeats merges the state of two for good. A provider's counts where the
 * episode map is sure of it, a media server's where the server shows the right episode, and one that two
 * episodes of the title hold is dropped.
 */
class NfoSheetLoader
{
    private const array ROLES = ['actor', 'director', 'writer', 'producer'];

    /** The states of the episode map that name an episode for sure. */
    private const array SURE = ['sure', 'person'];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MetadataMergeService $merge,
        private readonly MetadataProviderTitlesRegistry $providers,
        private readonly NfoPosterAddresses $posterAddresses,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * @param list<string> $without The sources to leave out.
     * @param bool $posters Whether the public poster addresses are read too.
     * @return Result<NfoSheet|null> Null for a title that does not exist.
     */
    public function load(int $titleId, array $without, bool $posters = false): Result
    {
        $picked = $this->merge->pick($titleId, $without);
        if ($picked->isFailure()) {
            return $picked;
        }
        $title = $picked->getValue();
        if (!$title instanceof PickedTitle) {
            return Result::successWithNullableObject(null, NfoSheet::class, 'No such title.', LogLevel::Debug);
        }
        $summaries = $this->summaries($title);
        if ($summaries->isFailure()) {
            return $summaries;
        }
        $credits = $this->credits($titleId, $without);
        if ($credits->isFailure()) {
            return $credits;
        }
        $crews = $this->crewsAndIds($title, $without);
        if ($crews->isFailure()) {
            return $crews;
        }
        $addresses = $posters ? $this->posterAddresses->of($titleId, $without) : Result::successWithObject(new NfoPosters(), '', LogLevel::Debug);
        if ($addresses->isFailure()) {
            return $addresses;
        }

        return Result::successWithNullableObject(
            new NfoSheet($title, $summaries->getValue(), $credits->getValue(), $crews->getValue()['crews'], $crews->getValue()['ids'], $addresses->getValue()),
            NfoSheet::class,
            'Values of the NFO files read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<int, string>> */
    private function summaries(PickedTitle $title): Result
    {
        $ids = [];
        foreach ([$title->title, ...$title->volumes, ...$title->entries] as $row) {
            $ids[] = $row->integer('summary_id');
        }
        $summaries = [];
        foreach (array_chunk(array_values(array_unique(array_filter($ids, is_int(...)))), SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
            $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll('SELECT id, value FROM ' . SharedStrings::TABLE . ' WHERE ' . $in->sql, $in->bindings, 'nfoSummaries', LogCategory::forClass(self::class));
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $summaries[RowCast::int($row['id'] ?? null)] = RowCast::string($row['value'] ?? null);
            }
        }

        return Result::successWithArray($summaries, '', LogLevel::Debug);
    }

    /**
     * The title's people, each with the source that gave it: the provider that wrote it, the media
     * server whose sync wrote it, or the NFO file. A cast a media server read back from a file
     * Tabularr wrote is left out.
     *
     * @param list<string> $without
     * @return Result<list<array{role: string, name: string, character: string, source: string}>>
     */
    private function credits(int $titleId, array $without): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $roles = SqlFragment::inList('c.role_kind', self::ROLES, $allocator);
        $rows = $this->runner->fetchAll(
            /* sql-identifier: TitleCastEcho builds static SQL over a placeholder and the service catalog, the IN list is a SqlFragment */
            'SELECT p.name, c.role_kind, c.character_name, c.provider_connection_id, cn.type, sc.type AS server_type, ' . TitleCastEcho::predicate(':id') . ' AS echoes
               FROM media_title_people c JOIN people p ON p.id = c.person_id LEFT JOIN connections cn ON cn.id = c.provider_connection_id
               LEFT JOIN connections sc ON sc.id = c.server_connection_id
              WHERE c.media_title_id = :id AND ' . $roles->sql . ' AND ' . ConnectionInUseSql::creditCounts('c') . ' ORDER BY c.sort_order, c.id',
            [':id' => [$titleId, SQLITE3_INTEGER], ...$roles->bindings],
            'nfoCredits',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $server = array_find(MediaServerService::cases(), static fn(MediaServerService $service): bool => $service->writesCast())->value ?? '';
        $credits = [];
        foreach ($rows->getValue() as $row) {
            $connection = RowCast::nullableInt($row['provider_connection_id'] ?? null);
            $serverType = RowCast::string($row['server_type'] ?? null);
            $source = match (true) {
                $connection === null => $serverType !== '' ? $serverType : $server,
                $connection === 0    => MetadataSource::NFO,
                default              => RowCast::string($row['type'] ?? null),
            };
            $name = trim(RowCast::string($row['name'] ?? null));
            if ($name === '' || in_array($source, $without, true) || ($connection === null && RowCast::int($row['echoes'] ?? null) === 1)) {
                continue;
            }
            $credits[] = ['role' => RowCast::string($row['role_kind'] ?? null), 'name' => $name, 'character' => trim(RowCast::string($row['character_name'] ?? null)), 'source' => $source];
        }

        return Result::successWithArray($credits, '', LogLevel::Debug);
    }

    /**
     * @param list<string> $without
     * @return Result<array{crews: array<int, array{directors: list<string>, writers: list<string>, source: string}>, ids: array<int, array<string, array{id: string, source: string}>>}>
     */
    private function crewsAndIds(PickedTitle $title, array $without): Result
    {
        $crews = [];
        $ids = [];
        /** @var array<int, array<string, string>> $sure the ids sure matches give each episode, a left out provider's too */
        $sure = [];
        foreach (['provider' => $this->providerRows($title->titleId), 'server' => $this->serverRows($title->titleId), 'file' => $this->fileRows($title->titleId)] as $kindOfRow => $read) {
            if ($read->isFailure()) {
                return $read;
            }
            $rows = $read->getValue();
            usort($rows, static fn(array $a, array $b): int => self::rank($a, $title->order) <=> self::rank($b, $title->order));
            foreach ($rows as $row) {
                $source = RowCast::string($row['source'] ?? null);
                $entryId = RowCast::int($row['media_entry_id'] ?? null);
                $rowIds = $this->idsOf($row, $source);
                if ($kindOfRow === 'provider') {
                    $sure[$entryId] = [...$rowIds, ...$sure[$entryId] ?? []];
                }
                if (in_array($source, $without, true)) {
                    continue;
                }
                $directors = self::names($row['directors_json'] ?? null);
                $writers = self::names($row['writers_json'] ?? null);
                if ($directors !== [] || $writers !== []) {
                    $crews[$entryId] ??= ['directors' => $directors, 'writers' => $writers, 'source' => $source];
                }
                // A server's id may be its own mistake, which the guard marks only where its name and date disagree too.
                foreach ($kindOfRow !== 'server' || self::agrees($rowIds, $sure[$entryId] ?? []) ? $rowIds : [] as $kind => $id) {
                    $ids[$entryId][$kind] ??= ['id' => $id, 'source' => $source];
                }
            }
        }

        return Result::successWithArray(['crews' => $crews, 'ids' => self::withoutRepeated($ids)], '', LogLevel::Debug);
    }

    /** @return Result<list<array<string, mixed>>> */
    private function providerRows(int $titleId): Result
    {
        /* sql-identifier: episodesRowIdSql() is literal SQL over literal columns */
        return $this->runner->fetchAll(
            'SELECT m.media_entry_id, m.service AS source, m.state, m.provider_id, m.provider_ids_json, e.directors_json, e.writers_json
               FROM media_entries me
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.joined = 1
               JOIN metadataprovider_titles pt ON pt.id = ' . MetadataProviderWinningRow::episodesRowIdSql('me.media_title_id', 'm.service') . '
               JOIN metadataprovider_entries e ON e.id = (SELECT x.id FROM metadataprovider_entries x WHERE x.media_title_id = me.media_title_id
                    AND x.connection_id = pt.connection_id AND x.provider_id = m.provider_id ORDER BY x.season_number, x.episode_number, x.position LIMIT 1)
              WHERE me.media_title_id = :id ORDER BY m.id',
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'nfoProviderEpisodes',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<list<array<string, mixed>>> */
    private function serverRows(int $titleId): Result
    {
        return $this->runner->fetchAll(
            /* sql-identifier: MediaServerNfoEcho builds static SQL over a literal alias */
            'SELECT s.media_entry_id, s.service AS source, s.tvdb_id, s.tmdb_id, s.imdb_id
               FROM media_entries me JOIN mediaserver_entries s ON s.media_entry_id = me.id
              WHERE me.media_title_id = :id AND s.shown_episode IS NULL' . MediaServerNfoEcho::usedPredicate('s', 'mediaserver_entries') . MediaServerWinningRow::inUsePredicate('s') . '
                AND NOT EXISTS (SELECT 1 FROM mediaserver_titles t WHERE t.media_title_id = me.media_title_id AND t.connection_id = s.connection_id
                                 AND t.remote_library_id IS s.remote_library_id AND t.matched_another_work = 1' . MediaServerWinningRow::inUsePredicate('t') . ')
              ORDER BY s.connection_id, s.id',
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'nfoServerEpisodes',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<list<array<string, mixed>>> */
    private function fileRows(int $titleId): Result
    {
        return $this->runner->fetchAll(
            "SELECT media_entry_id, '" . MetadataSource::NFO . "' AS source, tvdb_id, tmdb_id, imdb_id,
                    (SELECT json_group_array(value ->> '\$.name') FROM json_each(people_json, '\$.director')) AS directors_json,
                    (SELECT json_group_array(value ->> '\$.name') FROM json_each(people_json, '\$.writer')) AS writers_json
               FROM nfo_entries WHERE media_title_id = :id AND is_winner = 1 AND media_entry_id IS NOT NULL ORDER BY id",
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'nfoFileEpisodes',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string> id by kind
     */
    private function idsOf(array $row, string $source): array
    {
        if (array_key_exists('provider_id', $row)) {
            $id = trim(RowCast::string($row['provider_id'] ?? null));
            $kind = $this->providers->forType($source)?->idScheme();
            $sure = in_array(RowCast::string($row['state'] ?? null), self::SURE, true) && ($row['provider_ids_json'] ?? null) === null;

            return $sure && $kind !== null && self::isId($kind, $id) ? [$kind->value => $id] : [];
        }
        $ids = [];
        foreach (ExternalIdScheme::cases() as $scheme) {
            $id = trim(RowCast::string($row[$scheme->value . '_id'] ?? null));
            if (self::isId($scheme, $id)) {
                $ids[$scheme->value] = $id;
            }
        }

        return $ids;
    }

    /**
     * Whether a server's ids of an episode hold one that a sure match gives, and none that differs from one.
     *
     * @param array<string, string> $ids
     * @param array<string, string> $sure
     */
    private static function agrees(array $ids, array $sure): bool
    {
        $shared = array_intersect_key($ids, $sure);

        return $shared !== [] && array_diff_assoc($shared, $sure) === [];
    }

    private static function isId(ExternalIdScheme $scheme, string $id): bool
    {
        return preg_match($scheme === ExternalIdScheme::Imdb ? '/^tt\d+$/' : '/^[1-9]\d*$/', $id) === 1;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $order
     */
    private static function rank(array $row, array $order): int
    {
        $place = array_search(RowCast::string($row['source'] ?? null), $order, true);

        return $place === false ? PHP_INT_MAX : $place;
    }

    /**
     * @param array<int, array<string, array{id: string, source: string}>> $ids
     * @return array<int, array<string, array{id: string, source: string}>>
     */
    private static function withoutRepeated(array $ids): array
    {
        $count = [];
        foreach ($ids as $kinds) {
            foreach ($kinds as $kind => $held) {
                $count[$kind . ':' . $held['id']] = ($count[$kind . ':' . $held['id']] ?? 0) + 1;
            }
        }
        foreach ($ids as $entryId => $kinds) {
            $ids[$entryId] = array_filter($kinds, static fn(array $held, string $kind): bool => $count[$kind . ':' . $held['id']] === 1, ARRAY_FILTER_USE_BOTH);
        }

        return $ids;
    }

    /** @return list<string> */
    private static function names(mixed $json): array
    {
        $decoded = is_string($json) ? Json::decodeValue($json, $problem) : null;
        $names = [];
        foreach (is_array($decoded) ? $decoded : [] as $name) {
            if (is_string($name) && trim($name) !== '') {
                $names[] = trim($name);
            }
        }

        return array_values(array_unique($names));
    }
}

<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisodeFacts;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisodeState;
use App\MetadataProvider\Models\MetadataProviderEpisodeWrite;
use App\MetadataProvider\Models\MetadataProviderSeason;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\MetadataProvider\Support\UsualEpisodeLength;

/**
 * Reads and writes `metadataprovider_volumes` and `metadataprovider_entries`, a series' seasons
 * and episodes in its resolved episode order, and the episode order columns of
 * `metadataprovider_titles`. See docs/METADATA_PROVIDERS.md "Episode orders".
 *
 * A title's seasons and episodes for a connection are replaced whole, so the rows always hold one
 * order. A failed fetch keeps them while they hold the order asked for and are younger than
 * {@see SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS}, and deletes them otherwise. Every delete
 * of stored rows owes the title a merge in the same transaction.
 */
class MetadataProviderEpisodeRepository
{
    /** What the stored episodes were asked with, cleared with them. */
    private const string ASKED_RESET = 'episodes_asked_language = NULL, episodes_own_key = NULL';

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
    ) {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes a pass's seasons and episodes, and the failures, in one transaction.
     *
     * @param list<MetadataProviderEpisodeWrite> $writes
     * @return Result<list<int>> The titles whose stored seasons, episodes or episode order changed.
     */
    public function saveMany(array $writes): Result
    {
        if ($writes === []) {
            return Result::successWithArray([], 'No metadata provider episodes to write.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $failure = null;
        $changed = [];
        $written = $this->transactions->runImmediate(
            function () use ($writes, &$failure, &$changed): int|false {
                $now = DbClock::now();
                $keepAfter = DbClock::fromTimestamp((int) DbClock::parse($now) - SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS * 86400);
                $owed = [];
                foreach ($writes as $write) {
                    $step = $write->list === null ? $this->writeFailure($write, $now, $keepAfter, $owed) : $this->writeList($write, $now, $changed);
                    if ($step instanceof Result) {
                        $failure = $step;

                        return false;
                    }
                }
                $owing = $this->owedMerges->owe($owed);
                if ($owing->isFailure()) {
                    $failure = $owing;

                    return false;
                }

                return count($writes);
            },
            'metadata provider episodes',
        );
        if ($failure instanceof Result) {
            return $failure;
        }
        if (!is_int($written)) {
            return Result::databaseFailure('The metadata provider episodes were not written.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(array_keys($changed), sprintf('%d metadata provider episode lists written.', $written), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes a title's seasons and episodes for a connection and clears its episode columns,
     * owing the title a merge when rows went. Used when the title's own data was cleared.
     *
     * @param list<array{titleId: int, connectionId: int}> $pairs
     * @return Result<null>
     */
    public function clear(array $pairs): Result
    {
        if ($pairs === []) {
            /** @var Result<null> */
            return Result::success('No metadata provider episodes to clear.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $failure = null;
        $done = $this->transactions->runImmediate(
            function () use ($pairs, &$failure): bool {
                $owed = [];
                foreach ($pairs as $pair) {
                    $deleted = $this->deleteRows($pair['titleId'], $pair['connectionId']);
                    if ($deleted instanceof Result) {
                        $failure = $deleted;

                        return false;
                    }
                    if ($deleted) {
                        $owed[] = $pair['titleId'];
                    }
                    $reset = $this->runner->execute(
                        'UPDATE metadataprovider_titles SET episode_order = NULL, episode_order_name = NULL, episode_order_request = NULL,
                                episode_order_source = NULL, episode_order_fell_back = 0, episode_orders_json = NULL,
                                episodes_fetched_at = NULL, episodes_failure = NULL, ' . self::ASKED_RESET . '
                          WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
                        self::pairBindings($pair['titleId'], $pair['connectionId']),
                        'metadata provider episode columns clear',
                        LogCategory::forClass(self::class),
                    );
                    $reset = $reset->isFailure() ? $reset : $this->forgetMap($pair['titleId'], $pair['connectionId']);
                    if ($reset->isFailure()) {
                        $failure = $reset;

                        return false;
                    }
                }
                $owing = $this->owedMerges->owe($owed);
                if ($owing->isFailure()) {
                    $failure = $owing;

                    return false;
                }

                return true;
            },
            'metadata provider episodes clear',
        );
        if ($failure instanceof Result) {
            return $failure;
        }
        if ($done !== true) {
            return Result::databaseFailure('The metadata provider episodes were not cleared.')->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<null> */
        return Result::success('Metadata provider episodes cleared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the seasons and episodes of up to `$limit` titles holding any row fetched before
     * `$cutoff`, for any connection, clears their episode columns and owes each title a merge,
     * in one transaction. Returns the titles.
     *
     * @return Result<list<int>>
     */
    public function deleteFetchedBefore(string $cutoff, int $limit): Result
    {
        $failure = null;
        $titles = [];
        $done = $this->transactions->runImmediate(
            function () use ($cutoff, $limit, &$failure, &$titles): bool {
                $pairs = $this->runner->fetchAll(
                    'SELECT DISTINCT media_title_id, connection_id FROM (
                        SELECT media_title_id, connection_id FROM metadataprovider_volumes WHERE fetched_at < :cutoff
                        UNION ALL
                        SELECT media_title_id, connection_id FROM metadataprovider_entries WHERE fetched_at < :cutoff
                     ) LIMIT :limit',
                    [':cutoff' => [$cutoff, SQLITE3_TEXT], ':limit' => [$limit, SQLITE3_INTEGER]],
                    'expired metadata provider episodes',
                    LogCategory::forClass(self::class),
                );
                if ($pairs->isFailure()) {
                    $failure = $pairs;

                    return false;
                }
                foreach ($pairs->getValue() as $pair) {
                    $titleId = RowCast::int($pair['media_title_id'] ?? null);
                    $connectionId = RowCast::int($pair['connection_id'] ?? null);
                    $deleted = $this->deleteRows($titleId, $connectionId);
                    if ($deleted instanceof Result) {
                        $failure = $deleted;

                        return false;
                    }
                    $reset = $this->runner->execute(
                        'UPDATE metadataprovider_titles SET episodes_fetched_at = NULL, episode_order_request = NULL, ' . self::ASKED_RESET . '
                          WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
                        self::pairBindings($titleId, $connectionId),
                        'expired metadata provider episode columns',
                        LogCategory::forClass(self::class),
                    );
                    $reset = $reset->isFailure() ? $reset : $this->forgetMap($titleId, $connectionId);
                    if ($reset->isFailure()) {
                        $failure = $reset;

                        return false;
                    }
                    $titles[$titleId] = true;
                }
                $owing = $this->owedMerges->owe(array_keys($titles));
                if ($owing->isFailure()) {
                    $failure = $owing;

                    return false;
                }

                return true;
            },
            'expired metadata provider episodes',
        );
        if ($failure instanceof Result) {
            return $failure;
        }
        if ($done !== true) {
            return Result::databaseFailure('The expired metadata provider episodes were not deleted.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(array_keys($titles), 'Expired metadata provider episodes deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The orders each provider offers of each given series it holds, from the lowest connection that
     * is on that offers any, as {@see MetadataProviderWinningRow} rules.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array<string, list<MetadataProviderEpisodeOrder>>>> Keyed by title id and provider type.
     */
    public function offeredOrders(array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('p.media_title_id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: connectionIsOn() is literal SQL over a literal column */
            $rows = $this->runner->fetchAll(
                'SELECT p.media_title_id, p.service, p.episode_orders_json FROM metadataprovider_titles p
                   JOIN media_titles mt ON mt.id = p.media_title_id
                  WHERE mt.kind = :kind AND p.episode_orders_json IS NOT NULL AND ' . $in->sql . ' AND ' . MetadataProviderWinningRow::connectionIsOn('p.connection_id') . '
                  ORDER BY p.media_title_id, p.connection_id, p.id',
                [':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT], ...$in->bindings],
                'offered episode orders',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                $out[$titleId][RowCast::string($row['service'] ?? null)] ??= self::ordersIn($row['episode_orders_json'] ?? null);
            }
        }

        return Result::successWithArray($out, 'Offered episode orders read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<MetadataProviderEpisodeOrder> */
    private static function ordersIn(mixed $json): array
    {
        $offered = [];
        foreach (Json::decodeArrayOrEmpty(RowCast::string($json)) as $entry) {
            $model = is_array($entry) ? MetadataProviderEpisodeOrder::fromArray($entry) : null;
            if ($model !== null) {
                $offered[] = $model;
            }
        }

        return $offered;
    }

    /**
     * What the detail panel shows of one series' episodes for one provider type: its kind and
     * path, the winning row's order columns, and where the episode map stands its files in that
     * order. Null when the title is not a series.
     *
     * @return Result<MetadataProviderEpisodeState|null>
     */
    public function panelState(int $titleId, string $service): Result
    {
        /* sql-identifier: rowIdSql() and joinSql() are literal SQL over literal aliases and a bound placeholder */
        $row = $this->runner->fetchOne(
            'SELECT mt.kind, mt.title_path, p.connection_id, p.episode_order, p.episode_order_name, p.episode_order_source,
                    p.episode_order_request, p.episode_order_fell_back, p.episode_orders_json, p.episodes_fetched_at, p.episodes_failure,
                    m.episodes_at_number, m.episodes_at_another, m.episodes_without_match, m.episodes_to_review
               FROM media_titles mt
               LEFT JOIN metadataprovider_titles p ON p.id = ' . MetadataProviderWinningRow::rowIdSql('mt.id', ':service')
              . EpisodeMapTitles::joinSql('p', 'm') . '
              WHERE mt.id = :media_title_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':service' => [$service, SQLITE3_TEXT]],
            'metadata provider episode panel state',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        if ($found === null || MediaKind::fromTitleKind(RowCast::nullableString($found['kind'] ?? null)) !== MediaKind::Series) {
            return Result::successWithNullableObject(null, MetadataProviderEpisodeState::class, 'Not a series.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $offered = self::ordersIn($found['episode_orders_json'] ?? null);

        // A row an update left uncounted says nothing until its next merge.
        $counted = RowCast::nullableInt($found['episodes_to_review'] ?? null) !== null;

        return Result::successWithNullableObject(new MetadataProviderEpisodeState(
            RowCast::string($found['title_path'] ?? null),
            RowCast::string($found['episode_order'] ?? null),
            RowCast::string($found['episode_order_name'] ?? null),
            RowCast::string($found['episode_order_source'] ?? null),
            RowCast::int($found['episode_order_fell_back'] ?? null) === 1,
            $offered,
            RowCast::string($found['episodes_fetched_at'] ?? null),
            RowCast::string($found['episodes_failure'] ?? null),
            $counted ? RowCast::int($found['episodes_at_number'] ?? null) : 0,
            $counted ? RowCast::int($found['episodes_at_another'] ?? null) : 0,
            $counted ? RowCast::int($found['episodes_without_match'] ?? null) : 0,
            RowCast::int($found['episodes_to_review'] ?? null),
            RowCast::string($found['episode_order_request'] ?? null),
        ), MetadataProviderEpisodeState::class, 'Episode panel state read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes one title's list, replacing its rows and its episode columns.
     *
     * @param array<int, true> $changed The titles whose stored list changed, which this adds to.
     * @return Result<never>|null A failure, or null on success.
     */
    private function writeList(MetadataProviderEpisodeWrite $write, string $now, array &$changed): ?Result
    {
        $list = $write->list;
        if ($list === null) {
            return null;
        }
        $stored = $this->storedList($write->mediaTitleId, $write->connectionId);
        if ($stored instanceof Result) {
            return $stored;
        }
        $plots = $this->internPlots($list);
        if ($plots instanceof Result) {
            return $plots;
        }
        if ($stored !== self::listOf($list, $plots)) {
            $changed[$write->mediaTitleId] = true;
        }
        $seasons = array_map(static fn(MetadataProviderSeason $season): array => self::seasonBindings($season, $plots), $list->seasons);
        $episodes = array_map(static fn(MetadataProviderEpisode $episode): array => self::episodeBindings($episode, $plots), $list->episodes);
        $columns = self::columnBindings($write, $list);
        // A recheck writes nothing where every row and column already holds the answer, so the
        // fetch times and the episode map stay as they are.
        if ($write->recheck && !isset($changed[$write->mediaTitleId])) {
            $whole = $this->holdsWholeList($write->mediaTitleId, $write->connectionId, $seasons, $episodes, $columns);
            if ($whole instanceof Result) {
                return $whole;
            }
            if ($whole) {
                return null;
            }
        }
        $deleted = $this->deleteRows($write->mediaTitleId, $write->connectionId);
        if ($deleted instanceof Result) {
            return $deleted;
        }
        $base = self::pairBindings($write->mediaTitleId, $write->connectionId) + [
            ':service' => [$write->service, SQLITE3_TEXT],
            ':now'     => [$now, SQLITE3_TEXT],
        ];
        foreach ($seasons as $season) {
            $saved = $this->runner->execute(
                'INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, name, air_date, episode_count, poster_path, summary_id, rating_tmdb, fetched_at, created_at, updated_at)
                 VALUES (:media_title_id, :connection_id, :service, :season_number, :name, :air_date, :episode_count, :poster_path, :summary_id, :rating_tmdb, :now, :now, :now)',
                $base + $season,
                'metadata provider season write',
                LogCategory::forClass(self::class),
            );
            if ($saved->isFailure()) {
                return $saved;
            }
        }
        foreach ($episodes as $episode) {
            $saved = $this->runner->execute(
                'INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, position, absolute_number,
                        provider_id, name, air_date, duration, still_path, summary_id, directors_json, writers_json,
                        finale_kind, production_code, rating_tmdb, vote_count, airs_before_season, airs_before_episode, airs_after_season, is_movie,
                        fetched_at, created_at, updated_at)
                 VALUES (:media_title_id, :connection_id, :service, :season_number, :episode_number, :position, :absolute_number,
                        :provider_id, :name, :air_date, :duration, :still_path, :summary_id, :directors_json, :writers_json,
                        :finale_kind, :production_code, :rating_tmdb, :vote_count, :airs_before_season, :airs_before_episode, :airs_after_season, :is_movie,
                        :now, :now, :now)',
                $base + $episode,
                'metadata provider episode write',
                LogCategory::forClass(self::class),
            );
            if ($saved->isFailure()) {
                return $saved;
            }
        }

        $columns = $this->runner->execute(
            /* sql-identifier: UsualEpisodeLength::storedSql() is literal SQL over two literal columns */
            'UPDATE metadataprovider_titles SET episode_order = :episode_order, episode_order_name = :episode_order_name,
                    episode_order_request = :episode_order_request, episode_order_source = :episode_order_source,
                    episode_order_fell_back = :episode_order_fell_back, episode_orders_json = :episode_orders_json,
                    episodes_asked_language = :episodes_asked_language, episodes_own_key = :episodes_own_key,
                    episodes_fetched_at = :now, episodes_failure = NULL, updated_at = :now,
                    duration = coalesce(' . UsualEpisodeLength::storedSql('metadataprovider_titles.media_title_id', 'metadataprovider_titles.connection_id') . ', duration)
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            self::pairBindings($write->mediaTitleId, $write->connectionId) + $columns + [':now' => [$now, SQLITE3_TEXT]],
            'metadata provider episode columns',
            LogCategory::forClass(self::class),
        );
        $columns = $columns->isFailure() ? $columns : $this->forgetMap($write->mediaTitleId, $write->connectionId);

        return $columns->isFailure() ? $columns : null;
    }

    /**
     * The bindings of a season's row, each named for its column.
     *
     * @param array<string, int> $plots
     * @return array<string, array{0: float|int|string|null, 1: int}>
     */
    private static function seasonBindings(MetadataProviderSeason $season, array $plots): array
    {
        return [
            ':season_number' => [$season->number, SQLITE3_INTEGER],
            ':name'          => self::text($season->name),
            ':air_date'      => self::text($season->airDate),
            ':episode_count' => $season->episodeCount === null ? [null, SQLITE3_NULL] : [$season->episodeCount, SQLITE3_INTEGER],
            ':poster_path'   => self::text($season->posterPath),
            ':summary_id'    => self::plotId($season->overview, $plots),
            ':rating_tmdb'   => $season->rating === null ? [null, SQLITE3_NULL] : [$season->rating, SQLITE3_FLOAT],
        ];
    }

    /**
     * The bindings of an episode's row, each named for its column.
     *
     * @param array<string, int> $plots
     * @return array<string, array{0: float|int|string|null, 1: int}>
     */
    private static function episodeBindings(MetadataProviderEpisode $episode, array $plots): array
    {
        return [
            ':season_number'   => [$episode->seasonNumber, SQLITE3_INTEGER],
            ':episode_number'  => [$episode->episodeNumber, SQLITE3_INTEGER],
            ':position'        => [$episode->position, SQLITE3_INTEGER],
            ':absolute_number' => $episode->absoluteNumber === null ? [null, SQLITE3_NULL] : [$episode->absoluteNumber, SQLITE3_INTEGER],
            ':provider_id'     => self::text($episode->providerId),
            ':name'            => self::text($episode->name),
            ':air_date'        => self::text($episode->airDate),
            ':duration'        => $episode->durationSeconds === null ? [null, SQLITE3_NULL] : [$episode->durationSeconds, SQLITE3_FLOAT],
            ':still_path'      => self::text($episode->stillPath),
            ':summary_id'      => self::plotId($episode->overview, $plots),
            ':directors_json'  => self::names($episode->directors),
            ':writers_json'    => self::names($episode->writers),
        ] + self::factBindings($episode->facts);
    }

    /**
     * The bindings of the title row's episode columns a list sets, each named for its column.
     *
     * @return array<string, array{0: int|string|null, 1: int}>
     */
    private static function columnBindings(MetadataProviderEpisodeWrite $write, MetadataProviderEpisodeList $list): array
    {
        return [
            ':episode_order'           => [$list->order->order->value, SQLITE3_TEXT],
            ':episode_order_name'      => self::text($list->order->name),
            ':episode_order_request'   => [$write->resolved->requestKey(), SQLITE3_TEXT],
            ':episode_order_source'    => [$write->resolved->source->value, SQLITE3_TEXT],
            ':episode_order_fell_back' => [$write->fellBack ? 1 : 0, SQLITE3_INTEGER],
            ':episode_orders_json'     => self::offered($write->offered),
            ':episodes_asked_language' => [$write->language, SQLITE3_TEXT],
            ':episodes_own_key'        => [$write->ownKey ? 1 : 0, SQLITE3_INTEGER],
        ];
    }

    /**
     * Whether the stored seasons, episodes, and episode columns of a title hold exactly the rows
     * and values a write of these bindings would set, with no failure stored.
     *
     * @param list<array<string, array{0: float|int|string|null, 1: int}>> $seasons
     * @param list<array<string, array{0: float|int|string|null, 1: int}>> $episodes
     * @param array<string, array{0: int|string|null, 1: int}> $columns
     * @return Result<never>|bool a failure, or the answer
     */
    private function holdsWholeList(int $titleId, int $connectionId, array $seasons, array $episodes, array $columns): Result|bool
    {
        $pair = self::pairBindings($titleId, $connectionId);
        $where = array_map(static fn(string $key): string => substr($key, 1) . ' IS ' . $key, array_keys($columns));
        $title = $this->runner->fetchOne(
            /* sql-identifier: every column is a binding name of columnBindings(), which are literals */
            'SELECT 1 FROM metadataprovider_titles WHERE media_title_id = :media_title_id AND connection_id = :connection_id
                AND episodes_fetched_at IS NOT NULL AND episodes_failure IS NULL AND ' . implode(' AND ', $where),
            $pair + $columns,
            'metadata provider whole episode columns compare',
            LogCategory::forClass(self::class),
        );
        if ($title->isFailure() || $title->getValue() === null) {
            return $title->isFailure() ? $title : false;
        }
        foreach (['metadataprovider_volumes' => $seasons, 'metadataprovider_entries' => $episodes] as $table => $rows) {
            // An empty list compares by its count, which needs no column.
            $keys = $rows === [] ? [':media_title_id'] : array_keys($rows[0]);
            $stored = $this->runner->fetchAll(
                /* sql-identifier: the table is one of two literals and every column a binding name of the bindings above */
                'SELECT ' . implode(', ', array_map(static fn(string $key): string => substr($key, 1), $keys)) . ' FROM ' . $table . '
                  WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
                $pair,
                'metadata provider whole rows compare',
                LogCategory::forClass(self::class),
            );
            if ($stored->isFailure()) {
                return $stored;
            }
            $types = BoundRowCompare::columnTypes($rows);
            $held = self::sortedRows(array_map(static fn(array $row): array => array_values(array_map(
                static fn(string $key): float|int|string|null => BoundRowCompare::typed($row[substr($key, 1)] ?? null, $types[$key] ?? SQLITE3_TEXT),
                $keys,
            )), $stored->getValue()));
            $wanted = self::sortedRows(array_map(static fn(array $row): array => array_values(array_map(
                static fn(string $key): float|int|string|null => BoundRowCompare::typed($row[$key][0], $types[$key] ?? SQLITE3_TEXT),
                $keys,
            )), $rows));
            if ($held !== $wanted) {
                return false;
            }
        }

        return true;
    }

    /**
     * The bindings of an episode's facts, each null where the provider answered none.
     *
     * @return array<string, array{0: float|int|string|null, 1: int}>
     */
    private static function factBindings(MetadataProviderEpisodeFacts $facts): array
    {
        $number = static fn(?int $value): array => $value === null ? [null, SQLITE3_NULL] : [$value, SQLITE3_INTEGER];

        return [
            ':finale_kind'         => $number($facts->finale?->value),
            ':production_code'     => self::text($facts->productionCode),
            ':rating_tmdb'         => $facts->rating === null ? [null, SQLITE3_NULL] : [$facts->rating, SQLITE3_FLOAT],
            ':vote_count'          => $number($facts->voteCount),
            ':airs_before_season'  => $number($facts->airsBeforeSeason),
            ':airs_before_episode' => $number($facts->airsBeforeEpisode),
            ':airs_after_season'   => $number($facts->airsAfterSeason),
            ':is_movie'            => $facts->isMovie === null ? [null, SQLITE3_NULL] : [$facts->isMovie ? 1 : 0, SQLITE3_INTEGER],
        ];
    }

    /**
     * A title's stored order, seasons and episodes for a connection in the shape
     * {@see listOf()} gives a fetched list, or null when its episodes were never fetched.
     *
     * @return Result<never>|array{order: list<string|null>, seasons: list<string>, episodes: list<string>}|null
     */
    private function storedList(int $titleId, int $connectionId): Result|array|null
    {
        $bindings = self::pairBindings($titleId, $connectionId);
        $title = $this->runner->fetchOne(
            'SELECT episode_order, episode_order_name FROM metadataprovider_titles
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id AND episodes_fetched_at IS NOT NULL',
            $bindings,
            'metadata provider stored episode order',
            LogCategory::forClass(self::class),
        );
        if ($title->isFailure()) {
            return $title;
        }
        $order = $title->getValue();
        if ($order === null) {
            return null;
        }
        $seasons = $this->runner->fetchAll(
            'SELECT season_number, name, air_date, episode_count, poster_path, summary_id FROM metadataprovider_volumes
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            $bindings,
            'metadata provider stored seasons',
            LogCategory::forClass(self::class),
        );
        if ($seasons->isFailure()) {
            return $seasons;
        }
        $episodes = $this->runner->fetchAll(
            'SELECT season_number, episode_number, position, absolute_number, provider_id, name, air_date, duration, still_path,
                    summary_id, directors_json, writers_json
               FROM metadataprovider_entries WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            $bindings,
            'metadata provider stored episodes',
            LogCategory::forClass(self::class),
        );
        if ($episodes->isFailure()) {
            return $episodes;
        }

        return [
            'order'    => [RowCast::nullableString($order['episode_order'] ?? null), RowCast::nullableString($order['episode_order_name'] ?? null)],
            'seasons'  => self::sortedRows(array_map(static fn(array $row): array => [
                RowCast::int($row['season_number'] ?? null),
                RowCast::nullableString($row['name'] ?? null),
                RowCast::nullableString($row['air_date'] ?? null),
                RowCast::nullableInt($row['episode_count'] ?? null),
                RowCast::nullableString($row['poster_path'] ?? null),
                RowCast::nullableInt($row['summary_id'] ?? null),
            ], $seasons->getValue())),
            'episodes' => self::sortedRows(array_map(static fn(array $row): array => [
                RowCast::int($row['season_number'] ?? null),
                RowCast::int($row['episode_number'] ?? null),
                RowCast::int($row['position'] ?? null),
                RowCast::nullableInt($row['absolute_number'] ?? null),
                RowCast::nullableString($row['provider_id'] ?? null),
                RowCast::nullableString($row['name'] ?? null),
                RowCast::nullableString($row['air_date'] ?? null),
                RowCast::nullableFloat($row['duration'] ?? null),
                RowCast::nullableString($row['still_path'] ?? null),
                RowCast::nullableInt($row['summary_id'] ?? null),
                RowCast::nullableString($row['directors_json'] ?? null),
                RowCast::nullableString($row['writers_json'] ?? null),
            ], $episodes->getValue())),
        ];
    }

    /**
     * A fetched list in the shape its rows are stored in, each value as {@see writeList()}
     * binds it, so a list equal to the stored one is the same answer. A season's rating and an
     * episode's facts are left out, because nothing the episode map or the merge reads changes
     * with them.
     *
     * @param array<string, int> $plots The shared string id of each plot.
     * @return array{order: list<string|null>, seasons: list<string>, episodes: list<string>}
     */
    private static function listOf(MetadataProviderEpisodeList $list, array $plots): array
    {
        return [
            'order'    => [$list->order->order->value, self::text($list->order->name)[0]],
            'seasons'  => self::sortedRows(array_map(static fn(MetadataProviderSeason $season): array => [
                $season->number,
                self::text($season->name)[0],
                self::text($season->airDate)[0],
                $season->episodeCount,
                self::text($season->posterPath)[0],
                self::plotId($season->overview, $plots)[0],
            ], $list->seasons)),
            'episodes' => self::sortedRows(array_map(static fn(MetadataProviderEpisode $episode): array => [
                $episode->seasonNumber,
                $episode->episodeNumber,
                $episode->position,
                $episode->absoluteNumber,
                self::text($episode->providerId)[0],
                self::text($episode->name)[0],
                self::text($episode->airDate)[0],
                $episode->durationSeconds,
                self::text($episode->stillPath)[0],
                self::plotId($episode->overview, $plots)[0],
                self::names($episode->directors)[0],
                self::names($episode->writers)[0],
            ], $list->episodes)),
        ];
    }

    /**
     * Interns a list's plots, inside the caller's transaction.
     *
     * @return Result<never>|array<string, int> A failure, or the shared string id of each plot.
     */
    private function internPlots(MetadataProviderEpisodeList $list): Result|array
    {
        $plots = [];
        foreach ([...$list->seasons, ...$list->episodes] as $item) {
            $plot = trim($item->overview);
            if ($plot === '' || isset($plots[$plot])) {
                continue;
            }
            $id = SharedStrings::intern($this->runner, SharedStrings::KIND_OVERVIEW, $plot);
            if ($id->isFailure()) {
                return $id;
            }
            $plots[$plot] = (int) $id->getValue();
        }

        return $plots;
    }

    /**
     * @param array<string, int> $plots
     * @return array{0: int|null, 1: int}
     */
    private static function plotId(string $overview, array $plots): array
    {
        $id = $plots[trim($overview)] ?? null;

        return [$id, $id === null ? SQLITE3_NULL : SQLITE3_INTEGER];
    }

    /**
     * @param list<string> $names
     * @return array{0: string|null, 1: int}
     */
    private static function names(array $names): array
    {
        return $names === [] ? [null, SQLITE3_NULL] : self::text(Json::encodeValue($names));
    }

    /**
     * Rows as JSON text in sorted order, so two lists compare whatever order they came in.
     *
     * @param list<list<int|float|string|null>> $rows
     * @return list<string>
     */
    private static function sortedRows(array $rows): array
    {
        $encoded = array_map(static fn(array $row): string => Json::encodeValue($row) ?? '', $rows);
        sort($encoded);

        return $encoded;
    }

    /**
     * Records a failed fetch, keeping the stored rows while they hold the order asked for and are
     * young enough, and deleting them otherwise. Rows with no request are ones a migration marked
     * for a refetch, which a failure keeps too, still marked.
     *
     * @param list<int> $owed The titles owed a merge, which a delete adds to.
     * @return Result<never>|null A failure, or null on success.
     */
    private function writeFailure(MetadataProviderEpisodeWrite $write, string $now, string $keepAfter, array &$owed): ?Result
    {
        $bindings = self::pairBindings($write->mediaTitleId, $write->connectionId);
        $stored = $this->runner->fetchOne(
            'SELECT episode_order_request, episodes_fetched_at FROM metadataprovider_titles
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            $bindings,
            'metadata provider stored episode order',
            LogCategory::forClass(self::class),
        );
        if ($stored->isFailure()) {
            return $stored;
        }
        $row = $stored->getValue() ?? [];
        $request = RowCast::nullableString($row['episode_order_request'] ?? null);
        $keep = ($request === null || $request === $write->resolved->requestKey())
            && RowCast::string($row['episodes_fetched_at'] ?? null) >= $keepAfter;
        if (!$keep) {
            $deleted = $this->deleteRows($write->mediaTitleId, $write->connectionId);
            if ($deleted instanceof Result) {
                return $deleted;
            }
            if ($deleted) {
                $owed[] = $write->mediaTitleId;
            }
        }
        $columns = $this->runner->execute(
            $keep
                ? 'UPDATE metadataprovider_titles SET episodes_failure = :failure, episode_orders_json = :episode_orders_json, updated_at = :now
                    WHERE media_title_id = :media_title_id AND connection_id = :connection_id'
                : 'UPDATE metadataprovider_titles SET episode_order = NULL, episode_order_name = NULL, episode_order_request = NULL,
                          episode_order_source = :episode_order_source, episode_order_fell_back = 0,
                          episode_orders_json = :episode_orders_json, episodes_fetched_at = NULL, episodes_failure = :failure, ' . self::ASKED_RESET . ', updated_at = :now
                    WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            $bindings + [
                ':failure'             => [$write->failure ?? 'The episode fetch failed.', SQLITE3_TEXT],
                ':episode_orders_json' => self::offered($write->offered),
                ':now'                 => [$now, SQLITE3_TEXT],
            ] + ($keep ? [] : [':episode_order_source' => [$write->resolved->source->value, SQLITE3_TEXT]]),
            'metadata provider episode failure',
            LogCategory::forClass(self::class),
        );
        if (!$keep && !$columns->isFailure()) {
            $columns = $this->forgetMap($write->mediaTitleId, $write->connectionId);
        }

        return $columns->isFailure() ? $columns : null;
    }

    /**
     * Owes the title's episode map a rebuild for the connection, which counts its files in the
     * order again, by forgetting what the map worked out for the provider row.
     *
     * @return Result<int>
     */
    private function forgetMap(int $titleId, int $connectionId): Result
    {
        return $this->runner->execute(
            EpisodeMapTitles::FORGET_OF_PAIR,
            self::pairBindings($titleId, $connectionId),
            'metadata provider episode map forget',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes one title's seasons and episodes for a connection.
     *
     * @return Result<never>|bool A failure, or whether any row went.
     */
    private function deleteRows(int $titleId, int $connectionId): Result|bool
    {
        $any = false;
        foreach (['metadataprovider_entries', 'metadataprovider_volumes'] as $table) {
            $deleted = $this->runner->execute(
                /* sql-identifier: the table names are literals in this loop */
                'DELETE FROM ' . $table . ' WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
                self::pairBindings($titleId, $connectionId),
                'metadata provider episode rows delete',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $any = $any || $deleted->getValue() > 0;
        }

        return $any;
    }

    /** @return array<string, array{0: int, 1: int}> */
    private static function pairBindings(int $titleId, int $connectionId): array
    {
        return [
            ':media_title_id' => [$titleId, SQLITE3_INTEGER],
            ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
        ];
    }

    /**
     * @param list<MetadataProviderEpisodeOrder> $offered
     * @return array{0: string|null, 1: int}
     */
    private static function offered(array $offered): array
    {
        return $offered === []
            ? [null, SQLITE3_NULL]
            : [Json::encodeValue(array_map(static fn(MetadataProviderEpisodeOrder $order): array => $order->toArray(), $offered)), SQLITE3_TEXT];
    }

    /** @return array{0: string|null, 1: int} */
    private static function text(?string $value): array
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? [null, SQLITE3_NULL] : [$value, SQLITE3_TEXT];
    }
}

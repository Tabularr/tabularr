<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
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
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * Reads and writes `metadataprovider_episode_orders`, the orders a provider offers for a series and
 * how the files fit each. See docs/METADATA_PROVIDERS.md "How the files fit an order".
 */
class EpisodeOrderRepository
{
    /** A series of the connection whose record the provider answered, which Fetch Other Orders may ask for. */
    private const string OWED_SERIES = "p.connection_id = :connection_id AND mt.kind = :kind AND p.provider_id <> '' AND p.fetched_at IS NOT NULL";

    /** One of the series' orders failed and is asked for again, now or after its wait. */
    private const string FAILED_ORDER_WAITS = "EXISTS (SELECT 1 FROM metadataprovider_episode_orders o WHERE o.media_title_id = p.media_title_id AND o.connection_id = p.connection_id
        AND o.failure IS NOT NULL AND o.failure <> '' AND o.failures < :limit_failures)";

    /** One of the series' orders failed and its wait is over. */
    private const string FAILED_ORDER_DUE = "EXISTS (SELECT 1 FROM metadataprovider_episode_orders o WHERE o.media_title_id = p.media_title_id AND o.connection_id = p.connection_id
        AND o.failure IS NOT NULL AND o.failure <> '' AND o.failures < :limit_failures AND (o.next_try_at IS NULL OR o.next_try_at <= :now OR o.next_try_at > :farthest))";

    private const string COLUMNS = 'o.id, o.media_title_id, o.connection_id, o.service, o.episode_order, o.order_id, o.name, o.seasons_json,
                    o.at_number, o.at_another, o.at_special, o.needs_review, o.without_match, o.newest_fits, o.failure, o.failures, o.next_try_at';

    /**
     * The start of the condition that a media server in use lists the order for the series, as
     * Plex, Jellyfin, and Emby list the orders they offer for a show. {@see serverOffers()} ends it
     * with how the server's entry names an order of the provider.
     */
    private const string SERVER_LISTS = "EXISTS (SELECT 1 FROM mediaserver_titles x, json_each(x.remote_episode_orders_json) j
                    WHERE x.media_title_id = o.media_title_id AND x.remote_episode_orders_json IS NOT NULL AND x.matched_another_work = 0
                      AND +x.connection_id IN " . ConnectionInUseSql::IN_USE_IDS . ' AND ';

    /** A TMDB order is listed by its group's id, or `aired` for TMDB's own seasons, in the entry's `tmdb`. */
    private const string TMDB_LISTED = "json_extract(j.value, '$.tmdb') = CASE o.order_id WHEN '' THEN o.episode_order ELSE o.order_id END)";

    /**
     * A TVDB order is listed by the id Plex gives it, which `ServerShow::orderIdOf()` names, or by
     * its season type in the entry's `tvdb`, as Jellyfin and Emby list it, and TVDB's named
     * alternates have neither.
     */
    private const string TVDB_LISTED = "o.order_id = '' AND (json_extract(j.value, '$.id') = CASE o.episode_order WHEN 'aired' THEN 'tvdbAiring' WHEN 'dvd' THEN 'tvdbDvd' WHEN 'absolute' THEN 'tvdbAbsolute' END
                      OR json_extract(j.value, '$.tvdb') = o.episode_order))";

    /** An order that answered holds a season, and one that only ever failed holds none. */
    private const string ANSWERED = "o.seasons_json <> '{}'";

    /** A title row whose files do not all stand at their own numbers in the Aired order. */
    public const string NOT_FITTING = 'p.episodes_fetched_at IS NOT NULL AND EXISTS (SELECT 1 FROM ' . EpisodeMapTitles::TABLE . " _nfm WHERE _nfm.provider_title_id = p.id
                AND _nfm.episodes_fit IS NOT NULL AND NOT (p.episode_order = 'aired' AND _nfm.episodes_fit = 1)
                AND _nfm.episodes_at_number + _nfm.episodes_at_another + _nfm.episodes_without_match + COALESCE(_nfm.episodes_to_review, 0) > 0)";

    /** A title row with an order whose wait after a failure is over. */
    private const string ORDER_DUE = "EXISTS (SELECT 1 FROM metadataprovider_episode_orders o WHERE o.media_title_id = p.media_title_id AND o.connection_id = p.connection_id
                    AND o.failure IS NOT NULL AND o.failures < :limit AND (o.next_try_at <= :now OR o.next_try_at > :set_back))";

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The series among these whose files do not all stand at their own numbers in the provider's
     * Aired order, which are those whose other orders are worth a request.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function notFittingAired(array $titleIds, int $connectionId): Result
    {
        return $this->titles($titleIds, $connectionId, '');
    }

    /**
     * The series of a connection whose orders were never fetched or expired, or one of whose orders
     * failed and is due to be asked again, with the provider's ID of each, a page at a time after
     * the title `$after`, for Fetch Other Orders over the library. A series whose record the
     * provider has not answered yet is left to the next scan.
     *
     * @return Result<array<int, string>> The provider's ID of each series, keyed by title.
     */
    public function seriesWithoutLists(int $connectionId, int $after, int $limit): Result
    {
        /* sql-identifier: the clauses are constants of this class */
        $rows = $this->runner->fetchAll(
            'SELECT p.media_title_id, p.provider_id FROM metadataprovider_titles p JOIN media_titles mt ON mt.id = p.media_title_id
              WHERE ' . self::OWED_SERIES . ' AND (p.episode_lists_fetched_at IS NULL OR ' . self::FAILED_ORDER_DUE . ') AND p.media_title_id > :after
              ORDER BY p.media_title_id LIMIT :limit',
            $this->failedOrderBindings($connectionId) + [
                ':after' => [$after, SQLITE3_INTEGER],
                ':limit' => [$limit, SQLITE3_INTEGER],
            ],
            'series whose orders were never fetched',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $series = [];
        foreach ($rows->getValue() as $row) {
            $series[RowCast::int($row['media_title_id'] ?? null)] = RowCast::string($row['provider_id'] ?? null);
        }

        return Result::successWithArray($series, 'Series read.', LogLevel::Debug);
    }

    /**
     * How many series of a connection {@see seriesWithoutLists()} pages through.
     *
     * @return Result<int>
     */
    public function countSeriesWithoutLists(int $connectionId): Result
    {
        /* sql-identifier: the clauses are constants of this class */
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM metadataprovider_titles p JOIN media_titles mt ON mt.id = p.media_title_id
              WHERE ' . self::OWED_SERIES . ' AND (p.episode_lists_fetched_at IS NULL OR ' . self::FAILED_ORDER_DUE . ')',
            $this->failedOrderBindings($connectionId),
            'series whose orders were never fetched',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many series of a connection still wait for an answer from the provider: those whose
     * orders were never kept, and those with an order that failed and is asked again, now or after
     * its wait. An order that failed as often as Tabularr asks waits for nothing more.
     *
     * @return Result<int>
     */
    public function countSeriesAwaitingAnswers(int $connectionId): Result
    {
        /* sql-identifier: the clauses are constants of this class */
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM metadataprovider_titles p JOIN media_titles mt ON mt.id = p.media_title_id
              WHERE ' . self::OWED_SERIES . ' AND (p.episode_lists_fetched_at IS NULL OR ' . self::FAILED_ORDER_WAITS . ')',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':kind'          => [MediaKind::Series->titleKind(), SQLITE3_TEXT],
                ':limit_failures' => [SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT, SQLITE3_INTEGER],
            ],
            'series that wait for an answer',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Marks a series whose record the provider says it does not hold as answered, because there
     * are no orders of it to fetch, so Fetch Other Orders does not ask for it again.
     *
     * @return Result<int> how many rows changed
     */
    public function markRecordGone(int $titleId, int $connectionId): Result
    {
        return $this->runner->execute(
            'UPDATE metadataprovider_titles SET episode_lists_fetched_at = :now WHERE media_title_id = :media_title_id AND connection_id = :connection_id AND episode_lists_fetched_at IS NULL',
            [':now' => [DbClock::now(), SQLITE3_TEXT], ':media_title_id' => [$titleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'series whose record is gone',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The bindings of {@see OWED_SERIES} and {@see FAILED_ORDER_DUE}. A wait farther ahead than
     * any a failure sets was set while the clock ran ahead, and is over, as
     * {@see StoredEpisodeOrder::waits()} says.
     *
     * @return array<string, array{0: int|string, 1: int}>
     */
    private function failedOrderBindings(int $connectionId): array
    {
        $now = time();

        return [
            ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
            ':kind'           => [MediaKind::Series->titleKind(), SQLITE3_TEXT],
            ':limit_failures' => [SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT, SQLITE3_INTEGER],
            ':now'            => [DbClock::fromTimestamp($now), SQLITE3_TEXT],
            ':farthest'       => [DbClock::fromTimestamp($now + MetadataProviderOwedFetchRepository::longestWaitSeconds()), SQLITE3_TEXT],
        ];
    }

    /**
     * Of these series, those whose orders were asked for and have not expired since, whether or not
     * their files fit.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function listsFetched(array $titleIds, int $connectionId): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series given.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('p.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the in-list is placeholders */
        $rows = $this->runner->fetchColumnList(
            'SELECT p.media_title_id FROM metadataprovider_titles p WHERE ' . $in->sql . ' AND p.connection_id = :connection_id AND p.episode_lists_fetched_at IS NOT NULL ORDER BY p.media_title_id',
            $in->bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'series whose orders were fetched',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(RowCast::int(...), $rows->getValue()), 'Series read.', LogLevel::Debug);
    }

    /**
     * Of these series, those that do not fit and whose other orders were never asked for.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function neverFetched(array $titleIds, int $connectionId): Result
    {
        return $this->titles($titleIds, $connectionId, ' AND p.episode_lists_fetched_at IS NULL');
    }

    /**
     * Of these series, those that do not fit and whose other orders were never asked for or failed
     * and have waited.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function due(array $titleIds, int $connectionId): Result
    {
        return $this->titles($titleIds, $connectionId, ' AND (p.episode_lists_fetched_at IS NULL OR ' . self::ORDER_DUE . ')', self::dueBindings());
    }

    /**
     * Of these series, those that a media server in use shows in an order of the provider other than
     * Aired that is not held yet for the connection, each with the orders the servers show, which a
     * pass fetches whether or not the files fit Aired. A server item that matched another work shows
     * nothing of the series.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, ShownOrders>>
     */
    public function shownUnheld(array $titleIds, int $connectionId, ExternalIdScheme $scheme): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series given.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('x.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the in-list is placeholders, the rest literals of this class */
        $rows = $this->runner->fetchAll(
            "SELECT x.media_title_id, x.remote_episode_order AS shown, COALESCE(json_extract(j.value, '$.tmdb'), '') AS tmdb,
                    COALESCE(json_extract(j.value, '$.tvdb'), '') AS tvdb, COALESCE(json_extract(j.value, '$.tmdbGroup'), '') AS tmdb_group
               FROM mediaserver_titles x
               LEFT JOIN json_each(x.remote_episode_orders_json) j ON json_extract(j.value, '$.id') = x.remote_episode_order
              WHERE " . $in->sql . " AND x.matched_another_work = 0 AND COALESCE(x.remote_episode_order, '') <> ''
                AND " . ConnectionInUseSql::predicate('x.connection_id') . '
              ORDER BY x.media_title_id, x.connection_id',
            $in->bindings,
            'orders the media servers show',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        /** @var array<int, list<array{order: string, id: string|null}>> $shown */
        $shown = [];
        foreach ($rows->getValue() as $row) {
            $orders = ShownOrders::ofServer($scheme, RowCast::string($row['shown'] ?? null), RowCast::string($row['tmdb'] ?? null), RowCast::string($row['tvdb'] ?? null), RowCast::string($row['tmdb_group'] ?? null));
            if ($orders !== []) {
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                $shown[$titleId] = [...$shown[$titleId] ?? [], ...$orders];
            }
        }
        if ($shown === []) {
            return Result::successWithArray([], 'No server shows an order of the provider.', LogLevel::Debug);
        }
        $held = SqlFragment::inList('o.media_title_id', array_keys($shown), new SqlPlaceholderAllocator());
        $stored = $this->read(
            'SELECT ' . self::COLUMNS . ' FROM metadataprovider_episode_orders o WHERE ' . $held->sql . ' AND o.connection_id = :connection_id ORDER BY o.id',
            $held->bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
        );
        if ($stored->isFailure()) {
            return $stored;
        }
        $byTitle = [];
        foreach ($stored->getValue() as $order) {
            $byTitle[$order->mediaTitleId][] = $order;
        }
        $now = DbClock::now();
        $unheld = [];
        foreach ($shown as $titleId => $orders) {
            $one = new ShownOrders($orders);
            if ($one->lacksAny($byTitle[$titleId] ?? [], $now)) {
                $unheld[$titleId] = $one;
            }
        }

        return Result::successWithArray($unheld, 'Orders the servers show read.', LogLevel::Debug);
    }

    /**
     * Every series of a connection that does not fit and has an order whose wait after a failure is
     * over.
     *
     * @return Result<list<int>>
     */
    public function retriesDue(int $connectionId): Result
    {
        /* sql-identifier: the conditions are literals of this class */
        $rows = $this->runner->fetchColumnList(
            /* bulk-read-allow: one int per series with a failed order */
            'SELECT p.media_title_id FROM metadataprovider_titles p WHERE p.connection_id = :connection_id AND ' . self::NOT_FITTING . ' AND ' . self::ORDER_DUE . ' ORDER BY p.media_title_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]] + self::dueBindings(),
            'series with an order to ask for again',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(RowCast::int(...), $rows->getValue()), 'Series read.', LogLevel::Debug);
    }

    /**
     * @param list<int> $titleIds
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<int>>
     */
    private function titles(array $titleIds, int $connectionId, string $condition, array $bindings = []): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series given.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('p.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the conditions are literals of this class */
        $rows = $this->runner->fetchColumnList(
            'SELECT p.media_title_id FROM metadataprovider_titles p
              WHERE ' . $in->sql . ' AND p.connection_id = :connection_id AND ' . self::NOT_FITTING . $condition . '
              ORDER BY p.media_title_id',
            $in->bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER]] + $bindings,
            'series with a file that is not at its own number in the aired order',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(RowCast::int(...), $rows->getValue()), 'Series read.', LogLevel::Debug);
    }

    /** @return array<string, array{0: mixed, 1: int}> */
    private static function dueBindings(): array
    {
        return [
            ':limit'    => [SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT, SQLITE3_INTEGER],
            ':now'      => [DbClock::now(), SQLITE3_TEXT],
            // A wait farther ahead than the longest a failure sets was set while the clock ran ahead.
            ':set_back' => [DbClock::fromTimestamp(time() + MetadataProviderOwedFetchRepository::longestWaitSeconds() + 60), SQLITE3_TEXT],
        ];
    }

    /**
     * One series' row as the episode order groups read it, with its TMDB provider id as
     * `tmdb_provider_id`, or null for a title that is no series with files.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function seriesRow(string $tmdb, string $tvdb, int $titleId): Result
    {
        /* sql-identifier: EpisodeOrderGrouping::sql() is literal SQL */
        return $this->runner->fetchOne(
            EpisodeOrderGrouping::sql(' AND mt.id = :title_id'),
            EpisodeOrderGrouping::bindings($tmdb, $tvdb) + [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'episode order series row',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Keeps what a provider answered for a series' orders, whose scores the caller reads again. An
     * order that answered replaces what is stored of it, one the provider no longer offers or holds
     * goes, and one that failed keeps what it has and waits, as an owed fetch does: for
     * {@see SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS}, four times longer after each
     * further failure. A recheck, which Deep Scan & Update runs, writes an order only where its
     * list differs from the stored one or the stored one failed, and moves the time the lists were
     * fetched only when none is stored, so lists that match leave every row as it was.
     *
     * An order other than Aired keeps the places of its episodes alone, because each episode's title
     * is that of the provider's episode Tabularr holds under its id, except an episode the order
     * lists that Tabularr holds no title of, such as one TheTVDB lists only in a DVD order, which
     * keeps its title and its date in the order.
     *
     * @return Result<null>
     */
    public function keep(int $titleId, int $connectionId, string $service, EpisodeOrderAnswers $answers, bool $recheck = false): Result
    {
        $titled = $this->titledEpisodes($titleId, $connectionId);
        if ($titled->isFailure()) {
            return $titled;
        }
        $held = $titled->getValue();
        // The Aired order of the same answer is stored with its titles.
        foreach ($answers->lists as $list) {
            foreach ($list->order->order === EpisodeOrder::Aired && $list->order->id === '' ? $list->episodes : [] as $episode) {
                $held += $episode->name !== '' ? [$episode->providerId => true] : [];
            }
        }
        $failure = null;
        $done = $this->transactions->runImmediate(function () use ($titleId, $connectionId, $service, $answers, $recheck, $held, &$failure): bool {
            $pair = [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]];
            $now = DbClock::now();
            $of = static fn(MetadataProviderEpisodeOrder $order): string => $order->order->value . ':' . $order->id;
            $steps = [[
                "DELETE FROM metadataprovider_episode_orders WHERE media_title_id = :media_title_id AND connection_id = :connection_id
                    AND (episode_order || ':' || order_id NOT IN (SELECT value FROM json_each(:offered)) OR episode_order || ':' || order_id IN (SELECT value FROM json_each(:gone)))",
                $pair + [
                    ':offered' => [Json::encodeValue(array_map($of, $answers->offered)) ?? '[]', SQLITE3_TEXT],
                    ':gone'    => [Json::encodeValue(array_map($of, $answers->gone)) ?? '[]', SQLITE3_TEXT],
                ],
            ]];
            foreach ($answers->lists as $list) {
                $members = EpisodeOrderMembers::of($list->order->order, $list->episodes);
                $steps[] = [
                    'INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, members_json, seasons_json, fetched_at, created_at, updated_at)
                     VALUES (:media_title_id, :connection_id, :service, :episode_order, :order_id, :name, :members, :seasons, :now, :now, :now)
                     ON CONFLICT (media_title_id, connection_id, episode_order, order_id) DO UPDATE SET name = excluded.name, members_json = excluded.members_json,
                        seasons_json = excluded.seasons_json, at_number = NULL, at_another = NULL, at_special = NULL, needs_review = NULL, without_match = NULL, newest_fits = NULL, score_key = NULL,
                        failure = NULL, failures = 0, next_try_at = NULL, fetched_at = excluded.fetched_at, updated_at = excluded.updated_at'
                        . ($recheck ? ' WHERE name IS NOT excluded.name OR members_json IS NOT excluded.members_json
                            OR seasons_json IS NOT excluded.seasons_json OR failure IS NOT NULL' : ''),
                    $pair + self::orderBindings($service, $list->order, $now) + [
                        ':members' => [$members->toJson($list->order->order === EpisodeOrder::Aired && $list->order->id === '', $held), SQLITE3_TEXT],
                        ':seasons' => [Json::encodeValue((object) $members->seasons()) ?? '{}', SQLITE3_TEXT],
                    ],
                ];
            }
            foreach ($answers->failed as ['order' => $order, 'reason' => $reason]) {
                $steps[] = [
                    "INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, members_json, seasons_json, failure, failures, next_try_at, fetched_at, created_at, updated_at)
                     VALUES (:media_title_id, :connection_id, :service, :episode_order, :order_id, :name, '[]', '{}', :failure, 1, datetime(:now, :retry_hours || :hours), :now, :now, :now)
                     ON CONFLICT (media_title_id, connection_id, episode_order, order_id) DO UPDATE SET failure = excluded.failure, failures = failures + 1,
                        next_try_at = datetime(:now, (:retry_hours << (2 * min(failures, 8))) || :hours), updated_at = excluded.updated_at",
                    $pair + self::orderBindings($service, $order, $now) + [
                        ':failure'     => [$reason, SQLITE3_TEXT],
                        ':retry_hours' => [SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS, SQLITE3_INTEGER],
                        ':hours'       => [' hours', SQLITE3_TEXT],
                    ],
                ];
            }
            if ($answers->complete) {
                $steps[] = [
                    'UPDATE metadataprovider_titles SET episode_lists_fetched_at = :now WHERE media_title_id = :media_title_id AND connection_id = :connection_id'
                        . ($recheck ? ' AND episode_lists_fetched_at IS NULL' : ''),
                    $pair + [':now' => [$now, SQLITE3_TEXT]],
                ];
            }
            foreach ($steps as [$sql, $bindings]) {
                /* sql-identifier: literal SQL of this method */
                $step = $this->runner->execute($sql, $bindings, 'episode orders write', LogCategory::forClass(self::class));
                if ($step->isFailure()) {
                    $failure = $step;

                    return false;
                }
            }

            return true;
        }, 'episode orders');
        if ($failure instanceof Result) {
            return Result::databaseFailure($failure->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return $done === true
            ? Result::success('Episode orders stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::databaseFailure('The episode orders were not stored.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids of the series' episodes of this connection that Tabularr holds with a title, as keys,
     * which PHP makes ints where an id is numeric.
     *
     * @return Result<array<array-key, true>>
     */
    private function titledEpisodes(int $titleId, int $connectionId): Result
    {
        $rows = $this->runner->fetchColumnList(
            'SELECT e.provider_id FROM metadataprovider_entries e
              WHERE e.media_title_id = :media_title_id AND e.connection_id = :connection_id AND LENGTH(e.provider_id) > 0 AND LENGTH(e.name) > 0',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'provider episodes held with a title',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure()
            ? Result::databaseFailure($rows->getMessage())->withCategory(LogCategory::forClass(self::class))
            : Result::successWithArray(array_fill_keys(array_map(RowCast::string(...), $rows->getValue()), true), '', LogLevel::Debug);
    }

    /** @return array<string, array{0: mixed, 1: int}> */
    private static function orderBindings(string $service, MetadataProviderEpisodeOrder $order, string $now): array
    {
        return [
            ':service'       => [$service, SQLITE3_TEXT],
            ':episode_order' => [$order->order->value, SQLITE3_TEXT],
            ':order_id'      => [$order->id, SQLITE3_TEXT],
            ':name'          => [$order->name, SQLITE3_TEXT],
            ':now'           => [$now, SQLITE3_TEXT],
        ];
    }

    /**
     * Every order stored of a series for one connection, those that only ever failed too.
     *
     * @return Result<list<StoredEpisodeOrder>>
     */
    public function storedFor(int $titleId, int $connectionId): Result
    {
        return $this->read(
            'SELECT ' . self::COLUMNS . ' FROM metadataprovider_episode_orders o WHERE o.media_title_id = :media_title_id AND o.connection_id = :connection_id ORDER BY o.id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
        );
    }

    /**
     * The orders of these series whose last fetch failed, by title.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<list<StoredEpisodeOrder>>
     */
    public function failedOf(array $titleIds, string $service): Result
    {
        $in = SqlFragment::inList('o.media_title_id', $titleIds, new SqlPlaceholderAllocator());

        return $this->read(
            'SELECT ' . self::COLUMNS . ' FROM metadataprovider_episode_orders o
              WHERE ' . $in->sql . ' AND o.service = :service AND o.failure IS NOT NULL
              ORDER BY o.media_title_id, o.id',
            $in->bindings + [':service' => [$service, SQLITE3_TEXT]],
        );
    }

    /**
     * The orders among these series whose counts were read from another episode map than the one
     * their title holds now.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<list<StoredEpisodeOrder>> By title.
     */
    public function unscored(array $titleIds): Result
    {
        $in = SqlFragment::inList('o.media_title_id', $titleIds, new SqlPlaceholderAllocator());

        return $this->read(
            'SELECT ' . self::COLUMNS . ', o.members_json, m.episode_map_key
               FROM metadataprovider_episode_orders o
               JOIN metadataprovider_titles p ON p.media_title_id = o.media_title_id AND p.connection_id = o.connection_id
               JOIN ' . EpisodeMapTitles::TABLE . ' m ON m.provider_title_id = p.id AND m.episode_map_key IS NOT NULL
              WHERE ' . $in->sql . ' AND o.score_key IS NOT m.episode_map_key AND ' . self::ANSWERED . '
              ORDER BY o.media_title_id, o.connection_id, o.id',
            $in->bindings,
        );
    }

    /**
     * Keeps the counts of several orders.
     *
     * @param list<array{order: StoredEpisodeOrder, score: EpisodeOrderScore}> $scores
     * @return Result<int>
     */
    public function saveScores(array $scores): Result
    {
        if ($scores === []) {
            return Result::successWithInt(0, 'No scores to keep.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $failure = null;
        $written = $this->transactions->runImmediate(function () use ($scores, &$failure): int|false {
            foreach ($scores as ['order' => $order, 'score' => $score]) {
                $saved = $this->runner->execute(
                    'UPDATE metadataprovider_episode_orders SET at_number = :same, at_another = :other, at_special = :specials, needs_review = :review,
                            without_match = :missing, newest_fits = :newest_fits, score_key = :score_key WHERE id = :id',
                    [
                        ':same'        => [$score->same, SQLITE3_INTEGER],
                        ':other'       => [$score->other, SQLITE3_INTEGER],
                        ':specials'    => [$score->specials, SQLITE3_INTEGER],
                        ':review'      => [$score->review, SQLITE3_INTEGER],
                        ':missing'     => [$score->missing, SQLITE3_INTEGER],
                        ':newest_fits' => $score->newestFits === null ? [null, SQLITE3_NULL] : [$score->newestFits ? 1 : 0, SQLITE3_INTEGER],
                        ':score_key'   => [$order->mapKey, SQLITE3_TEXT],
                        ':id'          => [$order->rowId, SQLITE3_INTEGER],
                    ],
                    'episode order score',
                    LogCategory::forClass(self::class),
                );
                if ($saved->isFailure()) {
                    $failure = $saved;

                    return false;
                }
            }

            return count($scores);
        }, 'episode order scores');
        if ($failure instanceof Result) {
            return $failure;
        }

        return is_int($written)
            ? Result::successWithInt($written, 'Episode order scores kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::databaseFailure('The episode order scores were not kept.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The orders of these series for one provider, the best fit first, with their members where
     * asked for. The most files at their own number come first, then an order a media server in use
     * lists for the series, so the order Tabularr suggests is one a person can also set in Plex, then
     * the fewest files to review or without a match, and then the aired order before the others, as
     * {@see StoredEpisodeOrder::byFit()} sorts orders counted now. `$scheme` is the provider's id
     * scheme, which says how a server names its orders.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<list<StoredEpisodeOrder>>
     */
    public function ordersOf(array $titleIds, string $service, bool $members = false, ExternalIdScheme $scheme = ExternalIdScheme::Tmdb): Result
    {
        $in = SqlFragment::inList('o.media_title_id', $titleIds, new SqlPlaceholderAllocator());

        return $this->read(
            'SELECT ' . self::COLUMNS . ', ' . self::serverOffers($scheme) . ' AS server_offers' . ($members ? ', o.members_json' : '') . "
               FROM metadataprovider_episode_orders o
              WHERE " . $in->sql . ' AND o.service = :service AND ' . self::ANSWERED . "
                AND o.connection_id = (SELECT MIN(x.connection_id) FROM metadataprovider_episode_orders x WHERE x.media_title_id = o.media_title_id AND x.service = o.service AND x.seasons_json <> '{}'
                                       AND " . MetadataProviderWinningRow::connectionIsOn('x.connection_id') . ")
              ORDER BY o.media_title_id, COALESCE(o.at_number, 0) DESC, server_offers DESC, COALESCE(o.needs_review, 0) + COALESCE(o.without_match, 0),
                       CASE o.episode_order WHEN 'aired' THEN 0 WHEN 'alternate' THEN 1 WHEN 'dvd' THEN 2 ELSE 3 END, o.id",
            $in->bindings + [':service' => [$service, SQLITE3_TEXT]],
        );
    }

    /**
     * The orders of these series for one provider with how their files fit each, from the same
     * connection {@see ordersOf()} reads, in the order they were stored, which
     * {@see \App\MetadataProvider\EpisodeOrderChain} reads to pass over a source's order that has
     * no file at its own number. It reads no member and asks no server, because the chain runs on
     * a page load.
     *
     * @param list<int> $titleIds
     * @return Result<list<StoredEpisodeOrder>>
     */
    public function countedOf(array $titleIds, string $service): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series given.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('o.media_title_id', $titleIds, new SqlPlaceholderAllocator());

        return $this->read(
            'SELECT ' . self::COLUMNS . "
               FROM metadataprovider_episode_orders o
              WHERE " . $in->sql . ' AND o.service = :service AND ' . self::ANSWERED . "
                AND o.connection_id = (SELECT MIN(x.connection_id) FROM metadataprovider_episode_orders x WHERE x.media_title_id = o.media_title_id AND x.service = o.service AND x.seasons_json <> '{}'
                                       AND " . MetadataProviderWinningRow::connectionIsOn('x.connection_id') . ')
              ORDER BY o.media_title_id, o.id',
            $in->bindings + [':service' => [$service, SQLITE3_TEXT]],
        );
    }

    /** 1 when a media server in use lists the order for the series, else 0, as SQL over `o`. */
    private static function serverOffers(ExternalIdScheme $scheme): string
    {
        return match ($scheme) {
            ExternalIdScheme::Tmdb => self::SERVER_LISTS . self::TMDB_LISTED,
            ExternalIdScheme::Tvdb => self::SERVER_LISTS . self::TVDB_LISTED,
            default                => '0',
        };
    }

    /**
     * Deletes the orders fetched before an instant, which TMDB's terms do not let it keep, and
     * forgets that they were fetched. TVDB's terms set no limit, but its orders live in the same
     * table and take the same rule.
     *
     * @return Result<int>
     */
    public function deleteFetchedBefore(string $cutoff): Result
    {
        $total = 0;
        $forgotten = $this->runner->execute(
            'UPDATE metadataprovider_titles SET episode_lists_fetched_at = NULL WHERE episode_lists_fetched_at < :cutoff',
            [':cutoff' => [$cutoff, SQLITE3_TEXT]],
            'expired episode order fetches',
            LogCategory::forClass(self::class),
        );
        if ($forgotten->isFailure()) {
            return $forgotten;
        }
        do {
            $deleted = $this->runner->execute(
                'DELETE FROM metadataprovider_episode_orders WHERE id IN (SELECT id FROM metadataprovider_episode_orders WHERE fetched_at < :cutoff LIMIT :limit)',
                [':cutoff' => [$cutoff, SQLITE3_TEXT], ':limit' => [SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK, SQLITE3_INTEGER]],
                'expired episode orders',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $total += $deleted->getValue();
        } while ($deleted->getValue() > 0);

        return Result::successWithInt($total, 'Expired episode orders deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<StoredEpisodeOrder>>
     */
    private function read(string $sql, array $bindings): Result
    {
        /* sql-identifier: each caller builds it of literals and placeholders */
        $rows = $this->runner->fetchAll($sql, $bindings, 'episode orders read', LogCategory::forClass(self::class));

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(StoredEpisodeOrder::fromRow(...), $rows->getValue()), 'Episode orders read.', LogLevel::Debug);
    }
}

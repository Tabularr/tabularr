<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * The requests media servers made of the metadata provider, in `runtime.mediaserver_provider_requests`,
 * for the Recent Requests list.
 *
 * The rows live in runtime.db, because the app produces them about itself and losing them loses no
 * configuration. Each insert keeps the newest {@see SettingsRegistry::PLEX_PROVIDER_REQUESTS_KEPT} of
 * its caller, so a refresh of a large library cannot grow the table without end, and a caller that
 * asks without end pushes out only its own rows and never those of a Plex Tabularr has a connection
 * to. A caller is one connected Plex, known by the address its request came from, or every other
 * caller together. {@see prune()}, which Prune History and Logs runs, deletes rows older than
 * {@see SettingsRegistry::PLEX_PROVIDER_REQUEST_DAYS}.
 */
class ProviderRequestLog
{
    private const int DAY = 86_400;

    /**
     * The names of other callers the Server filter lists, the ones that asked last. A caller can give
     * a new id with every request, so the kept rows may hold thousands of ids.
     */
    public const int SERVERS_LISTED = 50;

    /**
     * What {@see caller()} puts before the key of a connection and the ID a server gave from its
     * address. No ID a caller gives can start with it or hold its colon, because the provider keeps only
     * letters, digits, hyphens, and underscores of an ID.
     */
    public const string CONNECTION_CALLER = 'connection:';

    private readonly SqliteStatementRunner $runner;

    private readonly \Closure $now;

    /** @param (\Closure(): int)|null $now the Unix time, which a test sets */
    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
        ?\Closure $now = null,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->now = $now ?? static fn(): int => time();
    }

    /**
     * The caller {@see recentOutcomes()} counts a request under: the connection whose address the
     * request came from together with the ID the server gave, so two servers at one address are told
     * apart, or the ID alone for a request from no connection's address, which anyone who has the
     * provider's address can give.
     */
    public static function caller(string $connection, string $serverId): string
    {
        return $connection === '' ? $serverId : self::CONNECTION_CALLER . $connection . ':' . $serverId;
    }

    /**
     * Keeps one request, and drops the oldest of its caller's past the cap.
     *
     * @return Result<int>
     */
    public function record(ProviderRequest $request, int $kept = SettingsRegistry::PLEX_PROVIDER_REQUESTS_KEPT): Result
    {
        $category = LogCategory::forClass(self::class);
        $inserted = $this->runner->execute(
            'INSERT INTO "runtime"."mediaserver_provider_requests" (asked_at, server_id, server, kind, title_id, season, episode, asked_name, outcome, items, connection_key, left_out_own_key, asked_id, episodes_json)
             VALUES (:asked_at, :server_id, :server, :kind, :title_id, :season, :episode, :asked_name, :outcome, :items, :connection_key, :left_out_own_key, :asked_id, :episodes_json)',
            [
                ':asked_at'   => [($this->now)(), SQLITE3_INTEGER],
                ':server_id'  => [$request->serverId, SQLITE3_TEXT],
                ':server'     => [$request->server, SQLITE3_TEXT],
                ':kind'       => [$request->kind, SQLITE3_TEXT],
                ':title_id'   => $request->titleId === null ? [null, SQLITE3_NULL] : [$request->titleId, SQLITE3_INTEGER],
                ':season'     => $request->season === null ? [null, SQLITE3_NULL] : [$request->season, SQLITE3_INTEGER],
                ':episode'    => $request->episode === null ? [null, SQLITE3_NULL] : [$request->episode, SQLITE3_INTEGER],
                ':asked_name' => $request->askedName === null ? [null, SQLITE3_NULL] : [$request->askedName, SQLITE3_TEXT],
                ':outcome'    => [$request->outcome->value, SQLITE3_TEXT],
                ':items'      => [$request->items, SQLITE3_INTEGER],
                ':connection_key' => [$request->connection, SQLITE3_TEXT],
                ':left_out_own_key' => [$request->leftOutOwnKey, SQLITE3_INTEGER],
                ':asked_id' => $request->askedId === null ? [null, SQLITE3_NULL] : [$request->askedId, SQLITE3_TEXT],
                ':episodes_json' => count($request->fileEpisodes) < 2 ? [null, SQLITE3_NULL] : [Json::encodeStored($request->fileEpisodes), SQLITE3_TEXT],
            ],
            'record',
            $category,
        );
        if ($inserted->isFailure()) {
            return $inserted;
        }

        return $this->runner->execute(
            'DELETE FROM "runtime"."mediaserver_provider_requests"
              WHERE connection_key = :connection_key
                AND id <= (SELECT id FROM "runtime"."mediaserver_provider_requests" WHERE connection_key = :connection_key ORDER BY id DESC LIMIT 1 OFFSET :kept)',
            [':kept' => [max(1, $kept), SQLITE3_INTEGER], ':connection_key' => [$request->connection, SQLITE3_TEXT]],
            'record cap',
            $category,
        );
    }

    /**
     * Deletes the requests older than the days they are kept.
     *
     * @return Result<int> the rows deleted
     */
    public function prune(): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM "runtime"."mediaserver_provider_requests" WHERE asked_at < :before',
            [':before' => [($this->now)() - SettingsRegistry::PLEX_PROVIDER_REQUEST_DAYS * self::DAY, SQLITE3_INTEGER]],
            'prune',
            LogCategory::forClass(self::class),
        );

        return $deleted->isFailure() ? $deleted : Result::successWithInt($deleted->getValue(), 'Deleted ' . CountFormatter::withNoun($deleted->getValue(), 'Plex provider request', 'Plex provider requests') . ' older than ' . SettingsRegistry::PLEX_PROVIDER_REQUEST_DAYS . ' days.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of requests, newest first, with the title the app has for each, and how many match.
     *
     * @param ?string $connection the caller: null for every caller, the key of a connected Plex for
     *        its requests, or '' for those of every other caller
     * @return Result<array{rows: list<ProviderRequestRow>, total: int}>
     */
    public function page(string $serverId, ?ProviderRequestOutcome $outcome, int $page, int $perPage, ?string $connection = null): Result
    {
        $where = '(:any_caller = 1 OR r.connection_key = :connection_key) AND (:server_id = \'\' OR r.server_id = :server_id) AND (:outcome = \'\' OR r.outcome = :outcome)';
        $bindings = [
            ':any_caller'     => [$connection === null ? 1 : 0, SQLITE3_INTEGER],
            ':connection_key' => [$connection ?? '', SQLITE3_TEXT],
            ':server_id'      => [$serverId, SQLITE3_TEXT],
            ':outcome'        => [$outcome->value ?? '', SQLITE3_TEXT],
        ];
        $category = LogCategory::forClass(self::class);
        $total = $this->runner->fetchOne('SELECT COUNT(*) AS n FROM "runtime"."mediaserver_provider_requests" r WHERE ' . $where, $bindings, 'page count', $category);
        if ($total->isFailure()) {
            return $total;
        }
        $rows = $this->runner->fetchAll(
            'SELECT r.id, r.asked_at, r.server, r.kind, r.title_id, r.season, r.episode, r.asked_name, r.outcome, r.items, r.connection_key, r.left_out_own_key, r.asked_id, r.episodes_json, t.title
               FROM "runtime"."mediaserver_provider_requests" r
               LEFT JOIN "main"."media_titles" t ON t.id = r.title_id
              WHERE ' . $where . '
              ORDER BY r.id DESC
              LIMIT :limit OFFSET :offset',
            $bindings + [':limit' => [$perPage, SQLITE3_INTEGER], ':offset' => [max(0, $page - 1) * $perPage, SQLITE3_INTEGER]],
            'page',
            $category,
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray([
            'rows'  => array_map(static fn(array $row): ProviderRequestRow => new ProviderRequestRow(
                RowCast::int($row['asked_at'] ?? null),
                RowCast::string($row['server'] ?? null),
                RowCast::string($row['kind'] ?? null),
                RowCast::nullableString($row['title'] ?? null),
                RowCast::nullableInt($row['season'] ?? null),
                RowCast::nullableInt($row['episode'] ?? null),
                RowCast::nullableString($row['asked_name'] ?? null),
                ProviderRequestOutcome::tryFrom(RowCast::string($row['outcome'] ?? null)) ?? ProviderRequestOutcome::NotFound,
                RowCast::int($row['items'] ?? null),
                RowCast::string($row['connection_key'] ?? null),
                RowCast::int($row['left_out_own_key'] ?? null),
                RowCast::nullableString($row['asked_id'] ?? null),
                self::episodesOf(RowCast::string($row['episodes_json'] ?? null)),
            ), $rows->getValue()),
            'total' => RowCast::int($total->getValue()['n'] ?? null),
        ], '', LogLevel::Debug)->withCategory($category);
    }

    /** @return list<array{int, int}> */
    private static function episodesOf(string $json): array
    {
        $episodes = [];
        foreach (Json::decodeArrayOrEmpty($json) as $episode) {
            $episode = Cast::toList($episode);
            if (isset($episode[0], $episode[1])) {
                $episodes[] = [Cast::toInt($episode[0]), Cast::toInt($episode[1])];
            }
        }

        return $episodes;
    }

    /**
     * How the requests of the days the rows are kept ended, by {@see caller()} and outcome, which the
     * Last Asked row reads to say when none of a server's requests got text. Requests for pictures and
     * extras are left out, because Tabularr answers them with nothing on purpose.
     *
     * @return Result<array<string, array<string, int>>> caller, then outcome value, then requests
     */
    public function recentOutcomes(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT CASE WHEN connection_key <> :none THEN :connection || connection_key || :separator || server_id ELSE server_id END AS caller, outcome, COUNT(*) AS n
               FROM "runtime"."mediaserver_provider_requests"
              WHERE asked_at >= :since AND outcome <> :nothing_to_add
              GROUP BY caller, outcome',
            [
                ':since'          => [($this->now)() - SettingsRegistry::PLEX_PROVIDER_REQUEST_DAYS * self::DAY, SQLITE3_INTEGER],
                ':nothing_to_add' => [ProviderRequestOutcome::NothingToAdd->value, SQLITE3_TEXT],
                ':connection'     => [self::CONNECTION_CALLER, SQLITE3_TEXT],
                ':none'           => ['', SQLITE3_TEXT],
                ':separator'      => [':', SQLITE3_TEXT],
            ],
            'recent outcomes',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $outcomes = [];
        foreach ($rows->getValue() as $row) {
            $outcomes[RowCast::string($row['caller'] ?? null)][RowCast::string($row['outcome'] ?? null)] = RowCast::int($row['n'] ?? null);
        }

        return Result::successWithArray($outcomes, '', LogLevel::Debug);
    }

    /**
     * The {@see SERVERS_LISTED} other callers that asked last, by the id each gave, with the newest
     * name each gave. The rows of a connected Plex are left out, because the filter names its
     * connection instead.
     *
     * @return Result<array<string, string>>
     */
    public function servers(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT server_id, server FROM "runtime"."mediaserver_provider_requests"
              WHERE id IN (SELECT MAX(id) AS newest FROM "runtime"."mediaserver_provider_requests" WHERE connection_key = \'\' GROUP BY server_id ORDER BY newest DESC LIMIT :listed)
              ORDER BY server',
            [':listed' => [self::SERVERS_LISTED, SQLITE3_INTEGER]],
            'servers',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $servers = [];
        foreach ($rows->getValue() as $row) {
            $servers[RowCast::string($row['server_id'] ?? null)] = RowCast::string($row['server'] ?? null);
        }

        return Result::successWithArray($servers, '', LogLevel::Debug);
    }
}

<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * Keeps the series whose new order a media server did not show yet in
 * `runtime.mediaserver_order_follow_ups`. Each row is read again at the times of
 * {@see SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS} after the change, as an owed read of
 * a file is, and ends at the last of them, and between its owed reads at the times of
 * {@see SettingsRegistry::MEDIASERVER_ORDER_FOLLOW_UP_BETWEEN_READS_SECONDS} after the change, which
 * count no owed read. A row's `waiting_json` holds the files that wait, whether the follow-up is
 * stopped, and the time of the next owed read while a read between comes first, see {@see OrderFollowUp}, because only the follow-up reads and
 * the card's question about it need the mark. Everything here can be lost, because the series' other
 * reads still follow what the server shows.
 */
class OrderFollowUpRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Keeps a series to read again after the first wait, in place of one kept before.
     *
     * @return Result<null>
     */
    public function owe(OrderFollowUp $followUp): Result
    {
        $done = $this->runner->execute(
            'INSERT OR REPLACE INTO "runtime"."mediaserver_order_follow_ups"
                    (connection_id, media_title_id, server_id, guid, set_at, reads, next_read_at, waiting_json, outcome_rest, outcome_kind)
             VALUES (:connection_id, :media_title_id, :server_id, :guid, :set_at, 0, :next_read_at, :waiting, :outcome_rest, :outcome_kind)',
            [
                ':connection_id'  => [$followUp->connectionId, SQLITE3_INTEGER],
                ':media_title_id' => [$followUp->titleId, SQLITE3_INTEGER],
                ':server_id'      => [$followUp->serverId, SQLITE3_TEXT],
                ':guid'           => [$followUp->guid, SQLITE3_TEXT],
                ':set_at'         => [DbClock::now(), SQLITE3_TEXT],
                ':next_read_at'   => [self::nextReadAt(0), SQLITE3_TEXT],
                ':waiting'        => [self::waitingText($followUp->waiting, $followUp->stopped), SQLITE3_TEXT],
                ':outcome_rest'   => [$followUp->outcomeRest, SQLITE3_TEXT],
                ':outcome_kind'   => [$followUp->outcomeKind, SQLITE3_TEXT],
            ],
            'keep an episode order follow-up',
            LogCategory::forClass(self::class),
        );

        return $done->isFailure() ? $done : Result::success('', LogLevel::Debug);
    }

    /**
     * The series of a connection whose next read is due. A row whose files do not read back whole
     * holds none, so its read ends it, because nothing it holds can be compared.
     *
     * @return Result<list<OrderFollowUp>>
     */
    public function due(int $connectionId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT connection_id, media_title_id, server_id, guid, set_at, reads, waiting_json, outcome_rest, outcome_kind
               FROM "runtime"."mediaserver_order_follow_ups"
              WHERE connection_id = :connection_id AND next_read_at <= :now
              ORDER BY next_read_at, media_title_id
              LIMIT 100',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':now' => [DbClock::now(), SQLITE3_TEXT]],
            'due episode order follow-ups',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(fn(array $row): OrderFollowUp => $this->followUpOf($connectionId, $row), $rows->getValue()), '', LogLevel::Debug);
    }

    /** @param array<string, mixed> $row */
    private function followUpOf(int $connectionId, array $row): OrderFollowUp
    {
        $kept = self::waitingOf(RowCast::string($row['waiting_json'] ?? null));

        return new OrderFollowUp(
            $connectionId,
            RowCast::int($row['media_title_id'] ?? null),
            RowCast::string($row['server_id'] ?? null),
            RowCast::string($row['guid'] ?? null),
            RowCast::int($row['reads'] ?? null),
            $kept['files'],
            RowCast::string($row['outcome_rest'] ?? null),
            RowCast::string($row['outcome_kind'] ?? null),
            DbClock::parse(RowCast::string($row['set_at'] ?? null)) ?? 0,
            $kept['stopped'],
            $kept['owedAt'],
        );
    }

    /**
     * The follow-ups of these series on a connection whatever their next read, with when each order was
     * set, which Set Episode Order reads soon after its change, see {@see OrderFollowUps::readSoon()}.
     *
     * @param list<int> $titleIds
     * @return Result<list<OrderFollowUp>>
     */
    public function owedOf(int $connectionId, array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $titles = SqlBoundList::in('media_title_id', array_values(array_unique($titleIds)), new SqlPlaceholderAllocator());
        /* sql-identifier: the bound list is a placeholder list of this method */
        $rows = $this->runner->fetchAll(
            'SELECT connection_id, media_title_id, server_id, guid, set_at, reads, waiting_json, outcome_rest, outcome_kind
               FROM "runtime"."mediaserver_order_follow_ups"
              WHERE connection_id = :connection_id AND ' . $titles->sql . '
              ORDER BY set_at, media_title_id',
            $titles->bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'episode order follow-ups of a run',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(fn(array $row): OrderFollowUp => $this->followUpOf($connectionId, $row), $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * Holds the first read of these series, which no read made yet, until `$until`, a Unix time, so
     * Finish Media Server Reads leaves them to the run that set their order while it reads them soon
     * after the change, and reads them itself if that run stops first.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    public function holdFirstRead(int $connectionId, array $titleIds, int $until): Result
    {
        if ($titleIds === []) {
            return Result::successWithInt(0, '', LogLevel::Debug);
        }
        $titles = SqlBoundList::in('media_title_id', array_values(array_unique($titleIds)), new SqlPlaceholderAllocator());
        /* sql-identifier: the bound list is a placeholder list of this method */
        return $this->runner->execute(
            'UPDATE "runtime"."mediaserver_order_follow_ups" SET next_read_at = :until WHERE connection_id = :connection_id AND reads = 0 AND ' . $titles->sql,
            $titles->bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':until' => [DbClock::fromTimestamp($until), SQLITE3_TEXT]],
            'hold the first read of episode order follow-ups',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * When each of these series is read again on each connection whose server is still applying its
     * new order, as a Unix time, by title and then by the connection's row id: the next owed read, or
     * while Set Episode Order reads the series soon after its change, the run's next read, see
     * {@see OrderFollowUps::readAgainAt()}. A series with no
     * follow-up is left out, so its server shows the new order, or its last read was made, and so is
     * a stopped follow-up, whose server showed the same files otherwise at two reads in a row.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array<int, int>>>
     */
    public function nextReads(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $titles = SqlBoundList::in('media_title_id', array_values(array_unique($titleIds)), new SqlPlaceholderAllocator());
        /* sql-identifier: the bound list is a placeholder list of this method */
        $rows = $this->runner->fetchAll(
            'SELECT media_title_id, connection_id, set_at, reads, next_read_at, waiting_json FROM "runtime"."mediaserver_order_follow_ups"
              WHERE ' . $titles->sql . ' AND COALESCE(json_extract(CASE WHEN json_valid(waiting_json) THEN waiting_json END, \'$.stopped\'), 0) = 0',
            $titles->bindings,
            'episode order follow-ups of series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $next = [];
        $now = time();
        foreach ($rows->getValue() as $row) {
            // A read between the owed reads is not one the card names, so the card names the owed read after it.
            $owedAt = self::waitingOf(RowCast::string($row['waiting_json'] ?? null))['owedAt'];
            $nextReadAt = $owedAt > 0 ? $owedAt : DbClock::parse(RowCast::string($row['next_read_at'] ?? null)) ?? 0;
            $setAt = DbClock::parse(RowCast::string($row['set_at'] ?? null));
            $next[RowCast::int($row['media_title_id'] ?? null)][RowCast::int($row['connection_id'] ?? null)] = $setAt === null
                ? $nextReadAt
                : OrderFollowUps::readAgainAt($setAt, $nextReadAt, RowCast::int($row['reads'] ?? null), $now);
        }

        return Result::successWithArray($next, '', LogLevel::Debug);
    }

    /**
     * When the first follow-up of any connection falls due, '' while none waits.
     *
     * @return Result<string>
     */
    public function firstDue(): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT MIN(next_read_at) AS first FROM "runtime"."mediaserver_order_follow_ups"',
            [],
            'first episode order follow-up',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? $row : Result::successWithString(RowCast::string($row->getValue()['first'] ?? null), '', LogLevel::Debug);
    }

    /**
     * Notes one more read of a series with the files that still wait, whether the follow-up is stopped,
     * and when the next read falls due.
     *
     * @param list<OrderWaitingFile> $waiting
     * @return Result<int>
     */
    public function read(OrderFollowUp $followUp, array $waiting, bool $stopped = false): Result
    {
        $reads = $followUp->reads + 1;
        $now = time();
        $owedAt = self::owedReadAt($reads, $now);
        $nextAt = self::betweenReadAt($followUp->setAt, $now, $owedAt);

        return $this->runner->execute(
            'UPDATE "runtime"."mediaserver_order_follow_ups" SET reads = :reads, next_read_at = :next_read_at, waiting_json = :waiting
              WHERE connection_id = :connection_id AND media_title_id = :media_title_id',
            [
                ':reads'          => [$reads, SQLITE3_INTEGER],
                ':next_read_at'   => [DbClock::fromTimestamp($nextAt ?? $owedAt), SQLITE3_TEXT],
                ':waiting'        => [self::waitingText($waiting, $stopped, $nextAt === null ? 0 : $owedAt), SQLITE3_TEXT],
                ':connection_id'  => [$followUp->connectionId, SQLITE3_INTEGER],
                ':media_title_id' => [$followUp->titleId, SQLITE3_INTEGER],
            ],
            'note an episode order follow-up read',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Notes a read between two owed reads, which counts no owed read: the files that still wait,
     * whether the follow-up is stopped, and the next read, which is the next time of
     * {@see SettingsRegistry::MEDIASERVER_ORDER_FOLLOW_UP_BETWEEN_READS_SECONDS} before the owed read, or the owed read.
     *
     * @param list<OrderWaitingFile> $waiting
     * @return Result<int>
     */
    public function readBetween(OrderFollowUp $followUp, array $waiting, bool $stopped): Result
    {
        $nextAt = self::betweenReadAt($followUp->setAt, time(), $followUp->owedAt);

        return $this->runner->execute(
            'UPDATE "runtime"."mediaserver_order_follow_ups" SET next_read_at = :next_read_at, waiting_json = :waiting
              WHERE connection_id = :connection_id AND media_title_id = :media_title_id AND reads = :reads',
            [
                ':next_read_at'   => [DbClock::fromTimestamp($nextAt ?? $followUp->owedAt), SQLITE3_TEXT],
                ':waiting'        => [self::waitingText($waiting, $stopped, $nextAt === null ? 0 : $followUp->owedAt), SQLITE3_TEXT],
                ':connection_id'  => [$followUp->connectionId, SQLITE3_INTEGER],
                ':media_title_id' => [$followUp->titleId, SQLITE3_INTEGER],
                ':reads'          => [$followUp->reads, SQLITE3_INTEGER],
            ],
            'note an episode order follow-up read between its owed reads',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The first time of {@see SettingsRegistry::MEDIASERVER_ORDER_FOLLOW_UP_BETWEEN_READS_SECONDS}
     * after the change at `$setAt` that is past `$now` and before the owed read at `$owedAt`, as a
     * Unix time, or null when none is.
     */
    public static function betweenReadAt(int $setAt, int $now, int $owedAt): ?int
    {
        if ($setAt <= 0) {
            return null;
        }
        foreach (SettingsRegistry::MEDIASERVER_ORDER_FOLLOW_UP_BETWEEN_READS_SECONDS as $seconds) {
            $at = $setAt + $seconds;
            if ($at > $now && $at < $owedAt) {
                return $at;
            }
        }

        return null;
    }

    /**
     * Keeps the files that still wait after a read Set Episode Order makes before the first owed read,
     * so that read compares with the read just before it, see {@see OrderFollowUps::readSoon()}. It
     * counts no read and leaves the time of the next one, and it changes nothing once a counted read
     * was made, because that read's files are the newer ones.
     *
     * @param list<OrderWaitingFile> $waiting
     * @return Result<int>
     */
    public function keepWaiting(OrderFollowUp $followUp, array $waiting): Result
    {
        return $this->runner->execute(
            'UPDATE "runtime"."mediaserver_order_follow_ups" SET waiting_json = :waiting
              WHERE connection_id = :connection_id AND media_title_id = :media_title_id AND reads = :reads',
            [
                ':waiting'        => [self::waitingText($waiting, $followUp->stopped, $followUp->owedAt), SQLITE3_TEXT],
                ':connection_id'  => [$followUp->connectionId, SQLITE3_INTEGER],
                ':media_title_id' => [$followUp->titleId, SQLITE3_INTEGER],
                ':reads'          => [$followUp->reads, SQLITE3_INTEGER],
            ],
            'keep the waiting files of an episode order follow-up',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function forget(int $connectionId, int $titleId): Result
    {
        return $this->runner->execute(
            'DELETE FROM "runtime"."mediaserver_order_follow_ups" WHERE connection_id = :connection_id AND media_title_id = :media_title_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'forget an episode order follow-up',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Keeps the connection's follow-up of a series under the new GUID the server gave the same
     * show, because a follow-up finds the series' folders by its GUID, see {@see SameShowCheck}.
     *
     * @return Result<int> how many follow-ups moved
     */
    public function moveGuid(int $connectionId, int $titleId, string $from, string $to): Result
    {
        return $this->runner->execute(
            'UPDATE "runtime"."mediaserver_order_follow_ups" SET guid = :to
              WHERE connection_id = :connection_id AND media_title_id = :media_title_id AND guid = :from',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':media_title_id' => [$titleId, SQLITE3_INTEGER], ':from' => [$from, SQLITE3_TEXT], ':to' => [$to, SQLITE3_TEXT]],
            'episode order follow-up moved to a new guid',
            LogCategory::forClass(self::class),
        );
    }

    /** How many reads a follow-up makes, the count of {@see SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS}. */
    public static function readsOwed(): int
    {
        return count(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS);
    }

    /** When the read after `$reads` reads falls due, counted from now. */
    private static function nextReadAt(int $reads): string
    {
        return DbClock::fromTimestamp(self::owedReadAt($reads, time()));
    }

    /** When the owed read after `$reads` reads falls due, as a Unix time, counted from `$now`. */
    private static function owedReadAt(int $reads, int $now): int
    {
        $delays = SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS;

        return $now + ($delays[$reads] ?? $delays[array_key_last($delays)]);
    }

    /**
     * @param list<OrderWaitingFile> $waiting
     * @param int $owedAt When the next owed read falls due while a read between comes first, 0 otherwise.
     */
    private static function waitingText(array $waiting, bool $stopped, int $owedAt = 0): string
    {
        $rows = array_map(static fn(OrderWaitingFile $file): array => [
            'remoteId' => $file->remoteId,
            'label'    => $file->label,
            'then'     => [
                'season' => $file->then->season,
                'number' => $file->then->number,
                'guid'   => $file->then->guid,
                'title'  => $file->then->title,
                'date'   => $file->then->date,
                'ids'    => $file->then->ids,
            ],
        ], $waiting);

        return Json::encodeStored(['files' => $rows, 'stopped' => $stopped] + ($owedAt > 0 ? ['owedAt' => $owedAt] : [])) ?? '{"files":[],"stopped":false}';
    }

    /**
     * The files a row keeps and whether its follow-up is stopped. A plain list of files, as a row kept
     * before the stopped mark was stored holds, reads as a follow-up that is not stopped, and a row
     * whose files do not read back whole holds none.
     *
     * @return array{files: list<OrderWaitingFile>, stopped: bool, owedAt: int}
     */
    private static function waitingOf(string $text): array
    {
        $error = null;
        $kept = Json::decodeStored($text, $error);
        $stopped = is_array($kept) && ($kept['stopped'] ?? null) === true;
        $owedAt = is_array($kept) && is_int($kept['owedAt'] ?? null) ? $kept['owedAt'] : 0;
        $rows = is_array($kept) && array_key_exists('files', $kept) ? $kept['files'] : $kept;

        return ['files' => self::filesOf($rows) ?? [], 'stopped' => $stopped, 'owedAt' => $owedAt];
    }

    /** @return list<OrderWaitingFile>|null null when a file does not read back whole */
    private static function filesOf(mixed $rows): ?array
    {
        if (!is_array($rows)) {
            return null;
        }
        $files = [];
        foreach ($rows as $row) {
            $then = is_array($row) ? ($row['then'] ?? null) : null;
            if (!is_array($row) || !is_array($then) || !is_string($row['remoteId'] ?? null) || !is_string($row['label'] ?? null)
                || !is_int($then['season'] ?? null) || !is_int($then['number'] ?? null) || !is_string($then['guid'] ?? null) || !is_string($then['title'] ?? null)) {
                return null;
            }
            $ids = [];
            foreach (is_array($then['ids'] ?? null) ? $then['ids'] : [] as $scheme => $list) {
                $ids[(string) $scheme] = array_values(array_filter(is_array($list) ? $list : [], is_string(...)));
            }
            // A row kept before the date was stored reads back with none.
            $date = is_string($then['date'] ?? null) ? $then['date'] : null;
            $files[] = new OrderWaitingFile($row['remoteId'], new ServerEpisode('', $then['season'], $then['number'], $then['guid'], $then['title'], $date, $ids), $row['label']);
        }

        return $files;
    }
}

<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * Keeps the last order the app set for each show of a media server, with the one from before. A row
 * names its server by the server's own id, because another server at the connection's address holds
 * the same GUIDs.
 */
class OrderChangeRepository
{
    /** The connection property that names the server a connection's data came from, `ConnectionProperty::ServerChangedFrom`. */
    private const string CHANGED_FROM = 'mediaserver.changed_from';

    /**
     * A change with what the last sync read of the show, and the name of the connection whose server
     * it was set on. A row the sync has not written since the change says nothing about the order
     * now. Jellyfin and Emby keep an order on the item, so the GUID of their show is the item's id.
     */
    private const string SELECT = 'SELECT c.*, s.media_title_id, k.name AS server_name,
                    CASE WHEN s.updated_at > c.changed_at THEN COALESCE(s.remote_episode_order, \'\') ELSE c.order_after END AS remote_episode_order
               FROM mediaserver_order_changes c
               JOIN connections k ON k.id = c.connection_id AND k.deleted_at IS NULL
               LEFT JOIN mediaserver_titles s ON s.id = (SELECT MIN(x.id) FROM mediaserver_titles x WHERE x.connection_id = c.connection_id AND (x.guid = c.guid OR x.remote_id = c.guid))';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * How many there are, or how many of the shows whose name holds a search's text, or whose
     * title's name, year, or folder does.
     *
     * @return Result<int>
     */
    public function count(?TitleSearch $search = null): Result
    {
        $searched = self::searched($search);
        $row = $this->runner->fetchOne(
            'SELECT COUNT(*) AS changes FROM (' . self::SELECT . $searched->sql . ')',
            $searched->bindings,
            'episode order changes counted',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? $row : Result::successWithInt(is_array($row->getValue()) ? RowCast::int($row->getValue()['changes'] ?? null) : 0, '', LogLevel::Debug);
    }

    /**
     * One page, the newest first. A negative limit reads them all. A search keeps the shows
     * whose name holds its text, or whose title's name, year, or folder does.
     *
     * @return Result<list<OrderChange>>
     */
    public function page(int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $searched = self::searched($search);
        $rows = $this->runner->fetchAll(
            self::SELECT . $searched->sql . ' ORDER BY c.changed_at DESC, c.id DESC LIMIT :limit OFFSET :offset',
            [':limit' => [$limit, SQLITE3_INTEGER], ':offset' => [$offset, SQLITE3_INTEGER], ...$searched->bindings],
            'episode order changes',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(OrderChange::fromRow(...), $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * The `WHERE` clause after {@see self::SELECT} that keeps the changes a search finds, empty
     * without one. Each word of the search is held by the show's name as the server gave it, or
     * by its title, when the show still holds one, whose year and folder count too.
     */
    private static function searched(?TitleSearch $search): SqlFragment
    {
        if ($search === null) {
            return SqlFragment::raw('');
        }
        $tests = [];
        $bindings = [];
        foreach ($search->wordConditions('mt', ':search') as $word) {
            $tests[] = "(c.title LIKE {$word['placeholder']} ESCAPE '\\' OR EXISTS (SELECT 1 FROM media_titles mt WHERE mt.id = s.media_title_id AND " . $word['condition']->sql . '))';
            $bindings += $word['condition']->bindings;
        }

        return new SqlFragment(' WHERE ' . implode(' AND ', $tests), $bindings);
    }

    /**
     * The last change of a show on this server.
     *
     * @return Result<OrderChange|null>
     */
    public function find(int $connectionId, string $serverId, string $guid): Result
    {
        $row = $this->runner->fetchOne(
            self::SELECT . ' WHERE c.connection_id = :connection_id AND c.server_id = :server_id AND c.guid = :guid',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':server_id' => [$serverId, SQLITE3_TEXT], ':guid' => [$guid, SQLITE3_TEXT]],
            'episode order change',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        $found = $row->getValue();

        /** @var Result<OrderChange|null> */
        return is_array($found) ? Result::successWithObject(OrderChange::fromRow($found), '', LogLevel::Debug) : Result::success('', LogLevel::Debug);
    }

    /**
     * Whether the connection keeps a change of the show on another server than this one, which Undo
     * reaches once the connection reaches that server again.
     *
     * @return Result<int> 1 when it does, else 0
     */
    public function elsewhere(int $connectionId, string $serverId, string $guid): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM mediaserver_order_changes WHERE connection_id = :connection_id AND server_id <> :server_id AND guid = :guid)',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':server_id' => [$serverId, SQLITE3_TEXT], ':guid' => [$guid, SQLITE3_TEXT]],
            'episode order change of another server',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives the changes kept before the app knew their server to the server the connection reaches
     * now, or to the one its data came from where the connection noted that it answers as another
     * since. A change of the same show kept since keeps its place, and the older one stays unknown.
     *
     * @return Result<int>
     */
    public function adopt(int $connectionId, string $serverId): Result
    {
        return $this->runner->execute(
            "UPDATE OR IGNORE mediaserver_order_changes
                SET server_id = COALESCE((SELECT NULLIF(CASE WHEN json_valid(k.properties_json) THEN json_extract(k.properties_json, :changed_from) END, '')
                                            FROM connections k WHERE k.id = mediaserver_order_changes.connection_id), :server_id)
              WHERE connection_id = :connection_id AND server_id = ''",
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':server_id'     => [$serverId, SQLITE3_TEXT],
                ':changed_from'  => ['$."' . self::CHANGED_FROM . '"', SQLITE3_TEXT],
            ],
            'episode order changes of an unknown server',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Keeps a change in place of the show's last one on this server.
     *
     * @return Result<int>
     */
    public function record(int $connectionId, string $serverId, ServerShow $show, string $orderAfter): Result
    {
        return $this->runner->execute(
            'INSERT INTO mediaserver_order_changes (connection_id, server_id, guid, title, order_before, order_before_name, order_after, order_after_name, outcome, outcome_kind, changed_at)
             VALUES (:connection_id, :server_id, :guid, :title, :order_before, :order_before_name, :order_after, :order_after_name, \'\', \'\', :changed_at)
             ON CONFLICT(connection_id, server_id, guid) DO UPDATE SET title = excluded.title, order_before = excluded.order_before, order_before_name = excluded.order_before_name,
                    order_after = excluded.order_after, order_after_name = excluded.order_after_name, outcome = \'\', outcome_kind = \'\', changed_at = excluded.changed_at',
            [
                ':connection_id'     => [$connectionId, SQLITE3_INTEGER],
                ':server_id'         => [$serverId, SQLITE3_TEXT],
                ':guid'              => [$show->guid, SQLITE3_TEXT],
                ':title'             => [$show->label(), SQLITE3_TEXT],
                ':order_before'      => [$show->orderId, SQLITE3_TEXT],
                ':order_before_name' => [$show->orderText($show->orderId), SQLITE3_TEXT],
                ':order_after'       => [$orderAfter, SQLITE3_TEXT],
                ':order_after_name'  => [$show->orderText($orderAfter), SQLITE3_TEXT],
                ':changed_at'        => [DbClock::now(), SQLITE3_TEXT],
            ],
            'episode order change kept',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Keeps what the run or a later read said of the series, in the tone of {@see OrderOutcome::rowKind()}.
     *
     * @return Result<int>
     */
    public function recordOutcome(int $connectionId, string $serverId, string $guid, OrderOutcome $outcome): Result
    {
        return $this->runner->execute(
            'UPDATE mediaserver_order_changes SET outcome = :outcome, outcome_kind = :outcome_kind
              WHERE connection_id = :connection_id AND server_id = :server_id AND guid = :guid',
            [
                ':outcome'       => [$outcome->text, SQLITE3_TEXT],
                ':outcome_kind'  => [$outcome->rowKind(), SQLITE3_TEXT],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':server_id'     => [$serverId, SQLITE3_TEXT],
                ':guid'          => [$guid, SQLITE3_TEXT],
            ],
            'episode order outcome kept',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Puts the row of a show back as it was, or takes it away where there was none.
     *
     * @return Result<int>
     */
    public function putBack(int $connectionId, string $serverId, string $guid, ?OrderChange $before): Result
    {
        if ($before === null) {
            return $this->forget($connectionId, $serverId, $guid);
        }

        return $this->runner->execute(
            'UPDATE mediaserver_order_changes
                SET order_before = :order_before, order_before_name = :order_before_name, order_after = :order_after, order_after_name = :order_after_name,
                    outcome = :outcome, outcome_kind = :outcome_kind, changed_at = :changed_at
              WHERE connection_id = :connection_id AND server_id = :server_id AND guid = :guid',
            [
                ':order_before'      => [$before->orderBefore, SQLITE3_TEXT],
                ':order_before_name' => [$before->orderBeforeName, SQLITE3_TEXT],
                ':order_after'       => [$before->orderAfter, SQLITE3_TEXT],
                ':order_after_name'  => [$before->orderAfterName, SQLITE3_TEXT],
                ':outcome'           => [$before->outcome, SQLITE3_TEXT],
                ':outcome_kind'      => [$before->outcomeKind, SQLITE3_TEXT],
                ':changed_at'        => [$before->changedAt, SQLITE3_TEXT],
                ':connection_id'     => [$connectionId, SQLITE3_INTEGER],
                ':server_id'         => [$serverId, SQLITE3_TEXT],
                ':guid'              => [$guid, SQLITE3_TEXT],
            ],
            'episode order change put back',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Forgets a change that was taken back.
     *
     * @return Result<int>
     */
    public function forget(int $connectionId, string $serverId, string $guid): Result
    {
        return $this->runner->execute(
            'DELETE FROM mediaserver_order_changes WHERE connection_id = :connection_id AND server_id = :server_id AND guid = :guid',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':server_id' => [$serverId, SQLITE3_TEXT], ':guid' => [$guid, SQLITE3_TEXT]],
            'episode order change forgotten',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Keeps the connection's changes of a show under the new GUID the server gave the same show,
     * so Undo finds them, see {@see SameShowCheck}. A change kept under the new GUID already on the
     * same server stays, and the one under the old GUID with it.
     *
     * @return Result<int> how many changes moved
     */
    public function moveGuid(int $connectionId, string $from, string $to): Result
    {
        return $this->runner->execute(
            'UPDATE mediaserver_order_changes SET guid = :to
              WHERE connection_id = :connection_id AND guid = :from
                AND NOT EXISTS (SELECT 1 FROM mediaserver_order_changes o
                                 WHERE o.connection_id = mediaserver_order_changes.connection_id
                                   AND o.server_id = mediaserver_order_changes.server_id AND o.guid = :to)',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':from' => [$from, SQLITE3_TEXT], ':to' => [$to, SQLITE3_TEXT]],
            'episode order changes moved to a new guid',
            LogCategory::forClass(self::class),
        );
    }
}

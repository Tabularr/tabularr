<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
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
 * Remembers the series a run of Write .plexmatch Files found no line for, in
 * `runtime.mediaserver_plexmatch_no_lines`, one row for each Plex connection that holds the
 * series, so the series' card shows the button off with the cause instead of starting a run that
 * would find the same.
 *
 * Each row holds a fingerprint of what the run planned from: what the connection's last sync stored
 * of the series, its order and its episodes with the episode Plex shows for each, and the episode
 * each file holds. A sync of the connection that changes the series, or a new answer for a file,
 * gives another fingerprint, and a row whose fingerprint no longer matches counts as gone, because
 * a run may find a line then. Everything here can be lost, because a lost row only turns the
 * button on again.
 */
class PlexmatchNoLineRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Remembers why the series got no line, for each of these Plex connections, in place of what
     * was remembered of it before.
     *
     * @param list<string> $connectionKeys The keys of the Plex connections the run asked.
     * @return Result<null>
     */
    public function remember(int $titleId, array $connectionKeys, PlexmatchNoLine $cause, string $orderName): Result
    {
        $forgot = $this->forget($titleId);
        if ($forgot->isFailure() || $connectionKeys === []) {
            return $forgot;
        }
        $in = SqlFragment::inList('config_key', $connectionKeys, new SqlPlaceholderAllocator());
        /* sql-identifier: the IN list is SqlFragment::inList() placeholders */
        $connections = $this->runner->fetchAll('SELECT id FROM connections WHERE ' . $in->sql . ' ORDER BY id', $in->bindings, 'plexmatch no line connections', LogCategory::forClass(self::class));
        if ($connections->isFailure()) {
            return $connections;
        }
        foreach ($connections->getValue() as $row) {
            $connectionId = RowCast::int($row['id'] ?? null);
            $fingerprint = $this->fingerprint($titleId, $connectionId);
            if ($fingerprint->isFailure()) {
                return $fingerprint;
            }
            $kept = $this->runner->execute(
                'INSERT OR REPLACE INTO "runtime"."mediaserver_plexmatch_no_lines" (media_title_id, connection_id, cause, order_name, fingerprint, found_at)
                 VALUES (:title, :connection, :cause, :order_name, :fingerprint, :found_at)',
                [
                    ':title'       => [$titleId, SQLITE3_INTEGER],
                    ':connection'  => [$connectionId, SQLITE3_INTEGER],
                    ':cause'       => [$cause->value, SQLITE3_TEXT],
                    ':order_name'  => [$orderName, SQLITE3_TEXT],
                    ':fingerprint' => [$fingerprint->getValue(), SQLITE3_TEXT],
                    ':found_at'    => [DbClock::now(), SQLITE3_TEXT],
                ],
                'remember a plexmatch run without a line',
                LogCategory::forClass(self::class),
            );
            if ($kept->isFailure()) {
                return $kept;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Forgets what was remembered of the series, because a later run decided otherwise.
     *
     * @return Result<null>
     */
    public function forget(int $titleId): Result
    {
        $done = $this->runner->execute(
            'DELETE FROM "runtime"."mediaserver_plexmatch_no_lines" WHERE media_title_id = :title',
            [':title' => [$titleId, SQLITE3_INTEGER]],
            'forget a plexmatch run without a line',
            LogCategory::forClass(self::class),
        );

        return $done->isFailure() ? $done : Result::success('', LogLevel::Debug);
    }

    /**
     * Why each of these series got no line, by title, for the series whose every remembered row
     * still matches what Tabularr holds of it.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array{cause: PlexmatchNoLine, order: string}>>
     */
    public function current(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $in = SqlFragment::inList('media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the IN list is SqlFragment::inList() placeholders */
        $rows = $this->runner->fetchAll(
            'SELECT media_title_id, connection_id, cause, order_name, fingerprint FROM "runtime"."mediaserver_plexmatch_no_lines" WHERE ' . $in->sql . ' ORDER BY media_title_id, connection_id',
            $in->bindings,
            'plexmatch runs without a line',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $found = [];
        $stale = [];
        foreach ($rows->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $cause = PlexmatchNoLine::tryFrom(RowCast::string($row['cause'] ?? null));
            $now = $this->fingerprint($titleId, RowCast::int($row['connection_id'] ?? null));
            if ($now->isFailure()) {
                return $now;
            }
            if ($cause === null || $now->getValue() !== RowCast::string($row['fingerprint'] ?? null)) {
                $stale[$titleId] = true;
                continue;
            }
            $found[$titleId] ??= ['cause' => $cause, 'order' => RowCast::string($row['order_name'] ?? null)];
        }

        return Result::successWithArray(array_diff_key($found, $stale), '', LogLevel::Debug);
    }

    /**
     * What a run of the series plans from on one connection: what the connection's last sync stored
     * of the series and of its episodes, and the episode each file holds.
     *
     * @return Result<string>
     */
    private function fingerprint(int $titleId, int $connectionId): Result
    {
        $title = [':title' => [$titleId, SQLITE3_INTEGER]];
        $both = [...$title, ':connection' => [$connectionId, SQLITE3_INTEGER]];
        $parts = [];
        foreach ([
            'series' => 'SELECT remote_id, episode_order, episode_order_group, remote_episode_order
                          FROM mediaserver_titles WHERE media_title_id = :title AND connection_id = :connection
                         ORDER BY remote_id',
            'episodes' => 'SELECT s.remote_id, s.media_entry_id, s.volume_number, s.entry_number, s.shown_episode, s.guid, s.tmdb_id, s.tvdb_id
                             FROM media_entries me
                             JOIN mediaserver_entries s ON s.media_entry_id = me.id AND s.connection_id = :connection
                            WHERE me.media_title_id = :title
                            ORDER BY s.remote_id',
            'answers' => 'SELECT m.media_entry_id, m.service, m.state, m.provider_id, m.provider_ids_json
                            FROM media_entries me
                            JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id
                           WHERE me.media_title_id = :title
                           ORDER BY m.media_entry_id, m.service',
        ] as $name => $sql) {
            $read = $this->runner->fetchAll($sql, $name === 'answers' ? $title : $both, 'plexmatch no line ' . $name, LogCategory::forClass(self::class));
            if ($read->isFailure()) {
                return $read;
            }
            $parts[$name] = $read->getValue();
        }

        return Result::successWithString(hash('sha256', Json::encodeValue($parts) ?? ''), '', LogLevel::Debug);
    }
}

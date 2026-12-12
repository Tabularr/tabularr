<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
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
use App\Core\Utils\RowCast;

/**
 * Keeps what the Set Episode Order in Media Servers dialog read from Plex in `runtime.mediaserver_order_reads`
 * and `runtime.mediaserver_order_listings`. Everything here can be lost, because a series without a
 * kept read is read from Plex again, and a row that does not read back whole counts as none.
 */
class KeptOrderRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * What is kept of these series, without their shows and episodes, by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, KeptOrderState>>
     */
    public function states(int $connectionId, array $titleIds): Result
    {
        $states = [];
        foreach (array_chunk($titleIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT media_title_id, server_id, fingerprint, remote_ids, read_at, summaries_json
                   FROM "runtime"."mediaserver_order_reads"
                  WHERE connection_id = :connection_id AND ' . $in->sql,
                $in->bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
                'kept episode order reads',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                $remoteIds = RowCast::string($row['remote_ids'] ?? null);
                $states[$titleId] = new KeptOrderState(
                    $titleId,
                    RowCast::string($row['server_id'] ?? null),
                    RowCast::string($row['fingerprint'] ?? null),
                    $remoteIds === '' ? [] : explode(',', $remoteIds),
                    RowCast::int($row['read_at'] ?? null),
                    KeptOrderJson::summaries(RowCast::string($row['summaries_json'] ?? null)),
                );
            }
        }

        return Result::successWithArray($states, '', LogLevel::Debug);
    }

    /**
     * When a sync last stored a change to one of the series' episodes on the server, as a Unix
     * time, 0 where no sync stored any, so a card counts from the kept read only where it is newer.
     * It seeks the series' episodes and each one's rows, so it reads one series' rows alone.
     *
     * @return Result<int>
     */
    public function syncedAt(int $connectionId, int $titleId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT MAX(s.updated_at) AS synced_at
               FROM media_entries me
              CROSS JOIN mediaserver_entries s ON s.media_entry_id = me.id
              WHERE me.media_title_id = :media_title_id AND s.connection_id = :connection_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'last sync of a series on a server',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithInt(DbClock::parse(RowCast::string($row->getValue()['synced_at'] ?? null)) ?? 0, '', LogLevel::Debug);
    }

    /**
     * The kept read of a series, null when there is none or it does not read back whole.
     *
     * @return Result<KeptOrderRead|null>
     */
    public function find(int $connectionId, int $titleId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT server_id, read_at, shows_json, episodes_json
               FROM "runtime"."mediaserver_order_reads"
              WHERE connection_id = :connection_id AND media_title_id = :title_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':title_id' => [$titleId, SQLITE3_INTEGER]],
            'kept episode order read',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject($found === null ? null : KeptOrderJson::read(
            RowCast::string($found['server_id'] ?? null),
            RowCast::int($found['read_at'] ?? null),
            RowCast::string($found['shows_json'] ?? null),
            RowCast::string($found['episodes_json'] ?? null),
        ), KeptOrderRead::class, '', LogLevel::Debug);
    }

    /**
     * Keeps a read of a series. A read with a new time replaces the one kept and its summaries, and
     * one with the same time adds what was read since, such as the episodes of another order, and
     * keeps its summaries. Reads older than {@see SettingsRegistry::EPISODE_ORDER_READ_KEEP_SECONDS}
     * are removed, so runtime.db does not grow with every series ever opened.
     *
     * @return Result<null>
     */
    public function keep(int $connectionId, int $titleId, KeptOrderRead $read): Result
    {
        $kept = $this->runner->execute(
            'INSERT INTO "runtime"."mediaserver_order_reads"
                    (connection_id, media_title_id, server_id, fingerprint, remote_ids, read_at, shows_json, episodes_json)
             VALUES (:connection_id, :title_id, :server_id, :fingerprint, :remote_ids, :read_at, :shows, :episodes)
             ON CONFLICT (connection_id, media_title_id) DO UPDATE SET
                    server_id = excluded.server_id, fingerprint = excluded.fingerprint, remote_ids = excluded.remote_ids,
                    shows_json = excluded.shows_json, episodes_json = excluded.episodes_json,
                    summaries_json = CASE WHEN "runtime"."mediaserver_order_reads".read_at = excluded.read_at THEN "runtime"."mediaserver_order_reads".summaries_json ELSE \'{}\' END,
                    read_at = excluded.read_at',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':title_id'      => [$titleId, SQLITE3_INTEGER],
                ':server_id'     => [$read->serverId, SQLITE3_TEXT],
                ':fingerprint'   => [$read->fingerprint(), SQLITE3_TEXT],
                ':remote_ids'    => [implode(',', $read->remoteIds()), SQLITE3_TEXT],
                ':read_at'       => [$read->readAt, SQLITE3_INTEGER],
                ':shows'         => [KeptOrderJson::shows($read->shows), SQLITE3_TEXT],
                ':episodes'      => [KeptOrderJson::episodes($read->episodes), SQLITE3_TEXT],
            ],
            'keep an episode order read',
            LogCategory::forClass(self::class),
        );
        if ($kept->isFailure()) {
            return $kept;
        }
        $libraries = $this->storeLibraryOrders($connectionId, $read->shows);
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $before = $read->readAt - SettingsRegistry::EPISODE_ORDER_READ_KEEP_SECONDS;
        foreach (['mediaserver_order_reads', 'mediaserver_order_listings'] as $table) {
            $pruned = $this->runner->execute(
                /* sql-identifier: $table is one of the two literal table names above */
                'DELETE FROM "runtime"."' . $table . '" WHERE read_at < :before',
                [':before' => [$before, SQLITE3_INTEGER]],
                'prune kept episode order reads',
                LogCategory::forClass(self::class),
            );
            if ($pruned->isFailure()) {
                return $pruned;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Stores the order each library of the series follows, which the read asked Plex for, as a full
     * Plex pass stores it, in the library's own id: a show that names TheTVDB's aired order
     * `tvdbAiring` follows a library set to Alternate, which the library calls `aired`. A first scan
     * and a scan over selected folders read no library setting, so on a new install a read here is
     * often the first that names the order the Episode Matching cards show.
     *
     * @param list<ServerShow> $shows
     * @return Result<null>
     */
    private function storeLibraryOrders(int $connectionId, array $shows): Result
    {
        foreach ($shows as $show) {
            if ($show->libraryId === '' || $show->libraryOrderId === '') {
                continue;
            }
            $order = array_search($show->libraryOrderId, ShowOrder::LIBRARY_ORDERS, true);
            $stored = $this->runner->execute(
                'UPDATE mediaserver_libraries SET episode_order = :order
                  WHERE connection_id = :connection_id AND remote_library_id = :library_id AND episode_order IS NOT :order',
                [
                    ':order'         => [is_string($order) ? $order : $show->libraryOrderId, SQLITE3_TEXT],
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':library_id'    => [$show->libraryId, SQLITE3_TEXT],
                ],
                'store the episode order of a media server library',
                LogCategory::forClass(self::class),
            );
            if ($stored->isFailure()) {
                return $stored;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Keeps what the dialog drew for a series in one order, beside the read it drew it from.
     *
     * @return Result<null>
     */
    public function summarize(int $connectionId, int $titleId, int $readAt, string $wish, KeptOrderSummary $summary): Result
    {
        $row = $this->states($connectionId, [$titleId]);
        if ($row->isFailure()) {
            return $row;
        }
        $state = $row->getValue()[$titleId] ?? null;
        if ($state === null || $state->readAt !== $readAt) {
            return Result::success('', LogLevel::Debug);
        }
        $summaries = $state->summaries;
        $summaries[$wish] = $summary;

        $done = $this->runner->execute(
            'UPDATE "runtime"."mediaserver_order_reads" SET summaries_json = :summaries
              WHERE connection_id = :connection_id AND media_title_id = :title_id AND read_at = :read_at',
            [
                ':summaries'     => [KeptOrderJson::summariesText($summaries), SQLITE3_TEXT],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':title_id'      => [$titleId, SQLITE3_INTEGER],
                ':read_at'       => [$readAt, SQLITE3_INTEGER],
            ],
            'keep an episode order summary',
            LogCategory::forClass(self::class),
        );

        return $done->isFailure() ? $done : Result::success('', LogLevel::Debug);
    }

    /**
     * Forgets the kept reads of these series, so the dialog reads them from Plex again.
     *
     * @param list<int> $titleIds
     * @return Result<int> how many were forgotten
     */
    public function forget(int $connectionId, array $titleIds): Result
    {
        $forgotten = 0;
        foreach (array_chunk($titleIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $done = $this->runner->execute(
                'DELETE FROM "runtime"."mediaserver_order_reads" WHERE connection_id = :connection_id AND ' . $in->sql,
                $in->bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
                'forget episode order reads',
                LogCategory::forClass(self::class),
            );
            if ($done->isFailure()) {
                return $done;
            }
            $forgotten += $done->getValue();
        }

        return Result::successWithInt($forgotten, '', LogLevel::Debug);
    }

    /**
     * Forgets the kept reads of the series of these files on every media server, so the next look
     * reads each server again. A rename calls it, because a kept read names the files by the names
     * they had when it was read and matches no file once they are renamed.
     *
     * @param list<int> $fileIds
     * @return Result<int> how many were forgotten
     */
    public function forgetSeriesOf(array $fileIds): Result
    {
        $forgotten = 0;
        foreach (array_chunk(array_values(array_unique($fileIds)), SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlFragment::inList('mf.id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the bound list is a placeholder list of this method */
            $done = $this->runner->execute(
                'DELETE FROM "runtime"."mediaserver_order_reads"
                  WHERE media_title_id IN (SELECT mi.media_title_id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE ' . $in->sql . ')',
                $in->bindings,
                'forget the episode order reads of renamed files',
                LogCategory::forClass(self::class),
            );
            if ($done->isFailure()) {
                return $done;
            }
            $forgotten += $done->getValue();
        }

        return Result::successWithInt($forgotten, '', LogLevel::Debug);
    }

    /**
     * The file paths each kept read of a connection holds, as the server gave them, by series, so a
     * sync can tell when the server holds a file of the series at a path the read does not, as after
     * a rename. A read that does not read back whole holds none, which is how a sync leaves it.
     *
     * @return Result<array<int, list<string>>>
     */
    public function keptPaths(int $connectionId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT media_title_id, server_id, read_at, shows_json, episodes_json
               FROM "runtime"."mediaserver_order_reads"
              WHERE connection_id = :connection_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'paths of the kept episode order reads',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $paths = [];
        foreach ($rows->getValue() as $row) {
            $read = KeptOrderJson::read(
                RowCast::string($row['server_id'] ?? null),
                RowCast::int($row['read_at'] ?? null),
                RowCast::string($row['shows_json'] ?? null),
                RowCast::string($row['episodes_json'] ?? null),
            );
            if ($read === null) {
                continue;
            }
            $held = [];
            foreach ($read->episodes as $episodes) {
                foreach ($episodes as $episode) {
                    array_push($held, ...$episode->paths);
                }
            }
            $paths[RowCast::int($row['media_title_id'] ?? null)] = array_values(array_unique($held));
        }

        return Result::successWithArray($paths, '', LogLevel::Debug);
    }

    /**
     * What Plex's metadata service listed for a show in an order, when it was read at or after
     * `$notBefore`, the time its series was read, and none otherwise. A listing is never empty,
     * because an order the service lists no episode of is a failure that is not kept.
     *
     * @return Result<list<ServerEpisode>>
     */
    public function listing(int $connectionId, string $metadataId, string $orderId, int $notBefore): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT episodes_json FROM "runtime"."mediaserver_order_listings"
              WHERE connection_id = :connection_id AND metadata_id = :metadata_id AND order_id = :order_id AND read_at >= :not_before',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':metadata_id'   => [$metadataId, SQLITE3_TEXT],
                ':order_id'      => [$orderId, SQLITE3_TEXT],
                ':not_before'    => [$notBefore, SQLITE3_INTEGER],
            ],
            'kept episode order listing',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithArray($found === null ? [] : KeptOrderJson::listingOf(RowCast::string($found['episodes_json'] ?? null)) ?? [], '', LogLevel::Debug);
    }

    /**
     * @param list<ServerEpisode> $episodes
     * @return Result<null>
     */
    public function keepListing(int $connectionId, string $metadataId, string $orderId, int $readAt, array $episodes): Result
    {
        $done = $this->runner->execute(
            'INSERT OR REPLACE INTO "runtime"."mediaserver_order_listings" (connection_id, metadata_id, order_id, read_at, episodes_json)
             VALUES (:connection_id, :metadata_id, :order_id, :read_at, :episodes)',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':metadata_id'   => [$metadataId, SQLITE3_TEXT],
                ':order_id'      => [$orderId, SQLITE3_TEXT],
                ':read_at'       => [$readAt, SQLITE3_INTEGER],
                ':episodes'      => [KeptOrderJson::listing($episodes), SQLITE3_TEXT],
            ],
            'keep an episode order listing',
            LogCategory::forClass(self::class),
        );

        return $done->isFailure() ? $done : Result::success('', LogLevel::Debug);
    }
}

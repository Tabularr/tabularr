<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The titles a media server has answered it does not hold, in
 * `runtime.mediaserver_title_absences`. An owed read writes the row when it ends without the
 * server listing the title's waiting files, and name matching reads it as that server's answer.
 * A later listing of the title by the same connection makes the row stale, and the next plain
 * scan deletes it.
 */
class MediaServerTitleAbsenceRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Records that the connection does not hold the titles of the files.
     *
     * @param list<int> $mediaFileIds
     * @return Result<int> the rows written
     */
    public function record(int $connectionId, array $mediaFileIds, string $now): Result
    {
        $written = 0;
        foreach (array_chunk(array_values(array_unique($mediaFileIds)), 500) as $chunk) {
            $in = SqlFragment::inList('mf.id', $chunk, new SqlPlaceholderAllocator());
            $result = $this->sqliteStatementRunner->execute(
                'INSERT INTO "runtime"."mediaserver_title_absences" (connection_id, media_title_id, answered_at)
                 SELECT DISTINCT :cid, mi.media_title_id, :now
                   FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE ' . $in->sql . '
                 ON CONFLICT(connection_id, media_title_id) DO UPDATE SET answered_at = excluded.answered_at',
                [':cid' => [$connectionId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT], ...$in->bindings],
                'record',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $written += $result->getValue();
        }

        return Result::successWithInt($written);
    }

    /**
     * The live files of each title a connection answered it did not hold and has linked since,
     * while it lists none of the title's files, keyed by connection. The server holds such a
     * title at another folder, so its files wait for the server's next scan. A link older than
     * the answer is the one the answer was given with, which already waited its turn.
     *
     * @return Result<array<int, list<int>>>
     */
    public function relinkedTitleFiles(): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: one row per file of a title a media server found again, read by a scan or a sync task, whose memory limit is sized for a whole library */ a.connection_id, mf.id AS media_file_id
               FROM "runtime"."mediaserver_title_absences" a
               JOIN media_items mi ON mi.media_title_id = a.media_title_id
               JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              WHERE EXISTS (SELECT 1 FROM mediaserver_titles t
                             WHERE t.media_title_id = a.media_title_id AND t.connection_id = a.connection_id
                               AND t.created_at > a.answered_at)
                AND NOT EXISTS (SELECT 1 FROM media_items listed
                                  JOIN media_files lf ON lf.media_item_id = listed.id AND lf.deleted_at IS NULL
                                  JOIN mediaserver_files f ON f.media_file_id = lf.id AND f.connection_id = a.connection_id
                                 WHERE listed.media_title_id = a.media_title_id)',
            [],
            'relinkedTitleFiles',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $out = [];
        foreach ($fetch->getValue() as $row) {
            $out[RowCast::int($row['connection_id'] ?? null)][] = RowCast::int($row['media_file_id'] ?? null);
        }

        return Result::successWithArray($out);
    }

    /**
     * Deletes every row whose connection now holds the title, but those of `$exceptConnectionIds`.
     * A table with no row costs one probe.
     *
     * @param list<int> $exceptConnectionIds
     * @return Result<int> the rows deleted
     */
    public function forgetListed(array $exceptConnectionIds = []): Result
    {
        $except = SqlFragment::inList('connection_id', $exceptConnectionIds === [] ? [0] : $exceptConnectionIds, new SqlPlaceholderAllocator());

        return $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."mediaserver_title_absences"
              WHERE NOT (' . $except->sql . ')
                AND EXISTS (SELECT 1 FROM mediaserver_titles t
                             WHERE t.media_title_id = mediaserver_title_absences.media_title_id
                               AND t.connection_id = mediaserver_title_absences.connection_id)',
            $except->bindings,
            'forgetListed',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The connections that answered they do not hold each title, keyed by title id. A title no
     * connection answered for is absent.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<int>>>
     */
    public function absentFrom(array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT media_title_id, connection_id FROM "runtime"."mediaserver_title_absences" WHERE ' . $in->sql,
                $in->bindings,
                'absentFrom',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return $fetch;
            }
            foreach ($fetch->getValue() as $row) {
                $out[RowCast::int($row['media_title_id'] ?? null)][] = RowCast::int($row['connection_id'] ?? null);
            }
        }

        return Result::successWithArray($out);
    }
}

<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Owed\OwedWorkLedger;
use App\MediaManager\Models\MediaManagerOwedPath;

/**
 * The new folders of moved titles that Sonarr or Radarr has not taken yet, the rows of the reason
 * {@see OwedWorkLedger::MEDIA_MANAGER_PATH} in the owed work ledger, one for each title and
 * connection.
 *
 * A row holds the folder the service held the item at before the first move it missed. A later
 * move of the same title keeps that folder, because the service still holds the item there. The
 * ledger finds the rows of one item through its index on the connection and the item's ID.
 */
class MediaManagerOwedPathRepository
{
    private const string SELECT = "SELECT o.subject_id AS media_title_id, CAST(o.source AS INTEGER) AS connection_id,
                                          json_extract(o.detail, '$.remote_id') AS remote_id, json_extract(o.detail, '$.from_path') AS from_path,
                                          o.written_at AS owed_at, json_extract(o.detail, '$.last_error') AS last_error, mt.title_path
                                     FROM scan_owed_work_items o
                                     JOIN media_titles mt ON mt.id = o.subject_id";

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly OwedWorkLedger $ledger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Records that the service owes the title its new folder.
     *
     * @return Result<int>
     */
    public function owe(int $mediaTitleId, int $connectionId, int $remoteId, string $fromPath, string $now): Result
    {
        // The same item keeps the folder and the time of the first move it missed, with what its
        // last send said, and another item starts the row again.
        return $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, :connection_id, :media_title_id, '', json_object('remote_id', :remote_id, 'from_path', :from_path), :now, :seq)
             ON CONFLICT(reason, source, subject_id, subject_path) DO UPDATE SET
                 written_seq = excluded.written_seq,
                 written_at = CASE WHEN json_extract(detail, '$.remote_id') = :remote_id THEN written_at ELSE excluded.written_at END,
                 attempts = CASE WHEN json_extract(detail, '$.remote_id') = :remote_id THEN attempts ELSE 0 END,
                 detail = CASE WHEN json_extract(detail, '$.remote_id') = :remote_id THEN detail ELSE excluded.detail END",
            [
                ':reason'         => [OwedWorkLedger::MEDIA_MANAGER_PATH, SQLITE3_TEXT],
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [(string) $connectionId, SQLITE3_TEXT],
                ':remote_id'      => [(string) $remoteId, SQLITE3_TEXT],
                ':from_path'      => [PathNormalizer::normalize($fromPath), SQLITE3_TEXT],
                ':now'            => [$now, SQLITE3_TEXT],
                ':seq'            => [$seq, SQLITE3_INTEGER],
            ],
            'owe',
            LogCategory::forClass(self::class),
        ), 'owe a media manager its folder');
    }

    /**
     * The owed folders of one item of a connection, one per title that moved.
     *
     * @return Result<list<MediaManagerOwedPath>>
     */
    public function forItem(int $connectionId, int $remoteId): Result
    {
        return $this->rows(
            // The reason is written out, because the index on the item holds only the rows of this
            // reason and SQLite reads a partial index only for a condition written in the statement.
            self::SELECT . " WHERE o.reason = 'media-manager-path' AND o.source = :connection_id AND json_extract(o.detail, '$.remote_id') = :remote_id",
            [':connection_id' => [(string) $connectionId, SQLITE3_TEXT], ':remote_id' => [(string) $remoteId, SQLITE3_TEXT]],
            'forItem',
        );
    }

    /**
     * Every owed folder of a connection, oldest first.
     *
     * @return Result<list<MediaManagerOwedPath>>
     */
    public function forConnection(int $connectionId): Result
    {
        return $this->rows(
            self::SELECT . ' WHERE o.reason = :reason AND o.source = :connection_id ORDER BY o.written_at, o.subject_id',
            [':reason' => [OwedWorkLedger::MEDIA_MANAGER_PATH, SQLITE3_TEXT], ':connection_id' => [(string) $connectionId, SQLITE3_TEXT]],
            'forConnection',
        );
    }

    /**
     * Drops the row once the service took the folder, or holds the item somewhere it was not owed.
     *
     * @return Result<int>
     */
    public function forget(int $mediaTitleId, int $connectionId): Result
    {
        return $this->runner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND source = :connection_id AND subject_id = :media_title_id',
            [':reason' => [OwedWorkLedger::MEDIA_MANAGER_PATH, SQLITE3_TEXT], ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [(string) $connectionId, SQLITE3_TEXT]],
            'forget',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Notes a send the service did not take, so the row still says why it is owed.
     *
     * @return Result<int>
     */
    public function markAttempted(int $mediaTitleId, int $connectionId, string $error, string $now): Result
    {
        return $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.attempted_at', :now, '$.last_error', :error), attempts = attempts + 1, written_seq = :seq
              WHERE reason = :reason AND source = :connection_id AND subject_id = :media_title_id",
            [
                ':reason'         => [OwedWorkLedger::MEDIA_MANAGER_PATH, SQLITE3_TEXT],
                ':now'            => [$now, SQLITE3_TEXT],
                ':error'          => [$error, SQLITE3_TEXT],
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [(string) $connectionId, SQLITE3_TEXT],
                ':seq'            => [$seq, SQLITE3_INTEGER],
            ],
            'markAttempted',
            LogCategory::forClass(self::class),
        ), 'note a folder a media manager did not take');
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<MediaManagerOwedPath>>
     */
    private function rows(string $sql, array $bindings, string $context): Result
    {
        /* sql-identifier: SELECT and a literal WHERE from the methods above */
        $rows = $this->runner->fetchAll($sql, $bindings, $context, LogCategory::forClass(self::class));
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(MediaManagerOwedPath::fromRow(...), $rows->getValue()),
            'Read the owed folders.',
            LogLevel::Debug,
        );
    }
}

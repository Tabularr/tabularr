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
use App\MediaManager\Models\MediaManagerOwedPath;

/**
 * The `mediamanager_owed_paths` rows: the new folders of moved titles that Sonarr or Radarr has
 * not taken yet.
 *
 * A row holds the folder the service held the item at before the first move it missed. A later
 * move of the same title keeps that folder, because the service still holds the item there.
 */
class MediaManagerOwedPathRepository
{
    private const string SELECT = 'SELECT o.media_title_id, o.connection_id, o.remote_id, o.from_path, o.owed_at, o.last_error, mt.title_path
                                     FROM mediamanager_owed_paths o
                                     JOIN media_titles mt ON mt.id = o.media_title_id';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Records that the service owes the title its new folder.
     *
     * @return Result<int>
     */
    public function owe(int $mediaTitleId, int $connectionId, int $remoteId, string $fromPath, string $now): Result
    {
        return $this->runner->execute(
            'INSERT INTO mediamanager_owed_paths (media_title_id, connection_id, remote_id, from_path, owed_at)
             VALUES (:media_title_id, :connection_id, :remote_id, :from_path, :now)
             ON CONFLICT(media_title_id, connection_id) DO UPDATE SET
                 from_path = CASE WHEN remote_id = excluded.remote_id THEN from_path ELSE excluded.from_path END,
                 owed_at = CASE WHEN remote_id = excluded.remote_id THEN owed_at ELSE excluded.owed_at END,
                 remote_id = excluded.remote_id',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
                ':remote_id'      => [(string) $remoteId, SQLITE3_TEXT],
                ':from_path'      => [PathNormalizer::normalize($fromPath), SQLITE3_TEXT],
                ':now'            => [$now, SQLITE3_TEXT],
            ],
            'owe',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The owed folders of one item of a connection, one per title that moved.
     *
     * @return Result<list<MediaManagerOwedPath>>
     */
    public function forItem(int $connectionId, int $remoteId): Result
    {
        return $this->rows(
            self::SELECT . ' WHERE o.connection_id = :connection_id AND o.remote_id = :remote_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':remote_id' => [(string) $remoteId, SQLITE3_TEXT]],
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
            self::SELECT . ' WHERE o.connection_id = :connection_id ORDER BY o.owed_at, o.media_title_id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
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
            'DELETE FROM mediamanager_owed_paths WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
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
        return $this->runner->execute(
            'UPDATE mediamanager_owed_paths SET attempted_at = :now, last_error = :error
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            [
                ':now'            => [$now, SQLITE3_TEXT],
                ':error'          => [$error, SQLITE3_TEXT],
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
            ],
            'markAttempted',
            LogCategory::forClass(self::class),
        );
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

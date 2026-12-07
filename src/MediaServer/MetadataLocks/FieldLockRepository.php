<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Config\SettingsRegistry;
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
use App\Core\Utils\RowCast;

/** Keeps the locks the app set, so that undo and Unlock take away those and no others. */
class FieldLockRepository
{
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Keeps locks in place of those kept of the same fields, each in a new row. The caller keeps them
     * before it asks the server, so a run that is killed strands none.
     *
     * @param list<FieldLock> $locks
     * @return Result<int>
     */
    public function keep(array $locks): Result
    {
        return $this->each($locks, 'metadata locks kept', fn(FieldLock $lock): Result => $this->runner->execute(
            'INSERT OR REPLACE INTO mediaserver_field_locks (connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, job_id, locked_at)
             VALUES (:connection_id, :server_id, :show_remote_id, :remote_id, :kind, :field, :text_hash, :job_id, :locked_at)',
            [
                ':connection_id'  => [$lock->connectionId, SQLITE3_INTEGER],
                ':server_id'      => [$lock->serverId, SQLITE3_TEXT],
                ':show_remote_id' => [$lock->showId, SQLITE3_TEXT],
                ':remote_id'      => [$lock->remoteId, SQLITE3_TEXT],
                ':kind'           => [$lock->kind->value, SQLITE3_TEXT],
                ':field'          => [$lock->field->value, SQLITE3_TEXT],
                ':text_hash'      => [$lock->textHash, SQLITE3_TEXT],
                ':job_id'         => $lock->jobId === null ? [null, SQLITE3_NULL] : [$lock->jobId, SQLITE3_INTEGER],
                ':locked_at'      => [DbClock::now(), SQLITE3_TEXT],
            ],
            'metadata lock kept',
            LogCategory::forClass(self::class),
        ));
    }

    /**
     * Forgets locks as they were kept. One another run kept anew since is that run's and stays.
     *
     * @param list<FieldLock> $locks
     * @return Result<int>
     */
    public function forget(array $locks): Result
    {
        return $this->each($locks, 'metadata locks forgotten', fn(FieldLock $lock): Result => $lock->row > 0
            ? $this->runner->execute(
                'DELETE FROM mediaserver_field_locks WHERE id = :id',
                [':id' => [$lock->row, SQLITE3_INTEGER]],
                'metadata lock forgotten',
                LogCategory::forClass(self::class),
            )
            : $this->runner->execute(
                'DELETE FROM mediaserver_field_locks
                  WHERE connection_id = :connection_id AND server_id = :server_id AND remote_id = :remote_id AND field = :field AND job_id IS :job_id',
                [
                    ':connection_id' => [$lock->connectionId, SQLITE3_INTEGER],
                    ':server_id'     => [$lock->serverId, SQLITE3_TEXT],
                    ':remote_id'     => [$lock->remoteId, SQLITE3_TEXT],
                    ':field'         => [$lock->field->value, SQLITE3_TEXT],
                    ':job_id'        => $lock->jobId === null ? [null, SQLITE3_NULL] : [$lock->jobId, SQLITE3_INTEGER],
                ],
                'metadata lock forgotten',
                LogCategory::forClass(self::class),
            ));
    }

    /**
     * The locks kept of a series of a server, or those one run set. Another server at the connection's
     * address has items of the same numbers, so its locks are not these.
     *
     * @return Result<list<FieldLock>>
     */
    public function ofShow(int $connectionId, string $serverId, string $showId, ?int $jobId = null): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT * FROM mediaserver_field_locks WHERE connection_id = :connection_id AND server_id = :server_id AND show_remote_id = :show_remote_id'
                . ($jobId === null ? '' : ' AND job_id = :job_id') . ' ORDER BY id',
            [
                ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
                ':server_id'      => [$serverId, SQLITE3_TEXT],
                ':show_remote_id' => [$showId, SQLITE3_TEXT],
            ] + ($jobId === null ? [] : [':job_id' => [$jobId, SQLITE3_INTEGER]]),
            'metadata locks of a series',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(FieldLock::fromRow(...), $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * How many locks of these series, or of the run, the connection kept on another server than this one.
     * Those stay kept until the connection reaches their server again.
     *
     * @param list<string> $showIds
     * @return Result<int>
     */
    public function elsewhere(int $connectionId, string $serverId, array $showIds, ?int $jobId): Result
    {
        $of = $jobId === null
            ? SqlFragment::inList('show_remote_id', $showIds === [] ? [''] : $showIds, new SqlPlaceholderAllocator())
            : new SqlFragment('job_id = :job_id', [':job_id' => [$jobId, SQLITE3_INTEGER]]);

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM mediaserver_field_locks WHERE connection_id = :connection_id AND server_id <> :server_id AND ' . $of->sql,
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':server_id' => [$serverId, SQLITE3_TEXT], ...$of->bindings],
            'metadata locks of another server',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * What undo would unlock of each of these runs.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, LockedCounts>> by run
     */
    public function countsOfRuns(array $jobIds): Result
    {
        $counts = [];
        foreach (array_chunk($jobIds, SettingsRegistry::METADATA_LOCK_BATCH_SIZE) as $chunk) {
            $in = SqlFragment::inList('job_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                "SELECT job_id, SUM(field = 'title') AS titles, SUM(field = 'summary') AS summaries,
                        COUNT(DISTINCT CASE WHEN kind <> :of_movie THEN connection_id || ':' || show_remote_id END) AS series,
                        COUNT(DISTINCT CASE WHEN kind = :of_movie THEN connection_id || ':' || show_remote_id END) AS movies,
                        COUNT(DISTINCT CASE WHEN kind = :of_show THEN connection_id || ':' || remote_id END) AS shows,
                        COUNT(DISTINCT CASE WHEN kind = :of_season THEN connection_id || ':' || remote_id END) AS seasons,
                        COUNT(DISTINCT CASE WHEN kind = :of_episode THEN connection_id || ':' || remote_id END) AS episodes,
                        COUNT(DISTINCT CASE WHEN kind = :of_movie THEN connection_id || ':' || remote_id END) AS movie_items
                   FROM mediaserver_field_locks WHERE " . $in->sql . ' GROUP BY job_id',
                $in->bindings + [
                    ':of_episode' => [LockItemKind::Episode->value, SQLITE3_TEXT],
                    ':of_season'  => [LockItemKind::Season->value, SQLITE3_TEXT],
                    ':of_show'    => [LockItemKind::Show->value, SQLITE3_TEXT],
                    ':of_movie'   => [LockItemKind::Movie->value, SQLITE3_TEXT],
                ],
                'metadata locks of runs',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $counts[RowCast::int($row['job_id'] ?? null)] = new LockedCounts(
                    RowCast::int($row['series'] ?? null),
                    RowCast::int($row['movies'] ?? null),
                    RowCast::int($row['titles'] ?? null),
                    RowCast::int($row['summaries'] ?? null),
                    array_filter([
                        LockItemKind::Show->value    => RowCast::int($row['shows'] ?? null),
                        LockItemKind::Season->value  => RowCast::int($row['seasons'] ?? null),
                        LockItemKind::Episode->value => RowCast::int($row['episodes'] ?? null),
                        LockItemKind::Movie->value   => RowCast::int($row['movie_items'] ?? null),
                    ]),
                );
            }
        }

        return Result::successWithArray($counts, '', LogLevel::Debug);
    }

    /**
     * What the app locked of a title, one for each connected server.
     *
     * @return Result<list<TitleLocks>>
     */
    public function ofTitle(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT c.type, c.name, MAX(l.locked_at) AS locked_at, SUM(l.field = 'title') AS titles, SUM(l.field = 'summary') AS summaries,
                    COUNT(DISTINCT CASE WHEN l.kind = :of_episode THEN l.remote_id END) AS episodes,
                    COUNT(DISTINCT CASE WHEN l.kind = :of_season THEN l.remote_id END) AS seasons,
                    COUNT(DISTINCT CASE WHEN l.kind = :of_show THEN l.remote_id END) AS shows,
                    COUNT(DISTINCT CASE WHEN l.kind = :of_movie THEN l.remote_id END) AS movies
               FROM (SELECT connection_id, remote_id FROM mediaserver_titles WHERE media_title_id = :media_title_id
                      UNION
                     SELECT k.connection_id, k.show_remote_id
                       FROM media_entries me
                       JOIN mediaserver_entries e ON e.media_entry_id = me.id
                       JOIN mediaserver_field_locks k ON k.connection_id = e.connection_id AND k.remote_id = e.remote_id
                      WHERE me.media_title_id = :media_title_id) s
               JOIN mediaserver_field_locks l ON l.connection_id = s.connection_id AND l.show_remote_id = s.remote_id
               JOIN connections c ON c.id = l.connection_id AND c.deleted_at IS NULL
              GROUP BY c.id
              ORDER BY c.name COLLATE NOCASE, c.id",
            [
                ':media_title_id' => [$titleId, SQLITE3_INTEGER],
                ':of_episode'     => [LockItemKind::Episode->value, SQLITE3_TEXT],
                ':of_season'      => [LockItemKind::Season->value, SQLITE3_TEXT],
                ':of_show'        => [LockItemKind::Show->value, SQLITE3_TEXT],
                ':of_movie'       => [LockItemKind::Movie->value, SQLITE3_TEXT],
            ],
            'metadata locks of a title',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(TitleLocks::fromRow(...), $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * The folders of the titles whose items a run locked. A series that holds two folders on the server
     * is one title's there, and the episodes say the other.
     *
     * @return Result<list<string>>
     */
    public function titlePathsOfRun(int $jobId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT /* bulk-read-allow: one path per title one run locked, at most one per title */ DISTINCT mt.title_path
               FROM mediaserver_field_locks l
               JOIN mediaserver_titles s ON s.connection_id = l.connection_id AND s.remote_id = l.show_remote_id
               JOIN media_titles mt ON mt.id = s.media_title_id
              WHERE l.job_id = :job_id
              UNION
             SELECT mt.title_path
               FROM mediaserver_field_locks l
               JOIN mediaserver_entries e ON e.connection_id = l.connection_id AND e.remote_id = l.remote_id
               JOIN media_entries me ON me.id = e.media_entry_id
               JOIN media_titles mt ON mt.id = me.media_title_id
              WHERE l.job_id = :job_id
              ORDER BY 1',
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'folders a run locked',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_values(array_filter(
            array_map(static fn(array $row): string => RowCast::string($row['title_path'] ?? null), $rows->getValue()),
            static fn(string $path): bool => $path !== '',
        )), '', LogLevel::Debug);
    }

    /**
     * Writes all of them or none.
     *
     * @param list<FieldLock> $locks
     * @param callable(FieldLock): Result<int> $write
     * @return Result<int>
     */
    private function each(array $locks, string $what, callable $write): Result
    {
        if ($locks === []) {
            return Result::successWithInt(0, '', LogLevel::Debug);
        }
        $failure = null;
        $written = $this->transactions->runImmediate(function () use ($locks, $write, &$failure): int|false {
            foreach ($locks as $lock) {
                $done = $write($lock);
                if ($done->isFailure()) {
                    $failure = $done;

                    return false;
                }
            }

            return count($locks);
        }, $what);
        if ($failure instanceof Result) {
            return $failure;
        }

        return is_int($written)
            ? Result::successWithInt($written, '', LogLevel::Debug)
            : Result::databaseFailure('The locks could not be kept.')->withCategory(LogCategory::forClass(self::class));
    }
}

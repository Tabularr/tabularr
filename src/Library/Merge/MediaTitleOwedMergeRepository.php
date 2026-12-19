<?php

declare(strict_types=1);

namespace App\Library\Merge;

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
use App\Library\Owed\OwedWorkLedger;

/**
 * The titles a source's data was deleted from and that are not yet merged again, the rows of the
 * reason {@see OwedWorkLedger::TITLE_MERGE} in the owed work ledger, and the connections whose titles
 * are not yet owed a merge, the rows of {@see OwedWorkLedger::CONNECTION_TITLE_MERGES}. See
 * docs/METADATA_SOURCES.md "A source's data goes away".
 *
 * A delete of a source's data writes its titles in its own transaction, so the debt commits with the
 * delete or not at all. A merge that finishes settles a title only at the number of the ledger's write
 * it read, so a title deleted from again while it merged stays owed. A stopped process or a failed
 * merge leaves the rows, and the next sweep or scan merges them.
 *
 * The detail is `0` for a title that only gained a source's values, which a plain merge settles. A
 * title that also lost some keeps `1`.
 */
class MediaTitleOwedMergeRepository
{
    /**
     * The titles a connection's rows name, one select per table the merge reads, each with a `%s`
     * where the condition on `s.connection_id` goes.
     */
    private const array CONNECTION_TITLE_SOURCES = [
        'SELECT s.media_title_id FROM metadataprovider_titles s WHERE %s',
        'SELECT s.media_title_id FROM mediamanager_titles s WHERE %s',
        'SELECT v.media_title_id FROM mediamanager_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE %s',
        'SELECT e.media_title_id FROM mediamanager_entries s JOIN media_entries e ON e.id = s.media_entry_id WHERE %s',
        'SELECT s.media_title_id FROM mediaserver_titles s WHERE %s',
        'SELECT v.media_title_id FROM mediaserver_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE %s',
        'SELECT e.media_title_id FROM mediaserver_entries s JOIN media_entries e ON e.id = s.media_entry_id WHERE %s',
    ];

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
     * Records that these titles owe a merge. Called inside the transaction that deletes their
     * source's data, it commits with that delete.
     *
     * @param list<int> $titleIds
     * @param bool $dataWent False when the titles only gained values.
     * @return Result<null>
     */
    public function owe(array $titleIds, bool $dataWent = true): Result
    {
        $now = DbClock::now();
        foreach (array_chunk(array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0))), 400) as $chunk) {
            $written = $this->ledger->write(function (int $seq) use ($chunk, $now, $dataWent): Result {
                $values = [];
                $bindings = [
                    ':reason'    => [OwedWorkLedger::TITLE_MERGE, SQLITE3_TEXT],
                    ':owed_at'   => [$now, SQLITE3_TEXT],
                    ':data_went' => [$dataWent ? '1' : '0', SQLITE3_TEXT],
                    ':seq'       => [$seq, SQLITE3_INTEGER],
                ];
                foreach ($chunk as $index => $titleId) {
                    $values[] = "(:reason, '', :t" . $index . ", '', :data_went, :owed_at, :seq)";
                    $bindings[':t' . $index] = [$titleId, SQLITE3_INTEGER];
                }

                return $this->runner->execute(
                    /* sql-identifier: the VALUES list is placeholders built above */
                    'INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq) VALUES ' . implode(', ', $values)
                    . ' ON CONFLICT(reason, source, subject_id, subject_path) DO UPDATE SET written_at = excluded.written_at, written_seq = excluded.written_seq,
                        detail = MAX(detail, excluded.detail)',
                    $bindings,
                    'owe title merges',
                    LogCategory::forClass(self::class),
                );
            }, 'owe title merges');
            if ($written->isFailure()) {
                return $written;
            }
        }

        /** @var Result<null> */
        return Result::success('Owed merges recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Owes a merge of the titles among these whose NFO file names people, because the cast another
     * source gave went and the file's fill in. They gain values alone.
     *
     * @param list<int> $titleIds
     * @return Result<null>
     */
    public function oweWhereNfoFilesNamePeople(array $titleIds): Result
    {
        $named = [];
        foreach (array_chunk($titleIds, 400) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchColumnList(
                'SELECT media_title_id FROM nfo_titles WHERE is_winner = 1 AND people_json IS NOT NULL AND ' . $in->sql,
                $in->bindings,
                'titles whose NFO files name people',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return Result::databaseFailure($rows->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $named = [...$named, ...array_map(RowCast::int(...), $rows->getValue())];
        }

        return $this->owe(array_values($named), false);
    }

    /**
     * Owes a merge of every title a connection holds a title, season, or episode of.
     *
     * @return Result<null>
     */
    public function oweConnection(int $connectionId): Result
    {
        $written = $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             SELECT :reason, '', media_title_id, '', '1', :owed_at, :seq FROM (
                 SELECT media_title_id FROM metadataprovider_titles WHERE connection_id = :connection_id
                 UNION SELECT media_title_id FROM mediaserver_titles WHERE connection_id = :connection_id
                 UNION SELECT v.media_title_id FROM mediaserver_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE s.connection_id = :connection_id
                 UNION SELECT e.media_title_id FROM mediaserver_entries s JOIN media_entries e ON e.id = s.media_entry_id WHERE s.connection_id = :connection_id
                 UNION SELECT media_title_id FROM mediamanager_titles WHERE connection_id = :connection_id
                 UNION SELECT v.media_title_id FROM mediamanager_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE s.connection_id = :connection_id
                 UNION SELECT e.media_title_id FROM mediamanager_entries s JOIN media_entries e ON e.id = s.media_entry_id WHERE s.connection_id = :connection_id
             ) WHERE true
             ON CONFLICT(reason, source, subject_id, subject_path) DO UPDATE SET written_at = excluded.written_at, written_seq = excluded.written_seq, detail = '1'",
            [
                ':reason'        => [OwedWorkLedger::TITLE_MERGE, SQLITE3_TEXT],
                ':owed_at'       => [DbClock::now(), SQLITE3_TEXT],
                ':seq'           => [$seq, SQLITE3_INTEGER],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
            ],
            'owe the merges of a connection',
            LogCategory::forClass(self::class),
        ), 'owe the merges of a connection');
        if ($written->isFailure()) {
            return $written;
        }

        /** @var Result<null> */
        return Result::success('Owed merges recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records that these connections were turned on or off, deleted, marked missing, or brought
     * back, which moves which metadata provider, media manager, or media server row their titles
     * read, so every title they hold a row of owes a plain merge. It runs inside the transaction
     * of the change and writes one row for each connection rather than one for each title, because
     * reading a media server's titles took over 4 seconds on a large library, and
     * {@see oweRecordedConnections()} owes the titles later. A connection that holds no title row,
     * which one seek of each source tells, such as one the save adds, gets no row, so it leaves
     * nothing waiting and asks for no run. A connection recorded again takes the number of the new
     * write, so a run that is owing its titles from the earlier record leaves the new one.
     *
     * @param non-empty-list<int> $connectionIds
     * @return Result<null>
     */
    public function recordConnectionsChangingUse(array $connectionIds): Result
    {
        $deleteIn = SqlFragment::inList('subject_id', $connectionIds, new SqlPlaceholderAllocator());
        $cleared = $this->runner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND ' . $deleteIn->sql,
            [':reason' => [OwedWorkLedger::CONNECTION_TITLE_MERGES, SQLITE3_TEXT], ...$deleteIn->bindings],
            'clear the earlier record of connections turned on or off',
            LogCategory::forClass(self::class),
        );
        if ($cleared->isFailure()) {
            return $cleared;
        }
        $in = SqlFragment::inList('c.id', $connectionIds, new SqlPlaceholderAllocator());
        $holds = implode(' OR ', array_map(
            static fn(string $source): string => 'EXISTS (' . sprintf($source, 's.connection_id = c.id') . ')',
            self::CONNECTION_TITLE_SOURCES,
        ));
        $recorded = $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
            /* sql-identifier: the sources are the constant's literal SQL, and the list is placeholders */
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq)
             SELECT :reason, '', c.id, '', :now, :seq FROM connections c WHERE " . $in->sql . ' AND (' . $holds . ') ORDER BY c.id',
            [':reason' => [OwedWorkLedger::CONNECTION_TITLE_MERGES, SQLITE3_TEXT], ':now' => [DbClock::now(), SQLITE3_TEXT], ':seq' => [$seq, SQLITE3_INTEGER], ...$in->bindings],
            'record connections turned on or off',
            LogCategory::forClass(self::class),
        ), 'record connections turned on or off');
        if ($recorded->isFailure()) {
            return $recorded;
        }

        /** @var Result<null> */
        return Result::success('Connections turned on or off recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Owes a plain merge of every title each recorded connection holds a row of, a title held only
     * through a season or an episode included, and settles each record once its titles are owed.
     *
     * The titles of a connection are read outside any write transaction, because the read takes
     * seconds for a media server on a large library, and owed {@see SettingsRegistry::METADATA_MERGE_CHUNK}
     * at a time, each in a short write of its own. A title already owed for data that went keeps
     * that debt, and it takes the number of the new write, so a merge running now does not settle it. The
     * records are read once, so a connection recorded again while its titles are owed keeps its
     * new record for the next call, which owes them again under the latest change. A failure
     * leaves the record for the next call.
     *
     * @return Result<int> The titles owed a merge.
     */
    public function oweRecordedConnections(): Result
    {
        $records = $this->runner->fetchAll(
            'SELECT written_seq, subject_id AS connection_id FROM scan_owed_work_items WHERE reason = :reason ORDER BY written_seq, subject_id',
            [':reason' => [OwedWorkLedger::CONNECTION_TITLE_MERGES, SQLITE3_TEXT]],
            'connections turned on or off whose titles owe a merge',
            LogCategory::forClass(self::class),
        );
        if ($records->isFailure()) {
            return $records;
        }
        $owed = 0;
        foreach ($records->getValue() as $record) {
            $titles = $this->runner->fetchColumnList(
                /* sql-identifier: connectionTitlesSql() is the constant's literal SQL around one placeholder */
                self::connectionTitlesSql(),
                [':connection_id' => [RowCast::int($record['connection_id'] ?? null), SQLITE3_INTEGER]],
                'the titles of a connection turned on or off',
                LogCategory::forClass(self::class),
            );
            if ($titles->isFailure()) {
                return $titles;
            }
            foreach (array_chunk(array_map(RowCast::int(...), $titles->getValue()), SettingsRegistry::METADATA_MERGE_CHUNK) as $chunk) {
                $written = $this->owe($chunk, false);
                if ($written->isFailure()) {
                    return $written;
                }
            }
            $settled = $this->runner->execute(
                'DELETE FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :connection_id AND written_seq = :written_seq',
                [
                    ':reason'        => [OwedWorkLedger::CONNECTION_TITLE_MERGES, SQLITE3_TEXT],
                    ':connection_id' => [RowCast::int($record['connection_id'] ?? null), SQLITE3_INTEGER],
                    ':written_seq'   => [RowCast::int($record['written_seq'] ?? null), SQLITE3_INTEGER],
                ],
                'settle the record of a connection turned on or off',
                LogCategory::forClass(self::class),
            );
            if ($settled->isFailure()) {
                return $settled;
            }
            $owed += count($titles->getValue());
        }

        return Result::successWithInt($owed, 'Titles of connections turned on or off owed a merge.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every title the connection `:connection_id` holds a row of, through a title, a season, or an
     * episode, once each.
     */
    public static function connectionTitlesSql(): string
    {
        return 'SELECT media_title_id FROM (' . implode(' UNION ', array_map(
            static fn(string $source): string => sprintf($source, 's.connection_id = :connection_id'),
            self::CONNECTION_TITLE_SOURCES,
        )) . ')';
    }

    /**
     * Whether a connection turned on or off still waits for its titles to be owed a merge.
     *
     * @return Result<bool>
     */
    public function anyConnectionRecorded(): Result
    {
        return $this->runner->exists(
            'SELECT 1 FROM scan_owed_work_items WHERE reason = :reason',
            [':reason' => [OwedWorkLedger::CONNECTION_TITLE_MERGES, SQLITE3_TEXT]],
            'any connection turned on or off',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether any title is owed a merge, or a connection turned on or off waits for its titles to
     * be owed one.
     *
     * @return Result<bool>
     */
    public function anyOwed(): Result
    {
        return $this->runner->exists(
            'SELECT 1 FROM scan_owed_work_items WHERE reason IN (:title, :connection)',
            [':title' => [OwedWorkLedger::TITLE_MERGE, SQLITE3_TEXT], ':connection' => [OwedWorkLedger::CONNECTION_TITLE_MERGES, SQLITE3_TEXT]],
            'any title owed a merge',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many titles are owed a merge, which a scan's bar prices its merge by.
     *
     * @return Result<int>
     */
    public function count(): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = :reason',
            [':reason' => [OwedWorkLedger::TITLE_MERGE, SQLITE3_TEXT]],
            'titles owed a merge',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Up to `$limit` owed titles, oldest first, each with the number of the ledger's write a settle
     * must match.
     *
     * @return Result<array<int, int>> Title id to the number of its last write.
     */
    public function owed(int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT subject_id AS media_title_id, written_seq FROM scan_owed_work_items WHERE reason = :reason ORDER BY written_at, subject_id LIMIT :limit',
            [':reason' => [OwedWorkLedger::TITLE_MERGE, SQLITE3_TEXT], ':limit' => [$limit, SQLITE3_INTEGER]],
            'owed title merges',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $out[RowCast::int($row['media_title_id'] ?? null)] = RowCast::int($row['written_seq'] ?? null);
        }

        return Result::successWithArray($out, 'Owed merges read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The given titles that only gained values.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function onlyGained(array $titleIds): Result
    {
        return $this->amongOwed($titleIds, 0);
    }

    /**
     * The given titles that owe a merge because a source's data went.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function dataWentAmong(array $titleIds): Result
    {
        return $this->amongOwed($titleIds, 1);
    }

    /**
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    private function amongOwed(array $titleIds, int $dataWent): Result
    {
        $found = [];
        foreach (array_chunk($titleIds, 400) as $chunk) {
            $in = SqlFragment::inList('subject_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchColumnList(
                'SELECT subject_id FROM scan_owed_work_items WHERE reason = :reason AND detail = :data_went AND ' . $in->sql,
                [':reason' => [OwedWorkLedger::TITLE_MERGE, SQLITE3_TEXT], ':data_went' => [(string) $dataWent, SQLITE3_TEXT], ...$in->bindings],
                'owed merges by what they owe',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            $found = [...$found, ...array_map(RowCast::int(...), $rows->getValue())];
        }

        return Result::successWithArray(array_values($found), 'Owed merges read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the rows a merge repaid, each only at the number of the ledger's write that merge read.
     *
     * @param array<int, int> $generations Title id to the number of its last write, from {@see owed()}.
     * @return Result<null>
     */
    public function settle(array $generations): Result
    {
        foreach (array_chunk($generations, 200, true) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $clauses = [];
            $bindings = [':reason' => [OwedWorkLedger::TITLE_MERGE, SQLITE3_TEXT]];
            foreach ($chunk as $titleId => $generation) {
                $title = SqlFragment::inList('subject_id', [$titleId], $allocator);
                $at = SqlFragment::inList('written_seq', [$generation], $allocator);
                $clauses[] = '(' . $title->sql . ' AND ' . $at->sql . ')';
                $bindings = [...$bindings, ...$title->bindings, ...$at->bindings];
            }
            $deleted = $this->runner->execute(
                /* sql-identifier: the clauses are placeholders built above */
                'DELETE FROM scan_owed_work_items WHERE reason = :reason AND (' . implode(' OR ', $clauses) . ')',
                $bindings,
                'settle title merges',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        /** @var Result<null> */
        return Result::success('Owed merges settled.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DueTime;
use App\Core\Utils\FolderRoots;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Owed\RenamedFileReads;

/**
 * The files a scan changed that a media server had not listed when the scan read their titles,
 * the rows of the reason {@see OwedWorkLedger::MEDIA_SERVER_READ} in the owed work ledger.
 *
 * A row names one file and one media-server connection, the title to read again, and when: the
 * connection is its source, the file its subject, and the title folder its path. A clock row falls
 * due at its due time. A library row names a server library in its detail and waits on its next
 * scan, and the row's attempts count the reads, or the scans a library row saw. The row goes when
 * the server lists the file, when the file is no longer live, or when its reads run out. One file
 * and one connection hold one row, so a write that finds the pair under another title folder keeps
 * that row. A statement that reads a partial index of the ledger names the reason in its text,
 * because SQLite reads a partial index only for a condition written in the statement.
 *
 * @phpstan-type OwedRead = array{connection_id: int, media_file_id: int, title_path: string, reads: int, app_change: bool, owed_at: string}
 * @phpstan-type LibraryWait = array{connection_id: int, media_file_id: int, title_path: string, reads: int, owed_at: string, remote_library_id: string, library_mark: string, scan_mark: string, first_fill: bool, file_mtime: int}
 * @phpstan-type MovedLibraryWait = array{connection_id: int, media_file_id: int, title_path: string, reads: int, owed_at: string, remote_library_id: string, library_mark: string, scan_mark: string, first_fill: bool, file_mtime: int, library_mark_now: string, scan_mark_now: string}
 * @phpstan-type LibraryWaitFile = array{media_file_id: int, title_path: string, remote_library_id: string, library_mark: string, scan_mark: string, first_fill: bool}
 */
class MediaServerOwedReadRepository
{
    /** How many rows {@see record()} and {@see recordLibraryWaits()} write in one transaction. */
    private const int ROWS_PER_TRANSACTION = 500;

    /** The columns of a clock row as the caller takes it, from the ledger row `p`. */
    private const string OWED_READ = "CAST(p.source AS INTEGER) AS connection_id, p.subject_id AS media_file_id, p.subject_path AS title_path,
                    p.attempts AS reads, json_extract(p.detail, '$.app_change') AS app_change, p.written_at AS owed_at";

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
        private readonly OwedWorkLedger $ledger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The `connections`-table id of each config key that has a row.
     *
     * @param list<string> $configKeys
     * @return Result<array<string, int>> config key to id
     */
    public function connectionIds(array $configKeys): Result
    {
        $keys = array_values(array_unique(array_filter($configKeys, static fn(string $key): bool => trim($key) !== '')));
        if ($keys === []) {
            return Result::successWithArray([]);
        }

        $params = [];
        $placeholders = [];
        foreach ($keys as $index => $key) {
            $placeholders[] = ':key' . $index;
            $params[':key' . $index] = [$key, SQLITE3_TEXT];
        }
        /* sql-identifier: the IN list is placeholders built above, with every value bound */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, config_key FROM connections WHERE config_key IN (' . implode(', ', $placeholders) . ')',
            $params,
            'connectionIds',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        $ids = [];
        foreach ($fetch->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            if ($id > 0) {
                $ids[RowCast::string($row['config_key'] ?? null)] = $id;
            }
        }

        return Result::successWithArray($ids);
    }

    /**
     * The live media files among `$mediaFileIds` that carry media rather than accompany it and
     * hold no file row from this connection, with their paths, title paths, libraries and mtimes.
     *
     * @param list<int> $mediaFileIds
     * @return Result<list<array{media_file_id: int, file_path: string, title_path: string, library_id: ?int, file_mtime: int}>>
     */
    public function undecoratedFiles(int $connectionId, array $mediaFileIds): Result
    {
        $ids = array_values(array_unique(array_filter($mediaFileIds, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return Result::successWithArray([]);
        }

        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $ids = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $params = [':cid' => [$connectionId, SQLITE3_INTEGER]] + $ids->bindings;
            $extensionPlaceholders = [];
            foreach (FileTypeService::primaryMediaExtensions() as $index => $extension) {
                $extensionPlaceholders[] = ':ext' . $index;
                $params[':ext' . $index] = [$extension, SQLITE3_TEXT];
            }
            /* sql-identifier: the IN lists are placeholders built above, with every value bound */
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT mf.id AS media_file_id, mf.file_path AS file_path, mt.title_path AS title_path, mf.library_id AS library_id, mf.file_mtime AS file_mtime
                   FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                   JOIN media_titles mt ON mt.id = mi.media_title_id
                  WHERE mf.id IN (' . $ids->sql . ')
                    AND mf.deleted_at IS NULL
                    AND lower(mf.file_extension) IN (' . implode(', ', $extensionPlaceholders) . ')
                    AND NOT EXISTS (SELECT 1 FROM mediaserver_files f
                                     WHERE f.media_file_id = mf.id AND f.connection_id = :cid)',
                $params,
                'undecoratedFiles',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return $fetch;
            }
            foreach ($fetch->getValue() as $row) {
                $titlePath = RowCast::string($row['title_path'] ?? null);
                if ($titlePath === '') {
                    continue;
                }
                $out[] = [
                    'media_file_id' => RowCast::int($row['media_file_id'] ?? null),
                    'file_path'     => RowCast::string($row['file_path'] ?? null),
                    'title_path'    => $titlePath,
                    'library_id'    => RowCast::nullableInt($row['library_id'] ?? null),
                    'file_mtime'    => RowCast::int($row['file_mtime'] ?? null),
                ];
            }
        }

        return Result::successWithArray($out);
    }

    /**
     * The title paths among `$titlePaths` whose title the connection holds while it lists none
     * of the title's live files. The server holds such a title at another folder, as after a
     * rename it has not scanned since.
     *
     * @param list<string> $titlePaths
     * @return Result<array<string, true>>
     */
    public function titlesHeldWithNoFileListed(int $connectionId, array $titlePaths): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titlePaths)), 500) as $chunk) {
            $in = SqlBoundList::in('mt.title_path', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: the IN list is a SqlFragment run of bound placeholders */
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT mt.title_path FROM media_titles mt
                  WHERE ' . $in->sql . '
                    AND EXISTS (SELECT 1 FROM mediaserver_titles t WHERE t.media_title_id = mt.id AND t.connection_id = :cid)
                    AND NOT EXISTS (SELECT 1 FROM media_items mi
                                      JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                                      JOIN mediaserver_files f ON f.media_file_id = mf.id AND f.connection_id = :cid
                                     WHERE mi.media_title_id = mt.id)',
                [':cid' => [$connectionId, SQLITE3_INTEGER], ...$in->bindings],
                'titlesHeldWithNoFileListed',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return $fetch;
            }
            foreach ($fetch->getValue() as $row) {
                $out[RowCast::string($row['title_path'] ?? null)] = true;
            }
        }

        return Result::successWithArray($out);
    }

    /**
     * Whether the connection lists any live file of the library. A server that lists one has
     * scanned the library's folders.
     *
     * @return Result<bool>
     */
    public function listsAnyFileOf(int $connectionId, int $libraryId): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_files mf
                              JOIN mediaserver_files f ON f.media_file_id = mf.id AND f.connection_id = :cid
                             WHERE mf.library_id = :library AND mf.deleted_at IS NULL)',
            [':cid' => [$connectionId, SQLITE3_INTEGER], ':library' => [$libraryId, SQLITE3_INTEGER]],
            'listsAnyFileOf',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithBool($fetch->getValue() === 1);
    }

    /**
     * Records files a connection has not listed, first read due at `$firstReadAt`. A file
     * already recorded keeps its row and its count of reads. The rows are written
     * {@see self::ROWS_PER_TRANSACTION} to a transaction, see {@see writeInBatches()}.
     *
     * @param list<array{media_file_id: int, title_path: string}> $files
     * @return Result<int> the rows written
     */
    public function record(int $connectionId, array $files, string $now, string $firstReadAt, bool $appChange): Result
    {
        // A file a row holds under another title folder keeps that row, as one row of each file and
        // connection did when the pair was the key, and takes the change Tabularr made.
        return $this->writeInBatches($files, function (array $file, int $seq) use ($connectionId, $now, $firstReadAt, $appChange): Result {
            $params = [
                ':reason'     => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                ':cid'        => [(string) $connectionId, SQLITE3_TEXT],
                ':fid'        => [$file['media_file_id'], SQLITE3_INTEGER],
                ':title_path' => [$file['title_path'], SQLITE3_TEXT],
                ':now'        => [$now, SQLITE3_TEXT],
                ':next'       => [$firstReadAt, SQLITE3_TEXT],
                ':app_change' => [$appChange ? 1 : 0, SQLITE3_INTEGER],
                ':seq'        => [$seq, SQLITE3_INTEGER],
            ];
            $marked = $appChange ? $this->sqliteStatementRunner->execute(
                "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.app_change', 1), written_seq = :seq
                  WHERE reason = :reason AND source = :cid AND subject_id = :fid AND json_extract(detail, '$.app_change') = 0",
                [':reason' => $params[':reason'], ':cid' => $params[':cid'], ':fid' => $params[':fid'], ':seq' => $params[':seq']],
                'record',
                LogCategory::forClass(self::class),
            ) : Result::successWithInt(0);
            if ($marked->isFailure()) {
                return $marked;
            }
            $added = $this->sqliteStatementRunner->execute(
                "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, due_at, written_at, written_seq)
                 SELECT :reason, :cid, :fid, :title_path,
                        json_object('rescan_asked_at', NULL, 'app_change', :app_change, 'remote_library_id', NULL, 'library_mark', NULL, 'scan_mark', NULL, 'first_fill', 0),
                        0, :next, :now, :seq
                  WHERE NOT EXISTS (SELECT 1 FROM scan_owed_work_items WHERE reason = :reason AND source = :cid AND subject_id = :fid)",
                $params,
                'record',
                LogCategory::forClass(self::class),
            );

            return $added->isFailure() ? $added : Result::successWithInt($marked->getValue() + $added->getValue());
        }, 'record', 'pending media-server read', 'pending media-server reads');
    }

    /**
     * Writes one row for each of `$rows` through `$write`, which returns the rows it changed,
     * {@see self::ROWS_PER_TRANSACTION} rows to a transaction that takes one number of the ledger's
     * sequence, and returns how many rows changed in all.
     *
     * A scan records a row for each changed file and media server it has not listed, and a lab
     * scan of a large library's copy recorded the rows of one Emby in 24.7 s with a commit
     * for each row, and in 1.9 s in batches, on a guest running the package. A transaction of
     * every row would hold the write lock for the whole write, which the task's own progress
     * waits on, so the rows go in batches.
     *
     * @template T
     * @param list<T> $rows
     * @param \Closure(T, int): Result<int> $write Takes the row and the number of the ledger's write.
     * @return Result<int>
     */
    private function writeInBatches(array $rows, \Closure $write, string $context, string $singular, string $plural): Result
    {
        $written = 0;
        foreach (array_chunk($rows, self::ROWS_PER_TRANSACTION) as $batch) {
            $applied = $this->ledger->write(function (int $seq) use ($batch, $write): Result {
                $changed = 0;
                foreach ($batch as $row) {
                    $result = $write($row, $seq);
                    if ($result->isFailure()) {
                        return $result;
                    }
                    $changed += $result->getValue();
                }

                return Result::successWithInt($changed);
            }, 'MediaServerOwedReadRepository::' . $context);
            if ($applied->isFailure()) {
                return $applied;
            }
            $value = $applied->getValue();
            if (!is_int($value)) {
                return Result::databaseFailure('Could not record ' . CountFormatter::withNoun(count($batch), $singular, $plural) . '.');
            }
            $written += $value;
        }

        return Result::successWithInt($written, 'Recorded ' . CountFormatter::withNoun($written, $singular, $plural) . '.', LogLevel::Debug);
    }

    /**
     * The clock rows whose next read is due by `$now`, oldest first, and those farther ahead of
     * `$clockNow`, the wall clock, than any read waits, which a clock set back left there. A row
     * that has had every timed read, which only an older build that read more often left, is not
     * due, see {@see clockRowsPastTheirReads()}.
     *
     * With {@see anyLibraryWaits()} it is what a plain scan with nothing pending pays, an
     * indexed seek on an empty table.
     *
     * @return Result<list<OwedRead>>
     */
    public function due(string $now, ?string $clockNow = null): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT ' . self::OWED_READ . "
               FROM scan_owed_work_items p
              WHERE p.reason = :reason
                AND (p.due_at <= :now OR " . DueTime::setBack('p.due_at', ':clock_now', max(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS))->sql . ")
                AND json_extract(p.detail, '$.remote_library_id') IS NULL AND p.attempts < :most
              ORDER BY p.due_at, CAST(p.source AS INTEGER), p.subject_id",
            [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT], ':clock_now' => [$clockNow ?? $now, SQLITE3_TEXT], ':most' => [self::timedReads(), SQLITE3_INTEGER]],
            'due',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithArray(array_map(self::owedRead(...), $fetch->getValue()));
    }

    /**
     * One row of a clock read as the caller takes it.
     *
     * @param array<string, mixed> $row
     * @return OwedRead
     */
    private static function owedRead(array $row): array
    {
        return [
            'connection_id' => RowCast::int($row['connection_id'] ?? null),
            'media_file_id' => RowCast::int($row['media_file_id'] ?? null),
            'title_path'    => RowCast::string($row['title_path'] ?? null),
            'reads'         => RowCast::int($row['reads'] ?? null),
            'app_change'    => RowCast::int($row['app_change'] ?? null) === 1,
            'owed_at'       => RowCast::string($row['owed_at'] ?? null),
        ];
    }

    /**
     * Applies one read to the rows it covered, in one transaction.
     *
     * A row ends when its connection is not in `$readable`, when the connection now has a file
     * row for the file, or when the file is no longer live. A row whose next read count has no
     * entry in `$nextReadAt` has spent its timed reads and is returned in place, for the caller
     * to tie to its library's scans or end. Every other row moves to the time `$nextReadAt`
     * names for its next read count, so the rows one read covered share one due time per count.
     * A row whose answer cannot be read is left as it was, and is returned in `unread`.
     *
     * @param list<OwedRead> $rows
     * @param array<int, true> $readable connection ids whose rows may wait for another read
     * @param array<int, string> $nextReadAt read count to the time that read falls due
     * @param array<int, array<int, string>> $nextReadAtFor by connection id, the read count to a later time that read falls due for that connection, whose server waits longer before it reads
     * @return Result<array{listed: int, dropped: int, waiting: int, spent: list<OwedRead>, unread: list<OwedRead>}>
     */
    public function settle(array $rows, array $readable, array $nextReadAt, array $nextReadAtFor = []): Result
    {
        $outcome = ['listed' => 0, 'dropped' => 0, 'waiting' => 0, 'spent' => [], 'unread' => []];
        if ($rows === []) {
            return Result::successWithArray($outcome);
        }

        $applied = $this->ledger->write(function (int $seq) use ($rows, $readable, $nextReadAt, $nextReadAtFor, &$outcome): Result {
            $outcome = ['listed' => 0, 'dropped' => 0, 'waiting' => 0, 'spent' => [], 'unread' => []];
            foreach ($rows as $row) {
                $connectionId = $row['connection_id'];
                $fileId = $row['media_file_id'];
                $reads = $row['reads'] + 1;
                $answered = isset($readable[$connectionId]) ? $this->isAnswered($connectionId, $fileId) : null;
                if ($answered === null) {
                    $outcome['dropped']++;
                } elseif ($answered->isFailure()) {
                    $outcome['unread'][] = $row;
                    continue;
                } elseif ($answered->getValue()) {
                    $outcome['listed']++;
                } elseif (!isset($nextReadAt[$reads])) {
                    $outcome['spent'][] = $row;
                    continue;
                } else {
                    $postponed = $this->postpone($connectionId, $fileId, $reads, $nextReadAtFor[$connectionId][$reads] ?? $nextReadAt[$reads], $seq);
                    if ($postponed->isFailure()) {
                        return $postponed;
                    }
                    $outcome['waiting']++;
                    continue;
                }
                $forgotten = $this->forget($connectionId, $fileId);
                if ($forgotten->isFailure()) {
                    return $forgotten;
                }
            }

            return Result::successWithBool(true);
        }, 'MediaServerOwedReadRepository::settle');

        if ($applied->isFailure()) {
            return Result::databaseFailure('Could not settle ' . CountFormatter::withNoun(count($rows), 'pending media-server read', 'pending media-server reads') . '.');
        }

        return Result::successWithArray($outcome);
    }

    /**
     * Ends every row of one connection. The no-match check calls it when it is raised,
     * because no read of that connection lists a file until the check clears.
     *
     * @return Result<int> the rows ended
     */
    public function forgetConnection(int $connectionId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason IN (:reason, :ended) AND source = :cid',
            [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':ended' => [OwedWorkLedger::MEDIA_SERVER_UNANSWERED, SQLITE3_TEXT], ':cid' => [(string) $connectionId, SQLITE3_TEXT]],
            'forgetConnection',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether any clock row waits, on any connection.
     *
     * The follow-up duty asks it on every pass, so an empty table costs one indexed probe.
     *
     * @return Result<bool>
     */
    public function anyWaiting(): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT EXISTS (SELECT 1 FROM scan_owed_work_items WHERE reason = :reason AND json_extract(detail, '$.remote_library_id') IS NULL)",
            [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT]],
            'anyWaiting',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithBool($fetch->getValue() === 1);
    }

    /**
     * The earliest time a readable clock row falls due, or an empty string when none waits.
     *
     * A row is readable when its connection is in `$anyIds`, or in `$appOnlyIds` and the row is
     * for a change Tabularr made. The follow-up duty asks this every 15 seconds in the
     * background runner, so it reads one aggregate and never the rows, which a first scan of a
     * large library leaves by the hundred thousand.
     *
     * @param list<int> $anyIds connections whose every row a timed read may confirm
     * @param list<int> $appOnlyIds connections whose rows for Tabularr's own changes alone it may confirm
     * @return Result<string>
     */
    public function firstReadableDue(array $anyIds, array $appOnlyIds): Result
    {
        $readable = self::readable($anyIds, $appOnlyIds);
        $fetch = $this->sqliteStatementRunner->fetchOne(
            "SELECT MIN(p.due_at) AS first_due FROM scan_owed_work_items p
              WHERE p.reason = :reason AND json_extract(p.detail, '$.remote_library_id') IS NULL AND p.attempts < :most AND " . $readable->sql,
            [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':most' => [self::timedReads(), SQLITE3_INTEGER]] + $readable->bindings,
            'firstReadableDue',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithString(RowCast::string($fetch->getValue()['first_due'] ?? null));
    }

    /**
     * The latest time by which a readable title falls due, among the titles whose earliest
     * readable row falls due by `$limit`, or an empty string when none does. A follow-up that
     * reads the titles due first and those due within the coalescing window after them starts
     * then.
     *
     * @param list<int> $anyIds
     * @param list<int> $appOnlyIds
     * @return Result<string>
     */
    public function lastTitleDueBy(array $anyIds, array $appOnlyIds, string $limit): Result
    {
        $readable = self::readable($anyIds, $appOnlyIds);
        $fetch = $this->sqliteStatementRunner->fetchOne(
            "SELECT MAX(title_due) AS last_due FROM (
                SELECT MIN(p.due_at) AS title_due FROM scan_owed_work_items p
                 WHERE p.reason = :reason AND json_extract(p.detail, '$.remote_library_id') IS NULL AND p.attempts < :most
                   AND p.due_at <= :limit AND " . $readable->sql . "
                 GROUP BY p.source, json_extract(p.detail, '$.app_change'), p.subject_path
             )",
            [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':limit' => [$limit, SQLITE3_TEXT], ':most' => [self::timedReads(), SQLITE3_INTEGER]] + $readable->bindings,
            'lastTitleDueBy',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithString(RowCast::string($fetch->getValue()['last_due'] ?? null));
    }

    /**
     * What the readable rows that {@see due()} returns for the same times hold, as counts: the
     * connections in the order their rows fall due, how many files, and the most reads any of
     * them has had. It reads aggregates, so it holds no row.
     *
     * @param list<int> $anyIds
     * @param list<int> $appOnlyIds
     * @return Result<array{connection_ids: list<int>, files: int, reads: int}>
     */
    public function dueCounts(array $anyIds, array $appOnlyIds, string $now, string $clockNow): Result
    {
        $where = self::dueAndReadable($anyIds, $appOnlyIds, $now, $clockNow);
        $connections = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT CAST(p.source AS INTEGER) AS connection_id FROM scan_owed_work_items p WHERE ' . $where->sql . '
              GROUP BY p.source ORDER BY MIN(p.due_at), CAST(p.source AS INTEGER)',
            $where->bindings,
            'dueCounts',
            LogCategory::forClass(self::class),
        );
        if ($connections->isFailure()) {
            return $connections;
        }
        $counts = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(DISTINCT p.subject_id) AS files, COALESCE(MAX(p.attempts), 0) AS reads
               FROM scan_owed_work_items p WHERE ' . $where->sql,
            $where->bindings,
            'dueCounts',
            LogCategory::forClass(self::class),
        );
        if ($counts->isFailure()) {
            return $counts;
        }
        $row = $counts->getValue() ?? [];

        return Result::successWithArray([
            'connection_ids' => $connections->getValue(),
            'files'          => RowCast::int($row['files'] ?? null),
            'reads'          => RowCast::int($row['reads'] ?? null),
        ]);
    }

    /**
     * The title paths of the readable rows that {@see due()} returns for the same times, each
     * once and in byte order. The rows are stepped one at a time, so only the paths are held.
     *
     * @param list<int> $anyIds
     * @param list<int> $appOnlyIds
     * @return Result<list<string>>
     */
    public function dueTitlePaths(array $anyIds, array $appOnlyIds, string $now, string $clockNow): Result
    {
        $where = self::dueAndReadable($anyIds, $appOnlyIds, $now, $clockNow);
        $paths = [];
        $fetch = $this->sqliteStatementRunner->fetchUntil(
            'SELECT DISTINCT p.subject_path AS title_path FROM scan_owed_work_items p WHERE ' . $where->sql . ' ORDER BY p.subject_path',
            $where->bindings,
            'dueTitlePaths',
            static function (array $row) use (&$paths): bool {
                $paths[] = RowCast::string($row['title_path'] ?? null);

                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithArray($paths);
    }

    /**
     * The rows that {@see due()} returns for `$now` and `$clockNow`, narrowed to the readable
     * ones.
     *
     * @param list<int> $anyIds
     * @param list<int> $appOnlyIds
     */
    private static function dueAndReadable(array $anyIds, array $appOnlyIds, string $now, string $clockNow): SqlFragment
    {
        $readable = self::readable($anyIds, $appOnlyIds);

        return new SqlFragment(
            'p.reason = :reason AND (p.due_at <= :now OR ' . DueTime::setBack('p.due_at', ':clock_now', max(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS))->sql . ")
                AND json_extract(p.detail, '$.remote_library_id') IS NULL AND p.attempts < :most AND " . $readable->sql,
            [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT], ':clock_now' => [$clockNow, SQLITE3_TEXT], ':most' => [self::timedReads(), SQLITE3_INTEGER]] + $readable->bindings,
        );
    }

    /** How many timed reads a row has, the count of {@see SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS}. */
    private static function timedReads(): int
    {
        return count(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS);
    }

    /**
     * The clock rows that have had every timed read and still wait for another, which an older
     * build that read more often left, for the next settle to tie to their library's scans as it
     * ties a row after its last read. No follow-up reads them, see {@see due()}.
     *
     * @return Result<list<OwedRead>>
     */
    public function clockRowsPastTheirReads(): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT ' . self::OWED_READ . "
               FROM scan_owed_work_items p
              WHERE p.reason = :reason AND json_extract(p.detail, '$.remote_library_id') IS NULL AND p.attempts >= :most
              ORDER BY CAST(p.source AS INTEGER), p.subject_id",
            [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':most' => [self::timedReads(), SQLITE3_INTEGER]],
            'clockRowsPastTheirReads',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithArray(array_map(self::owedRead(...), $fetch->getValue()));
    }

    /**
     * The rows a timed read may confirm: every row of a connection in `$anyIds`, and the rows
     * for Tabularr's own changes of a connection in `$appOnlyIds`.
     *
     * @param list<int> $anyIds
     * @param list<int> $appOnlyIds
     */
    private static function readable(array $anyIds, array $appOnlyIds): SqlFragment
    {
        $allocator = new SqlPlaceholderAllocator('r');
        $any = SqlFragment::inList('p.source', array_map(strval(...), $anyIds), $allocator);
        $appOnly = SqlFragment::inList('p.source', array_map(strval(...), $appOnlyIds), $allocator);

        return new SqlFragment('(' . $any->sql . " OR (json_extract(p.detail, '$.app_change') = 1 AND " . $appOnly->sql . '))', $any->bindings + $appOnly->bindings);
    }

    /**
     * The titles among `$titlePaths` that the connection's read since `$readAt` wrote a title
     * row for while it lists none of their waiting files, and that no read has yet asked the
     * server to scan again.
     *
     * A title row a pass saw carries that pass's run marker, in `updated_at` when the pass
     * wrote it or in {@see MediaServerSeenRows} when nothing in it changed, so a title row
     * seen at or after `$readAt` is an item the server holds now, found by this read. The row counts when
     * it is linked to the title or carries one of the title's provider ids. A series item with
     * no episodes is linked by provider id, and after a move that id first names the title
     * the files left, which keeps its identity.
     *
     * @param list<string> $titlePaths
     * @return Result<list<string>>
     */
    public function titlesListingNoWaitingFile(int $connectionId, array $titlePaths, string $readAt): Result
    {
        if ($titlePaths === []) {
            return Result::successWithArray([]);
        }
        $ready = MediaServerSeenRows::ensure($this->sqliteStatementRunner);
        if ($ready->isFailure()) {
            return $ready;
        }
        $titles = SqlFragment::inList('p.subject_path', $titlePaths, new SqlPlaceholderAllocator());
        /* sql-identifier: seenSince() names a literal table and alias over the bound :read_at */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'WITH read_now AS MATERIALIZED (
                 SELECT t.media_title_id, t.tvdb_id, t.tmdb_id, t.imdb_id FROM mediaserver_titles t
                  WHERE t.connection_id = :cid AND ' . MediaServerSeenRows::seenSince('mediaserver_titles', 't', ':read_at') . '
             )
             SELECT /* bulk-read-allow: one row for each title folder the caller names, which GROUP BY holds */ p.subject_path AS title_path
               FROM scan_owed_work_items p
               JOIN media_files mf ON mf.id = p.subject_id
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles mt ON mt.id = mi.media_title_id
              WHERE p.reason = :reason AND p.source = CAST(:cid AS TEXT) AND json_extract(p.detail, \'$.remote_library_id\') IS NULL AND ' . $titles->sql . '
              GROUP BY p.subject_path
             HAVING MAX(json_extract(p.detail, \'$.rescan_asked_at\') IS NOT NULL) = 0
                AND MAX(EXISTS (SELECT 1 FROM mediaserver_files f
                                 WHERE f.media_file_id = p.subject_id AND f.connection_id = :cid)) = 0
                AND MAX(EXISTS (SELECT 1 FROM read_now r
                                 WHERE r.media_title_id = mt.id
                                    OR (mt.tvdb_id > 0 AND r.tvdb_id = mt.tvdb_id)
                                    OR (mt.tmdb_id > 0 AND r.tmdb_id = mt.tmdb_id)
                                    OR (mt.imdb_id <> \'\' AND r.imdb_id = mt.imdb_id))) = 1
              ORDER BY p.subject_path',
            [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':cid' => [$connectionId, SQLITE3_INTEGER], ':read_at' => [$readAt, SQLITE3_TEXT], ...$titles->bindings],
            'titlesListingNoWaitingFile',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        $paths = [];
        foreach ($fetch->getValue() as $row) {
            $paths[] = RowCast::string($row['title_path'] ?? null);
        }

        return Result::successWithArray($paths);
    }

    /**
     * The titles among `$titlePaths` that the connection's read since `$readAt` did not find at
     * all, whose waiting files it lists none of, and that no read has yet asked the server to
     * scan. A title counts as found as {@see titlesListingNoWaitingFile()} counts it, by its own
     * row or by one of its provider ids.
     *
     * @param list<string> $titlePaths
     * @return Result<list<string>>
     */
    public function titlesTheServerDoesNotHold(int $connectionId, array $titlePaths, string $readAt): Result
    {
        if ($titlePaths === []) {
            return Result::successWithArray([]);
        }
        $ready = MediaServerSeenRows::ensure($this->sqliteStatementRunner);
        if ($ready->isFailure()) {
            return $ready;
        }
        $titles = SqlFragment::inList('p.subject_path', $titlePaths, new SqlPlaceholderAllocator());
        /* sql-identifier: seenSince() names a literal table and alias over the bound :read_at */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'WITH read_now AS MATERIALIZED (
                 SELECT t.media_title_id, t.tvdb_id, t.tmdb_id, t.imdb_id FROM mediaserver_titles t
                  WHERE t.connection_id = :cid AND ' . MediaServerSeenRows::seenSince('mediaserver_titles', 't', ':read_at') . '
             )
             SELECT /* bulk-read-allow: one row for each title folder the caller names, which GROUP BY holds */ p.subject_path AS title_path
               FROM scan_owed_work_items p
               JOIN media_files mf ON mf.id = p.subject_id
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles mt ON mt.id = mi.media_title_id
              WHERE p.reason = :reason AND p.source = CAST(:cid AS TEXT) AND json_extract(p.detail, \'$.remote_library_id\') IS NULL AND ' . $titles->sql . '
              GROUP BY p.subject_path
             HAVING MAX(json_extract(p.detail, \'$.rescan_asked_at\') IS NOT NULL) = 0
                AND MAX(EXISTS (SELECT 1 FROM mediaserver_files f
                                 WHERE f.media_file_id = p.subject_id AND f.connection_id = :cid)) = 0
                AND MAX(EXISTS (SELECT 1 FROM read_now r
                                 WHERE r.media_title_id = mt.id
                                    OR (mt.tvdb_id > 0 AND r.tvdb_id = mt.tvdb_id)
                                    OR (mt.tmdb_id > 0 AND r.tmdb_id = mt.tmdb_id)
                                    OR (mt.imdb_id <> \'\' AND r.imdb_id = mt.imdb_id))) = 0
              ORDER BY p.subject_path',
            [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':cid' => [$connectionId, SQLITE3_INTEGER], ':read_at' => [$readAt, SQLITE3_TEXT], ...$titles->bindings],
            'titlesTheServerDoesNotHold',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        $paths = [];
        foreach ($fetch->getValue() as $row) {
            $paths[] = RowCast::string($row['title_path'] ?? null);
        }

        return Result::successWithArray($paths);
    }

    /**
     * Stamps every waiting row of the titles with the time the server was asked to scan them
     * again, which keeps the request to one per title while any of its rows waits.
     *
     * @param list<string> $titlePaths
     * @return Result<int> the rows stamped
     */
    public function markRescanRequested(int $connectionId, array $titlePaths, string $now): Result
    {
        if ($titlePaths === []) {
            return Result::successWithInt(0);
        }
        $titles = SqlFragment::inList('subject_path', $titlePaths, new SqlPlaceholderAllocator());

        return $this->sqliteStatementRunner->execute(
            "UPDATE scan_owed_work_items
                SET detail = json_set(detail, '$.rescan_asked_at', :now)
              WHERE reason = :reason AND source = :cid AND " . $titles->sql,
            [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':cid' => [(string) $connectionId, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT], ...$titles->bindings],
            'markRescanRequested',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Records files a connection has not listed, each waiting on the scan of the library that
     * holds it. An empty library id is a library the server could not name yet. A file already
     * recorded keeps its row. The rows are written in batches, see {@see writeInBatches()}.
     *
     * @param list<LibraryWaitFile> $files
     * @return Result<int> the rows written
     */
    public function recordLibraryWaits(int $connectionId, array $files, string $now, bool $appChange): Result
    {
        return $this->writeInBatches($files, fn(array $file, int $seq): Result => $this->sqliteStatementRunner->execute(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, due_at, written_at, written_seq)
             SELECT :reason, :cid, :fid, :title_path,
                    json_object('rescan_asked_at', NULL, 'app_change', :app_change, 'remote_library_id', :library, 'library_mark', :mark,
                                'scan_mark', :scan, 'first_fill', :first_fill),
                    0, :now, :now, :seq
              WHERE NOT EXISTS (SELECT 1 FROM scan_owed_work_items WHERE reason = :reason AND source = :cid AND subject_id = :fid)",
            [
                ':reason'     => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                ':seq'        => [$seq, SQLITE3_INTEGER],
                ':cid'        => [(string) $connectionId, SQLITE3_TEXT],
                ':fid'        => [$file['media_file_id'], SQLITE3_INTEGER],
                ':title_path' => [$file['title_path'], SQLITE3_TEXT],
                ':now'        => [$now, SQLITE3_TEXT],
                ':app_change' => [$appChange ? 1 : 0, SQLITE3_INTEGER],
                ':library'    => [$file['remote_library_id'], SQLITE3_TEXT],
                ':mark'       => [$file['library_mark'], SQLITE3_TEXT],
                ':scan'       => [$file['scan_mark'], SQLITE3_TEXT],
                ':first_fill' => [$file['first_fill'] ? 1 : 0, SQLITE3_INTEGER],
            ],
            'recordLibraryWaits',
            LogCategory::forClass(self::class),
        ), 'recordLibraryWaits', 'media-server read waiting on a library scan', 'media-server reads waiting on a library scan');
    }

    /**
     * Ties rows that spent their timed reads to the scans of the library that holds each, with
     * the library's mark now and no scans seen yet. An empty library id is a library the server
     * could not name yet.
     *
     * @param list<array{connection_id: int, media_file_id: int, remote_library_id: string, library_mark: string, scan_mark: string}> $rows
     * @return Result<int> the rows tied
     */
    public function waitOnLibraryScans(array $rows, string $now): Result
    {
        if ($rows === []) {
            return Result::successWithInt(0);
        }

        return $this->ledger->write(function (int $seq) use ($rows, $now): Result {
            $tied = 0;
            foreach ($rows as $row) {
                $result = $this->sqliteStatementRunner->execute(
                    "UPDATE scan_owed_work_items
                        SET detail = json_set(detail, '$.remote_library_id', :library, '$.library_mark', :mark, '$.scan_mark', :scan, '$.rescan_asked_at', NULL),
                            attempts = 0, due_at = :now, written_seq = :seq
                      WHERE reason = :reason AND source = :cid AND subject_id = :fid",
                    [
                        ':reason'  => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                        ':library' => [$row['remote_library_id'], SQLITE3_TEXT],
                        ':mark'    => [$row['library_mark'], SQLITE3_TEXT],
                        ':scan'    => [$row['scan_mark'], SQLITE3_TEXT],
                        ':now'     => [$now, SQLITE3_TEXT],
                        ':cid'     => [(string) $row['connection_id'], SQLITE3_TEXT],
                        ':fid'     => [$row['media_file_id'], SQLITE3_INTEGER],
                        ':seq'     => [$seq, SQLITE3_INTEGER],
                    ],
                    'waitOnLibraryScans',
                    LogCategory::forClass(self::class),
                );
                if ($result->isFailure()) {
                    return $result;
                }
                $tied += $result->getValue();
            }

            return Result::successWithInt($tied);
        }, 'waitOnLibraryScans');
    }

    /**
     * Whether any row waits on a library scan, on any connection. A plain scan asks it first,
     * so an empty table costs one probe of a partial index.
     *
     * @return Result<bool>
     */
    public function anyLibraryWaits(): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT EXISTS (SELECT 1 FROM scan_owed_work_items
                             WHERE reason = 'media-server-read' AND json_extract(detail, '$.remote_library_id') IS NOT NULL)",
            [],
            'anyLibraryWaits',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithBool($fetch->getValue() === 1);
    }

    /**
     * How many live files wait on a library scan of each of `$connectionIds` and still have no
     * row of that server, by connection id, leaving out a connection with none. A row whose
     * server lists its file now waits for nothing, so it is not counted.
     *
     * @param list<int> $connectionIds
     * @return Result<array<int, int>>
     */
    public function unansweredLibraryWaits(array $connectionIds): Result
    {
        if ($connectionIds === []) {
            return Result::successWithArray([]);
        }
        $in = SqlBoundValues::of(array_map(strval(...), $connectionIds), new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $fetch = $this->sqliteStatementRunner->fetchAll(
            "SELECT /* bulk-read-allow: one row per connection */ CAST(p.source AS INTEGER) AS connection_id, COUNT(1) AS waiting FROM scan_owed_work_items p
               JOIN media_files mf ON mf.id = p.subject_id AND mf.deleted_at IS NULL
              WHERE p.reason = 'media-server-read' AND json_extract(p.detail, '$.remote_library_id') IS NOT NULL
                AND p.source IN (" . $in->sql . ')
                AND NOT EXISTS (SELECT 1 FROM mediaserver_files f
                                 WHERE f.media_file_id = p.subject_id AND f.connection_id = CAST(p.source AS INTEGER))
              GROUP BY p.source',
            $in->bindings,
            'unansweredLibraryWaits',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $counts = [];
        foreach ($fetch->getValue() as $row) {
            $counts[RowCast::int($row['connection_id'] ?? null)] = RowCast::int($row['waiting'] ?? null);
        }

        return Result::successWithArray($counts);
    }

    /**
     * How many live files wait on a library scan of any of `$connectionIds` and still have no
     * row of that server, each file counted once however many servers it waits for.
     *
     * @param list<int> $connectionIds
     * @return Result<int>
     */
    public function unansweredLibraryWaitFiles(array $connectionIds): Result
    {
        if ($connectionIds === []) {
            return Result::successWithInt(0);
        }
        $in = SqlFragment::placeholders(array_map(strval(...), $connectionIds), new SqlPlaceholderAllocator(), SQLITE3_TEXT);

        return $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT COUNT(DISTINCT p.subject_id) FROM scan_owed_work_items p
               JOIN media_files mf ON mf.id = p.subject_id AND mf.deleted_at IS NULL
              WHERE p.reason = 'media-server-read' AND json_extract(p.detail, '$.remote_library_id') IS NOT NULL
                AND p.source IN (" . $in->sql . ')
                AND NOT EXISTS (SELECT 1 FROM mediaserver_files f
                                 WHERE f.media_file_id = p.subject_id AND f.connection_id = CAST(p.source AS INTEGER))',
            $in->bindings,
            'unansweredLibraryWaitFiles',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Ends every library row whose server now lists its file, after a Scan & Update for
     * example, and every one whose file is no longer live.
     *
     * @return Result<int> the rows ended
     */
    public function forgetAnsweredLibraryWaits(): Result
    {
        return $this->sqliteStatementRunner->execute(
            "DELETE FROM scan_owed_work_items
              WHERE reason = 'media-server-read' AND json_extract(detail, '$.remote_library_id') IS NOT NULL
                AND (EXISTS (SELECT 1 FROM mediaserver_files f
                              WHERE f.media_file_id = scan_owed_work_items.subject_id
                                AND f.connection_id = CAST(scan_owed_work_items.source AS INTEGER))
                     OR NOT EXISTS (SELECT 1 FROM media_files mf
                                     WHERE mf.id = scan_owed_work_items.subject_id AND mf.deleted_at IS NULL))",
            [],
            'forgetAnsweredLibraryWaits',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Ends each row of a wait that ended with no answer whose file is no longer live or is listed by the
     * server now, as after another rename of the file or a purge of its title, because no read is planned
     * for such a row and nothing else would take it away. It reads those rows alone, by their reason.
     *
     * @return Result<int> the rows ended
     */
    public function forgetSettledUnanswered(): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM scan_owed_work_items
              WHERE reason = :ended
                AND (NOT EXISTS (SELECT 1 FROM media_files mf WHERE mf.id = scan_owed_work_items.subject_id AND mf.deleted_at IS NULL)
                     OR EXISTS (SELECT 1 FROM mediaserver_files f
                                 WHERE f.media_file_id = scan_owed_work_items.subject_id AND f.connection_id = CAST(scan_owed_work_items.source AS INTEGER)))',
            [':ended' => [OwedWorkLedger::MEDIA_SERVER_UNANSWERED, SQLITE3_TEXT]],
            'forgetSettledUnanswered',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every row that waits on a library scan, by connection and library, with its file's mtime.
     * The connections come in the order of their IDs as text, which the ledger's index of the
     * library waits holds, so the read needs no sort of its own.
     *
     * @return Result<list<LibraryWait>>
     */
    public function libraryWaits(): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchAll(
            "SELECT /* bulk-read-allow: one row per file a media server owes a read of, read by a scan or a sync task, whose memory limit is sized for a whole library */ CAST(p.source AS INTEGER) AS connection_id,
                    p.subject_id AS media_file_id, p.subject_path AS title_path, p.attempts AS reads, p.written_at AS owed_at,
                    json_extract(p.detail, '$.remote_library_id') AS remote_library_id, json_extract(p.detail, '$.library_mark') AS library_mark,
                    json_extract(p.detail, '$.scan_mark') AS scan_mark, json_extract(p.detail, '$.first_fill') AS first_fill, COALESCE(mf.file_mtime, 0) AS file_mtime
               FROM scan_owed_work_items p
               LEFT JOIN media_files mf ON mf.id = p.subject_id
              WHERE p.reason = 'media-server-read' AND json_extract(p.detail, '$.remote_library_id') IS NOT NULL
              ORDER BY p.source, json_extract(p.detail, '$.remote_library_id'), p.subject_id",
            [],
            'libraryWaits',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        $rows = [];
        foreach ($fetch->getValue() as $row) {
            $rows[] = [
                'connection_id'     => RowCast::int($row['connection_id'] ?? null),
                'media_file_id'     => RowCast::int($row['media_file_id'] ?? null),
                'title_path'        => RowCast::string($row['title_path'] ?? null),
                'reads'             => RowCast::int($row['reads'] ?? null),
                'owed_at'       => RowCast::string($row['owed_at'] ?? null),
                'remote_library_id' => RowCast::string($row['remote_library_id'] ?? null),
                'library_mark'      => RowCast::string($row['library_mark'] ?? null),
                'scan_mark'         => RowCast::string($row['scan_mark'] ?? null),
                'first_fill'        => RowCast::int($row['first_fill'] ?? null) === 1,
                'file_mtime'        => RowCast::int($row['file_mtime'] ?? null),
            ];
        }

        return Result::successWithArray($rows);
    }

    /**
     * Stores a library row's library, its scans seen, and the library mark and scan stamp it now
     * waits to move from. A row stored this way has left its first fill.
     *
     * @return Result<int>
     */
    public function markLibraryScan(int $connectionId, int $mediaFileId, string $libraryId, int $reads, string $mark, string $scanMark): Result
    {
        return $this->ledger->write(fn(int $seq): Result => $this->sqliteStatementRunner->execute(
            "UPDATE scan_owed_work_items
                SET attempts = :reads, detail = json_set(detail, '$.remote_library_id', :library, '$.library_mark', :mark, '$.scan_mark', :scan, '$.first_fill', 0),
                    written_seq = :seq
              WHERE reason = :reason AND source = :cid AND subject_id = :fid AND json_extract(detail, '$.remote_library_id') IS NOT NULL",
            [
                ':reason'  => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                ':seq'     => [$seq, SQLITE3_INTEGER],
                ':reads'   => [$reads, SQLITE3_INTEGER],
                ':library' => [$libraryId, SQLITE3_TEXT],
                ':mark'    => [$mark, SQLITE3_TEXT],
                ':scan'    => [$scanMark, SQLITE3_TEXT],
                ':cid'   => [(string) $connectionId, SQLITE3_TEXT],
                ':fid'   => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'markLibraryScan',
            LogCategory::forClass(self::class),
        ), 'markLibraryScan');
    }

    /**
     * Ends the rows of the files named, each with its connection.
     *
     * @param list<array{connection_id: int, media_file_id: int}> $rows
     * @return Result<int> the rows ended
     */
    public function forgetRows(array $rows): Result
    {
        $ended = 0;
        foreach ($rows as $row) {
            $result = $this->forget($row['connection_id'], $row['media_file_id']);
            if ($result->isFailure()) {
                return $result;
            }
            $ended += $result->getValue();
        }

        return Result::successWithInt($ended);
    }

    /**
     * Moves clock rows whose read did not happen to `$retryAt`, without counting a read, and marks
     * them as unanswered until a later read answers, because a page says of such a server that it has
     * not been read, see {@see RenamedFileReads}.
     *
     * @param list<OwedRead> $rows
     * @return Result<int> the rows moved
     */
    public function retry(array $rows, string $retryAt): Result
    {
        if ($rows === []) {
            return Result::successWithInt(0);
        }

        return $this->ledger->write(function (int $seq) use ($rows, $retryAt): Result {
            $moved = 0;
            foreach ($rows as $row) {
                $result = $this->postpone($row['connection_id'], $row['media_file_id'], $row['reads'], $retryAt, $seq, unanswered: true);
                if ($result->isFailure()) {
                    return $result;
                }
                $moved += $result->getValue();
            }

            return Result::successWithInt($moved);
        }, 'retry');
    }

    /**
     * Keeps which of these clock rows the end of a wait may not forget: those of a file that was renamed
     * in a series the server showed before the rename, because what Tabularr holds of that series there
     * is of the old file names until the server answers. Each goes on under
     * {@see OwedWorkLedger::MEDIA_SERVER_UNANSWERED} with no due time, so no read is planned for it, and
     * leaves the rows of the owed reads.
     *
     * @param list<array{connection_id: int, media_file_id: int}> $rows
     * @return Result<int> the rows kept
     */
    public function keepUnanswered(array $rows): Result
    {
        if ($rows === []) {
            return Result::successWithInt(0);
        }

        return $this->ledger->write(function (int $seq) use ($rows): Result {
            $kept = 0;
            foreach ($rows as $row) {
                $result = $this->sqliteStatementRunner->execute(
                    /* sql-identifier: madeByARename() is literal SQL over the literal alias mf */
                    "UPDATE OR REPLACE scan_owed_work_items
                        SET reason = :ended, due_at = NULL, written_seq = :seq, detail = json_set(detail, '$.unanswered', 1)
                      WHERE reason = :reason AND source = :cid AND subject_id = :fid AND json_extract(detail, '$.remote_library_id') IS NULL
                        AND EXISTS (SELECT 1 FROM media_files mf
                                      JOIN media_items mi ON mi.id = mf.media_item_id
                                      JOIN media_entries me ON me.media_title_id = mi.media_title_id
                                      JOIN mediaserver_entries se ON se.media_entry_id = me.id AND se.connection_id = CAST(:cid AS INTEGER)
                                     WHERE mf.id = :fid AND mf.deleted_at IS NULL AND " . RenamedFileReads::madeByARename() . ')',
                    RenamedFileReads::renameBindings() + [
                        ':ended'  => [OwedWorkLedger::MEDIA_SERVER_UNANSWERED, SQLITE3_TEXT],
                        ':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                        ':seq'    => [$seq, SQLITE3_INTEGER],
                        ':cid'    => [(string) $row['connection_id'], SQLITE3_TEXT],
                        ':fid'    => [$row['media_file_id'], SQLITE3_INTEGER],
                    ],
                    'keepUnanswered',
                    LogCategory::forClass(self::class),
                );
                if ($result->isFailure()) {
                    return $result;
                }
                $kept += $result->getValue();
            }

            return Result::successWithInt($kept);
        }, 'keepUnanswered');
    }

    /**
     * Ends "no answer" for the renamed files a pass got the server's answer for, and returns their
     * series, which are judged again. The pass read the series of `$titleIds` by themselves, or every
     * series whose folder `$folders` holds, and started at `$startedAt`. A file renamed at that time or
     * later is left, because the read may have come first. A file the server lists needs no more
     * reads. One it does not list waits as a file of any server that answers, because a server that was off
     * lists the file at its old name until it scans the folder. Where the wait had ended, it starts again
     * with a read that is due now, which has that server asked for the scan.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function answered(int $connectionId, array $titleIds, FolderRoots $folders, string $startedAt): Result
    {
        if ($titleIds === [] && $folders->isEmpty()) {
            return Result::successWithArray([]);
        }
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT /* bulk-read-allow: only the renamed files the server gave no answer for, which one connection holds few of */
                    p.subject_id AS media_file_id, p.subject_path AS title_path, mi.media_title_id
               FROM scan_owed_work_items p
               JOIN media_files mf ON mf.id = p.subject_id
               JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE p.reason IN (:reason, :ended) AND p.source = :cid AND json_extract(p.detail, '$.unanswered') = 1
                AND mf.created_at < :started",
            [
                ':reason'  => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                ':ended'   => [OwedWorkLedger::MEDIA_SERVER_UNANSWERED, SQLITE3_TEXT],
                ':cid'     => [(string) $connectionId, SQLITE3_TEXT],
                ':started' => [$startedAt, SQLITE3_TEXT],
            ],
            'answered',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $read = array_fill_keys($titleIds, true);
        $files = [];
        $titles = [];
        foreach ($rows->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            if (isset($read[$titleId]) || $folders->holds(RowCast::string($row['title_path'] ?? null))) {
                $files[] = RowCast::int($row['media_file_id'] ?? null);
                $titles[$titleId] = true;
            }
        }
        if ($files === []) {
            return Result::successWithArray([]);
        }
        $ended = $this->ledger->write(function (int $seq) use ($connectionId, $files): Result {
            foreach ($files as $fileId) {
                $where = [':cid' => [(string) $connectionId, SQLITE3_TEXT], ':fid' => [$fileId, SQLITE3_INTEGER]];
                $reasons = [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':ended' => [OwedWorkLedger::MEDIA_SERVER_UNANSWERED, SQLITE3_TEXT]];
                foreach ([
                    ['DELETE FROM scan_owed_work_items WHERE reason = :ended AND source = :cid AND subject_id = :fid
                         AND EXISTS (SELECT 1 FROM mediaserver_files f WHERE f.media_file_id = :fid AND f.connection_id = CAST(:cid AS INTEGER))', [':ended' => $reasons[':ended']]],
                    ["UPDATE scan_owed_work_items SET written_seq = :seq, written_at = datetime('now'), detail = json_set(detail, '$.resumed', 1)
                       WHERE reason IN (:reason, :ended) AND source = :cid AND subject_id = :fid AND written_at < datetime('now', :aged)", $reasons + [':aged' => ['-' . SettingsRegistry::MEDIASERVER_OWED_READ_MAX_AGE_DAYS . ' days', SQLITE3_TEXT], ':seq' => [$seq, SQLITE3_INTEGER]]],
                    ["UPDATE OR REPLACE scan_owed_work_items SET reason = :reason, due_at = COALESCE(due_at, datetime('now')), written_seq = :seq, detail = json_remove(detail, '$.unanswered')
                       WHERE reason IN (:reason, :ended) AND source = :cid AND subject_id = :fid", $reasons + [':seq' => [$seq, SQLITE3_INTEGER]]],
                ] as [$sql, $bindings]) {
                    $result = $this->sqliteStatementRunner->execute($sql, $where + $bindings, 'answered', LogCategory::forClass(self::class));
                    if ($result->isFailure()) {
                        return $result;
                    }
                }
            }

            return Result::successWithInt(count($files));
        }, 'answered');

        return $ended->isFailure() ? $ended : Result::successWithArray(array_keys($titles));
    }

    /**
     * Makes the read of the renamed files of one series that a server gave no answer for due now,
     * because the server answered a read a person asked for at `$readAt`, which stores nothing a sync
     * stores. A row whose wait had ended is owed again, so {@see \App\Tasks\System\FinishMediaServerReadsDuty}
     * reads the series within its next look, and the marks and the lists follow the answer. A file
     * renamed at `$readAt` or later is left as it is.
     *
     * @return Result<int> the rows made due
     */
    public function readAnsweredNow(int $connectionId, int $titleId, string $readAt, string $now): Result
    {
        return $this->ledger->write(fn(int $seq): Result => $this->sqliteStatementRunner->execute(
            "UPDATE OR REPLACE scan_owed_work_items SET reason = :reason, due_at = :now, written_seq = :seq
              WHERE reason IN (:reason, :ended) AND source = :cid AND json_extract(detail, '$.unanswered') = 1
                AND subject_id IN (SELECT mf.id FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                                    WHERE mi.media_title_id = :title AND mf.deleted_at IS NULL AND mf.created_at < :read_at)",
            [
                ':reason'  => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                ':ended'   => [OwedWorkLedger::MEDIA_SERVER_UNANSWERED, SQLITE3_TEXT],
                ':now'     => [$now, SQLITE3_TEXT],
                ':seq'     => [$seq, SQLITE3_INTEGER],
                ':cid'     => [(string) $connectionId, SQLITE3_TEXT],
                ':title'   => [$titleId, SQLITE3_INTEGER],
                ':read_at' => [$readAt, SQLITE3_TEXT],
            ],
            'readAnsweredNow',
            LogCategory::forClass(self::class),
        ), 'readAnsweredNow');
    }

    /**
     * Whether the connection now has a file row for the file, or the file is no longer live,
     * either of which ends its row.
     *
     * @return Result<bool>
     */
    public function isAnswered(int $connectionId, int $mediaFileId): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT (SELECT COUNT(*) FROM mediaserver_files f WHERE f.media_file_id = :fid AND f.connection_id = :cid)
                  + (SELECT COUNT(*) FROM media_files mf WHERE mf.id = :fid AND mf.deleted_at IS NOT NULL)
                  + (1 - (SELECT COUNT(*) FROM media_files mf WHERE mf.id = :fid)) AS settled',
            [
                ':cid' => [$connectionId, SQLITE3_INTEGER],
                ':fid' => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'isAnswered',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        return Result::successWithBool(RowCast::int($fetch->getValue()[0]['settled'] ?? null) > 0);
    }

    /** @return Result<int> */
    private function forget(int $connectionId, int $mediaFileId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND source = :cid AND subject_id = :fid',
            [
                ':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                ':cid' => [(string) $connectionId, SQLITE3_TEXT],
                ':fid' => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'forget',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    private function postpone(int $connectionId, int $mediaFileId, int $reads, string $nextReadAt, int $seq, bool $unanswered = false): Result
    {
        return $this->sqliteStatementRunner->execute(
            "UPDATE scan_owed_work_items
                SET attempts = :reads, due_at = :next, written_seq = :seq,
                    detail = CASE WHEN :unanswered = 1 THEN json_set(detail, '$.unanswered', 1) ELSE json_remove(detail, '$.unanswered') END
              WHERE reason = :reason AND source = :cid AND subject_id = :fid",
            [
                ':unanswered' => [$unanswered ? 1 : 0, SQLITE3_INTEGER],
                ':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                ':seq'   => [$seq, SQLITE3_INTEGER],
                ':reads' => [$reads, SQLITE3_INTEGER],
                ':next'  => [$nextReadAt, SQLITE3_TEXT],
                ':cid'   => [(string) $connectionId, SQLITE3_TEXT],
                ':fid'   => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'postpone',
            LogCategory::forClass(self::class),
        );
    }
}

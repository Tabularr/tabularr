<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DueTime;
use App\Core\Utils\RowCast;

/**
 * The files a scan changed that a media server had not listed when the scan read their titles,
 * in `runtime.mediaserver_owed_reads`.
 *
 * A row names one file and one media-server connection, the title to read again, and when.
 * A clock row falls due at `next_read_at`. A library row names a server library and waits on
 * its next scan, and `reads` counts the scans it saw. The row goes when the server lists the
 * file, when the file is no longer live, or when its reads run out. The rows live in
 * runtime.db, because the app produces them and losing them loses only a read.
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

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    private readonly SqliteTransactionRunner $sqliteTransactionRunner;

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
        $this->sqliteTransactionRunner = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger);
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
        return $this->writeInBatches($files, fn(array $file): Result => $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."mediaserver_owed_reads"
                    (connection_id, media_file_id, title_path, owed_at, reads, next_read_at, app_change)
             VALUES (:cid, :fid, :title_path, :now, 0, :next, :app_change)
             ON CONFLICT(connection_id, media_file_id) DO UPDATE SET app_change = 1
                WHERE excluded.app_change = 1 AND app_change = 0',
            [
                ':cid'        => [$connectionId, SQLITE3_INTEGER],
                ':fid'        => [$file['media_file_id'], SQLITE3_INTEGER],
                ':title_path' => [$file['title_path'], SQLITE3_TEXT],
                ':now'        => [$now, SQLITE3_TEXT],
                ':next'       => [$firstReadAt, SQLITE3_TEXT],
                ':app_change' => [$appChange ? 1 : 0, SQLITE3_INTEGER],
            ],
            'record',
            LogCategory::forClass(self::class),
        ), 'record', 'pending media-server read(s)');
    }

    /**
     * Writes one row for each of `$rows` through `$write`, which returns the rows it changed,
     * {@see self::ROWS_PER_TRANSACTION} rows to a transaction that takes runtime.db's write lock
     * alone, and returns how many rows changed in all.
     *
     * A scan records a row for each changed file and media server it has not listed, and a lab
     * scan of a large library's copy recorded 296,295 rows for one Emby in 24.7 s with a commit
     * for each row, and in 1.9 s in batches, on a guest running the package. A transaction of
     * every row would hold runtime.db's lock for the whole write, which the task's own progress
     * waits on, so the rows go in batches.
     *
     * @template T
     * @param list<T> $rows
     * @param \Closure(T): Result<int> $write
     * @return Result<int>
     */
    private function writeInBatches(array $rows, \Closure $write, string $context, string $noun): Result
    {
        $written = 0;
        foreach (array_chunk($rows, self::ROWS_PER_TRANSACTION) as $batch) {
            $failed = null;
            $applied = $this->sqliteTransactionRunner->runImmediateOnKey(RuntimeDatabase::SCHEMA_ALIAS, 'mediaserver_owed_reads', 'media_file_id', function () use ($batch, $write, &$failed): int|false {
                $changed = 0;
                foreach ($batch as $row) {
                    $result = $write($row);
                    if ($result->isFailure()) {
                        $failed = $result;
                        return false;
                    }
                    $changed += $result->getValue();
                }

                return $changed;
            }, 'MediaServerOwedReadRepository::' . $context);
            if ($failed instanceof Result) {
                return $failed;
            }
            if (!is_int($applied)) {
                return Result::databaseFailure('Could not record ' . count($batch) . ' ' . $noun . '.');
            }
            $written += $applied;
        }

        return Result::successWithInt($written, 'Recorded ' . $written . ' ' . $noun . '.', LogLevel::Debug);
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
            'SELECT connection_id, media_file_id, title_path, reads, app_change, owed_at
               FROM "runtime"."mediaserver_owed_reads"
              WHERE (next_read_at <= :now OR ' . DueTime::setBack('next_read_at', ':clock_now', max(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS))->sql . ')
                AND remote_library_id IS NULL AND reads < :most
              ORDER BY next_read_at, connection_id, media_file_id',
            [':now' => [$now, SQLITE3_TEXT], ':clock_now' => [$clockNow ?? $now, SQLITE3_TEXT], ':most' => [self::timedReads(), SQLITE3_INTEGER]],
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

        $applied = $this->sqliteTransactionRunner->runImmediateOnKey(RuntimeDatabase::SCHEMA_ALIAS, 'mediaserver_owed_reads', 'media_file_id', function () use ($rows, $readable, $nextReadAt, $nextReadAtFor, &$outcome): bool {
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
                    if ($this->postpone($connectionId, $fileId, $reads, $nextReadAtFor[$connectionId][$reads] ?? $nextReadAt[$reads])->isFailure()) {
                        return false;
                    }
                    $outcome['waiting']++;
                    continue;
                }
                if ($this->forget($connectionId, $fileId)->isFailure()) {
                    return false;
                }
            }

            return true;
        }, 'MediaServerOwedReadRepository::settle');

        if ($applied !== true) {
            return Result::databaseFailure('Could not settle ' . count($rows) . ' pending media-server read(s).');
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
            'DELETE FROM "runtime"."mediaserver_owed_reads" WHERE connection_id = :cid',
            [':cid' => [$connectionId, SQLITE3_INTEGER]],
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
            'SELECT EXISTS (SELECT 1 FROM "runtime"."mediaserver_owed_reads" WHERE remote_library_id IS NULL)',
            [],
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
            'SELECT MIN(next_read_at) AS first_due FROM "runtime"."mediaserver_owed_reads"
              WHERE remote_library_id IS NULL AND reads < :most AND ' . $readable->sql,
            [':most' => [self::timedReads(), SQLITE3_INTEGER]] + $readable->bindings,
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
            'SELECT MAX(title_due) AS last_due FROM (
                SELECT MIN(next_read_at) AS title_due FROM "runtime"."mediaserver_owed_reads"
                 WHERE remote_library_id IS NULL AND reads < :most AND next_read_at <= :limit AND ' . $readable->sql . '
                 GROUP BY connection_id, app_change, title_path
             )',
            [':limit' => [$limit, SQLITE3_TEXT], ':most' => [self::timedReads(), SQLITE3_INTEGER]] + $readable->bindings,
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
            'SELECT connection_id FROM "runtime"."mediaserver_owed_reads" WHERE ' . $where->sql . '
              GROUP BY connection_id ORDER BY MIN(next_read_at), connection_id',
            $where->bindings,
            'dueCounts',
            LogCategory::forClass(self::class),
        );
        if ($connections->isFailure()) {
            return $connections;
        }
        $counts = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(DISTINCT media_file_id) AS files, COALESCE(MAX(reads), 0) AS reads
               FROM "runtime"."mediaserver_owed_reads" WHERE ' . $where->sql,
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
            'SELECT DISTINCT title_path FROM "runtime"."mediaserver_owed_reads" WHERE ' . $where->sql . ' ORDER BY title_path',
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
            '(next_read_at <= :now OR ' . DueTime::setBack('next_read_at', ':clock_now', max(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS))->sql . ')
                AND remote_library_id IS NULL AND reads < :most AND ' . $readable->sql,
            [':now' => [$now, SQLITE3_TEXT], ':clock_now' => [$clockNow, SQLITE3_TEXT], ':most' => [self::timedReads(), SQLITE3_INTEGER]] + $readable->bindings,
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
            'SELECT connection_id, media_file_id, title_path, reads, app_change, owed_at
               FROM "runtime"."mediaserver_owed_reads"
              WHERE remote_library_id IS NULL AND reads >= :most
              ORDER BY connection_id, media_file_id',
            [':most' => [self::timedReads(), SQLITE3_INTEGER]],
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
        $any = SqlFragment::inList('connection_id', $anyIds, $allocator);
        $appOnly = SqlFragment::inList('connection_id', $appOnlyIds, $allocator);

        return new SqlFragment('(' . $any->sql . ' OR (app_change = 1 AND ' . $appOnly->sql . '))', $any->bindings + $appOnly->bindings);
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
        $titles = SqlBoundList::in('p.title_path', $titlePaths, new SqlPlaceholderAllocator());
        /* sql-identifier: seenSince() names a literal table and alias over the bound :read_at */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'WITH read_now AS MATERIALIZED (
                 SELECT t.media_title_id, t.tvdb_id, t.tmdb_id, t.imdb_id FROM mediaserver_titles t
                  WHERE t.connection_id = :cid AND ' . MediaServerSeenRows::seenSince('mediaserver_titles', 't', ':read_at') . '
             )
             SELECT p.title_path AS title_path
               FROM "runtime"."mediaserver_owed_reads" p
               JOIN media_files mf ON mf.id = p.media_file_id
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles mt ON mt.id = mi.media_title_id
              WHERE p.connection_id = :cid AND p.remote_library_id IS NULL AND ' . $titles->sql . '
              GROUP BY p.title_path
             HAVING MAX(p.rescan_asked_at IS NOT NULL) = 0
                AND MAX(EXISTS (SELECT 1 FROM mediaserver_files f
                                 WHERE f.media_file_id = p.media_file_id AND f.connection_id = :cid)) = 0
                AND MAX(EXISTS (SELECT 1 FROM read_now r
                                 WHERE r.media_title_id = mt.id
                                    OR (mt.tvdb_id > 0 AND r.tvdb_id = mt.tvdb_id)
                                    OR (mt.tmdb_id > 0 AND r.tmdb_id = mt.tmdb_id)
                                    OR (mt.imdb_id <> \'\' AND r.imdb_id = mt.imdb_id))) = 1
              ORDER BY p.title_path',
            [':cid' => [$connectionId, SQLITE3_INTEGER], ':read_at' => [$readAt, SQLITE3_TEXT], ...$titles->bindings],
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
        $titles = SqlBoundList::in('p.title_path', $titlePaths, new SqlPlaceholderAllocator());
        /* sql-identifier: seenSince() names a literal table and alias over the bound :read_at */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'WITH read_now AS MATERIALIZED (
                 SELECT t.media_title_id, t.tvdb_id, t.tmdb_id, t.imdb_id FROM mediaserver_titles t
                  WHERE t.connection_id = :cid AND ' . MediaServerSeenRows::seenSince('mediaserver_titles', 't', ':read_at') . '
             )
             SELECT p.title_path AS title_path
               FROM "runtime"."mediaserver_owed_reads" p
               JOIN media_files mf ON mf.id = p.media_file_id
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles mt ON mt.id = mi.media_title_id
              WHERE p.connection_id = :cid AND p.remote_library_id IS NULL AND ' . $titles->sql . '
              GROUP BY p.title_path
             HAVING MAX(p.rescan_asked_at IS NOT NULL) = 0
                AND MAX(EXISTS (SELECT 1 FROM mediaserver_files f
                                 WHERE f.media_file_id = p.media_file_id AND f.connection_id = :cid)) = 0
                AND MAX(EXISTS (SELECT 1 FROM read_now r
                                 WHERE r.media_title_id = mt.id
                                    OR (mt.tvdb_id > 0 AND r.tvdb_id = mt.tvdb_id)
                                    OR (mt.tmdb_id > 0 AND r.tmdb_id = mt.tmdb_id)
                                    OR (mt.imdb_id <> \'\' AND r.imdb_id = mt.imdb_id))) = 0
              ORDER BY p.title_path',
            [':cid' => [$connectionId, SQLITE3_INTEGER], ':read_at' => [$readAt, SQLITE3_TEXT], ...$titles->bindings],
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
        $titles = SqlFragment::inList('title_path', $titlePaths, new SqlPlaceholderAllocator());

        return $this->sqliteStatementRunner->execute(
            'UPDATE "runtime"."mediaserver_owed_reads"
                SET rescan_asked_at = :now
              WHERE connection_id = :cid AND ' . $titles->sql,
            [':cid' => [$connectionId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT], ...$titles->bindings],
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
        return $this->writeInBatches($files, fn(array $file): Result => $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."mediaserver_owed_reads"
                    (connection_id, media_file_id, title_path, owed_at, reads, next_read_at, app_change, remote_library_id, library_mark, scan_mark, first_fill)
             VALUES (:cid, :fid, :title_path, :now, 0, :now, :app_change, :library, :mark, :scan, :first_fill)
             ON CONFLICT(connection_id, media_file_id) DO NOTHING',
            [
                ':cid'        => [$connectionId, SQLITE3_INTEGER],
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
        ), 'recordLibraryWaits', 'media-server read(s) waiting on a library scan');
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
        $tied = 0;
        foreach ($rows as $row) {
            $result = $this->sqliteStatementRunner->execute(
                'UPDATE "runtime"."mediaserver_owed_reads"
                    SET remote_library_id = :library, library_mark = :mark, scan_mark = :scan, reads = 0, next_read_at = :now,
                        rescan_asked_at = NULL
                  WHERE connection_id = :cid AND media_file_id = :fid',
                [
                    ':library' => [$row['remote_library_id'], SQLITE3_TEXT],
                    ':mark'    => [$row['library_mark'], SQLITE3_TEXT],
                    ':scan'    => [$row['scan_mark'], SQLITE3_TEXT],
                    ':now'     => [$now, SQLITE3_TEXT],
                    ':cid'     => [$row['connection_id'], SQLITE3_INTEGER],
                    ':fid'     => [$row['media_file_id'], SQLITE3_INTEGER],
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
            'SELECT EXISTS (SELECT 1 FROM "runtime"."mediaserver_owed_reads" WHERE remote_library_id IS NOT NULL)',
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
        $in = SqlBoundValues::of($connectionIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: one row per connection */ p.connection_id, COUNT(1) AS waiting FROM "runtime"."mediaserver_owed_reads" p
               JOIN media_files mf ON mf.id = p.media_file_id AND mf.deleted_at IS NULL
              WHERE p.remote_library_id IS NOT NULL
                AND p.connection_id IN (' . $in->sql . ')
                AND NOT EXISTS (SELECT 1 FROM mediaserver_files f
                                 WHERE f.media_file_id = p.media_file_id AND f.connection_id = p.connection_id)
              GROUP BY p.connection_id',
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
        $in = SqlFragment::placeholders($connectionIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(DISTINCT p.media_file_id) FROM "runtime"."mediaserver_owed_reads" p
               JOIN media_files mf ON mf.id = p.media_file_id AND mf.deleted_at IS NULL
              WHERE p.remote_library_id IS NOT NULL
                AND p.connection_id IN (' . $in->sql . ')
                AND NOT EXISTS (SELECT 1 FROM mediaserver_files f
                                 WHERE f.media_file_id = p.media_file_id AND f.connection_id = p.connection_id)',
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
            'DELETE FROM "runtime"."mediaserver_owed_reads"
              WHERE remote_library_id IS NOT NULL
                AND (EXISTS (SELECT 1 FROM mediaserver_files f
                              WHERE f.media_file_id = mediaserver_owed_reads.media_file_id
                                AND f.connection_id = mediaserver_owed_reads.connection_id)
                     OR NOT EXISTS (SELECT 1 FROM media_files mf
                                     WHERE mf.id = mediaserver_owed_reads.media_file_id AND mf.deleted_at IS NULL))',
            [],
            'forgetAnsweredLibraryWaits',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every row that waits on a library scan, by connection and library, with its file's mtime.
     *
     * @return Result<list<LibraryWait>>
     */
    public function libraryWaits(): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: one row per file a media server owes a read of, read by a scan or a sync task, whose memory limit is sized for a whole library */ p.connection_id, p.media_file_id, p.title_path, p.reads, p.owed_at, p.remote_library_id,
                    p.library_mark, p.scan_mark, p.first_fill, COALESCE(mf.file_mtime, 0) AS file_mtime
               FROM "runtime"."mediaserver_owed_reads" p
               LEFT JOIN media_files mf ON mf.id = p.media_file_id
              WHERE p.remote_library_id IS NOT NULL
              ORDER BY p.connection_id, p.remote_library_id, p.media_file_id',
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
        return $this->sqliteStatementRunner->execute(
            'UPDATE "runtime"."mediaserver_owed_reads"
                SET reads = :reads, remote_library_id = :library, library_mark = :mark, scan_mark = :scan, first_fill = 0
              WHERE connection_id = :cid AND media_file_id = :fid AND remote_library_id IS NOT NULL',
            [
                ':reads'   => [$reads, SQLITE3_INTEGER],
                ':library' => [$libraryId, SQLITE3_TEXT],
                ':mark'    => [$mark, SQLITE3_TEXT],
                ':scan'    => [$scanMark, SQLITE3_TEXT],
                ':cid'   => [$connectionId, SQLITE3_INTEGER],
                ':fid'   => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'markLibraryScan',
            LogCategory::forClass(self::class),
        );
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
     * Moves clock rows whose read did not happen to `$retryAt`, without counting a read.
     *
     * @param list<OwedRead> $rows
     * @return Result<int> the rows moved
     */
    public function retry(array $rows, string $retryAt): Result
    {
        $moved = 0;
        foreach ($rows as $row) {
            $result = $this->postpone($row['connection_id'], $row['media_file_id'], $row['reads'], $retryAt);
            if ($result->isFailure()) {
                return $result;
            }
            $moved += $result->getValue();
        }

        return Result::successWithInt($moved);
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
            'DELETE FROM "runtime"."mediaserver_owed_reads" WHERE connection_id = :cid AND media_file_id = :fid',
            [
                ':cid' => [$connectionId, SQLITE3_INTEGER],
                ':fid' => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'forget',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    private function postpone(int $connectionId, int $mediaFileId, int $reads, string $nextReadAt): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE "runtime"."mediaserver_owed_reads"
                SET reads = :reads, next_read_at = :next
              WHERE connection_id = :cid AND media_file_id = :fid',
            [
                ':reads' => [$reads, SQLITE3_INTEGER],
                ':next'  => [$nextReadAt, SQLITE3_TEXT],
                ':cid'   => [$connectionId, SQLITE3_INTEGER],
                ':fid'   => [$mediaFileId, SQLITE3_INTEGER],
            ],
            'postpone',
            LogCategory::forClass(self::class),
        );
    }
}

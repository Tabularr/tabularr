<?php

declare(strict_types=1);

namespace App\Library\Owed;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;

/**
 * Which series have a file that was renamed and that a media server has not listed since, although
 * Tabularr is about to read that server again.
 *
 * A rename closes the file's row and writes a new one on the same line in the same second, whether
 * a task of Tabularr, Sonarr, or a person renamed the file, and no row of a media server names the
 * new one until that server is read again. Until then the last read of the server says nothing of
 * these files, so an Episode Matching card shows no count for it and {@see \App\Library\EpisodeGuard\EpisodeGuard}
 * marks nothing on it. The timed reads of {@see OwedWorkLedger::MEDIA_SERVER_READ} are the ones that
 * count: a row that waits on the server's own library scan holds nothing back, because nothing says
 * when that server lists the file. A row whose last read got no answer is told apart by
 * {@see unanswered()}, because that server's last read still names the file as it was before. It stays
 * one after its timed reads ended, as {@see OwedWorkLedger::MEDIA_SERVER_UNANSWERED}, until a read of
 * the series gets an answer.
 */
class RenamedFileReads
{
    /** The files one statement asks about. */
    private const int FILES_PER_READ = 500;

    /**
     * Whether the owed read `p` is of the rename that gave the file `mf` its path rather than of a later
     * change: it was recorded within a day of it, or it is one whose wait had ended and began again when
     * the server answered.
     */
    private const string OWED_FOR_THE_RENAME = "(p.written_at <= datetime(mf.created_at, '+1 day') OR json_extract(p.detail, '$.resumed') = 1)";

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The servers a timed read is owed of for a renamed file of each of these series: when the
     * first such read falls due, when the first and the last of the files were renamed, and whether
     * Tabularr made the change itself, which decides whether that server can be read for it.
     *
     * @param list<int> $titleIds
     * @return Result<list<array{titleId: int, connectionId: int, appChange: bool, dueAt: string, since: string, renamedAt: string}>>
     */
    public function awaited(array $titleIds): Result
    {
        return $this->timedReads($titleIds, false);
    }

    /**
     * The servers that gave no answer when Tabularr last read them for a renamed file of each of these
     * series: when Tabularr tries the first of the files again, '' where the wait ended and no read is
     * planned, when the first and the last of them were renamed, and whether Tabularr made the change
     * itself.
     *
     * @param list<int> $titleIds
     * @return Result<list<array{titleId: int, connectionId: int, appChange: bool, dueAt: string, since: string, renamedAt: string}>>
     */
    public function unanswered(array $titleIds): Result
    {
        return $this->timedReads($titleIds, true);
    }

    /**
     * The timed reads owed of renamed files of these series, of the servers that did not answer the
     * last one with `$unanswered` true, those whose wait ended included, and of every other server with
     * it false.
     *
     * @param list<int> $titleIds
     * @return Result<list<array{titleId: int, connectionId: int, appChange: bool, dueAt: string, since: string, renamedAt: string}>>
     */
    private function timedReads(array $titleIds, bool $unanswered): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series asked about.', LogLevel::Debug);
        }
        $in = SqlBoundList::in('mi.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            /* sql-identifier: madeByARename() and the in-use predicate are literal SQL over literal aliases, and the series are a bound list */
            "SELECT mi.media_title_id, CAST(p.source AS INTEGER) AS connection_id, json_extract(p.detail, '$.app_change') AS app_change,
                    MIN(p.due_at) AS due_at, MIN(mf.created_at) AS since, MAX(mf.created_at) AS renamed_at
               FROM media_items mi
              CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              CROSS JOIN scan_owed_work_items p ON p.reason IN (:reason, :ended) AND p.subject_id = mf.id
              WHERE " . $in->sql . "
                AND json_extract(p.detail, '$.remote_library_id') IS NULL AND p.attempts < :most
                AND COALESCE(json_extract(p.detail, '$.unanswered'), 0) = :unanswered
                AND " . ConnectionInUseSql::predicate('CAST(p.source AS INTEGER)') . "
                AND " . self::OWED_FOR_THE_RENAME . "
                AND NOT EXISTS (SELECT 1 FROM mediaserver_files f WHERE f.media_file_id = mf.id AND f.connection_id = CAST(p.source AS INTEGER))
                AND " . self::madeByARename() . '
              GROUP BY mi.media_title_id, p.source, app_change',
            $in->bindings + self::renameBindings() + [
                ':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                ':ended' => [$unanswered ? OwedWorkLedger::MEDIA_SERVER_UNANSWERED : OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT],
                ':unanswered' => [$unanswered ? 1 : 0, SQLITE3_INTEGER],
                ':most'   => [count(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS), SQLITE3_INTEGER],
            ],
            'media servers to read again for renamed files',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): array => [
            'titleId'      => RowCast::int($row['media_title_id'] ?? null),
            'connectionId' => RowCast::int($row['connection_id'] ?? null),
            'appChange'    => RowCast::int($row['app_change'] ?? null) === 1,
            'dueAt'        => RowCast::string($row['due_at'] ?? null),
            'since'        => RowCast::string($row['since'] ?? null),
            'renamedAt'    => RowCast::string($row['renamed_at'] ?? null),
        ], $rows->getValue()), 'Reads of renamed files read.', LogLevel::Debug);
    }

    /**
     * When the newest renamed file of each of these series that no read is owed for yet got its
     * name, by series and connection. A run records its reads once it is done with the title, so a
     * file renamed since the run started is one of these until then.
     *
     * @param list<int> $titleIds
     * @param list<int> $connectionIds
     * @return Result<array<int, array<int, string>>>
     */
    public function notRecordedYet(array $titleIds, array $connectionIds): Result
    {
        if ($titleIds === [] || $connectionIds === []) {
            return Result::successWithArray([], 'No series or no media server asked about.', LogLevel::Debug);
        }
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlBoundList::in('mi.media_title_id', $titleIds, $allocator);
        $on = SqlBoundList::in('c.id', $connectionIds, $allocator);
        $rows = $this->runner->fetchAll(
            /* sql-identifier: madeByARename() and the in-use condition are literal SQL over literal aliases, and both lists are bound */
            'SELECT mi.media_title_id, c.id AS connection_id, MAX(mf.created_at) AS renamed_at
               FROM media_items mi
              CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              CROSS JOIN connections c
              WHERE ' . $in->sql . ' AND ' . $on->sql . ' AND ' . ConnectionInUseSql::row('c') . '
                AND NOT EXISTS (SELECT 1 FROM mediaserver_files f WHERE f.media_file_id = mf.id AND f.connection_id = c.id)
                AND NOT EXISTS (SELECT 1 FROM scan_owed_work_items p WHERE p.reason = :reason AND p.subject_id = mf.id AND p.source = CAST(c.id AS TEXT))
                AND ' . self::madeByARename() . '
              GROUP BY mi.media_title_id, c.id',
            $in->bindings + $on->bindings + self::renameBindings() + [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT]],
            'renamed files no read is owed for yet',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $renamed = [];
        foreach ($rows->getValue() as $row) {
            $renamed[RowCast::int($row['media_title_id'] ?? null)][RowCast::int($row['connection_id'] ?? null)] = RowCast::string($row['renamed_at'] ?? null);
        }

        return Result::successWithArray($renamed, 'Renamed files read.', LogLevel::Debug);
    }

    /**
     * The series of those among these files that a rename gave their path, whether or not a media
     * server has listed them since. A rename from before any read that can still be owed is left out,
     * because a large library holds a renamed file in many of its series, and the first read of a
     * server that was just added would judge each of them again for nothing. An older one stays in
     * while the read owed for the rename itself still waits, as after a server gave no answer for longer.
     *
     * @param list<int> $mediaFileIds
     * @return Result<list<int>>
     */
    public function titlesOf(array $mediaFileIds): Result
    {
        $titles = [];
        foreach (array_chunk(array_values(array_unique($mediaFileIds)), self::FILES_PER_READ) as $chunk) {
            $ids = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $rows = $this->runner->fetchAll(
                /* sql-identifier: the IN list is bound placeholders, and madeByARename() is literal SQL over literal aliases */
                'SELECT DISTINCT mi.media_title_id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE mf.id IN (' . $ids->sql . ') AND mf.deleted_at IS NULL
                    AND (mf.created_at >= datetime(\'now\', :since) OR EXISTS (SELECT 1 FROM scan_owed_work_items p
                          WHERE p.reason = :reason AND p.subject_id = mf.id AND ' . self::OWED_FOR_THE_RENAME . '))
                    AND ' . self::madeByARename(),
                $ids->bindings + self::renameBindings() + [':reason' => [OwedWorkLedger::MEDIA_SERVER_READ, SQLITE3_TEXT], ':since' => ['-' . (SettingsRegistry::MEDIASERVER_OWED_READ_MAX_AGE_DAYS + 1) . ' days', SQLITE3_TEXT]],
                'series of renamed files',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $titles[RowCast::int($row['media_title_id'] ?? null)] = true;
            }
        }

        return Result::successWithArray(array_keys($titles), 'Series of renamed files read.', LogLevel::Debug);
    }

    /** Whether the row `mf` is the one a rename wrote for its file, whose row before it ended in that second. Its bindings are {@see renameBindings()}. */
    public static function madeByARename(): string
    {
        return 'EXISTS (SELECT 1 FROM media_files old WHERE old.media_item_id = mf.media_item_id AND old.id <> mf.id
                    AND old.deleted_reason IN (:renamed, :moved) AND old.deleted_at = mf.created_at)';
    }

    /** @return array<string, array{string, int}> */
    public static function renameBindings(): array
    {
        return [':renamed' => [DeleteReason::RENAMED, SQLITE3_TEXT], ':moved' => [DeleteReason::MOVED, SQLITE3_TEXT]];
    }
}

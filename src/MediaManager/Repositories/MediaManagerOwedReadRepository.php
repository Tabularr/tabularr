<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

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
use App\Core\Utils\DbClock;
use App\Core\Utils\DueTime;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;
use App\MediaManager\MediaManagerUnlistedFileReason;
use App\MediaManager\Models\MediaManagerOwedReadSettlement;

/**
 * The title folders a media manager still owes a read, the rows of the reason
 * {@see OwedWorkLedger::MEDIA_MANAGER_READ} in the owed work ledger.
 *
 * The scan's walk owes a title folder before it writes the file that changed it, so a scan that
 * stops before its media manager phases leaves the debt for the next plain scan. A read of the
 * title deletes the row once the media manager has answered for it: it holds the title with a
 * fresh stamp and lists every live media file of it but those {@see MediaManagerUnlistedFileReason}
 * says it cannot list, or it told the app it holds no such title.
 * Any other read counts in the row's attempts and holds the row back until its due time, by the wait
 * {@see SettingsRegistry::MEDIAMANAGER_OWED_READ_DELAYS_HOURS} names for that read, and the read
 * after the last wait drops the row, which settles the title as not listed by its media manager.
 * The rows are keyed by title path, which is the key the scan's ledger and the media manager
 * reads use.
 */
class MediaManagerOwedReadRepository
{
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
     * Owes a read of each title folder. A folder already owed keeps its place in the queue and
     * starts again, because a changed file set is a new question.
     *
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    public function owe(array $titlePaths, ?string $now = null): Result
    {
        return $this->insert(
            $titlePaths,
            $now ?? DbClock::now(),
            false,
            " DO UPDATE SET attempts = 0, due_at = NULL, detail = json_object('read_at', NULL, 'rescan_asked_at', NULL, 'rescanned_at', NULL),
                written_seq = excluded.written_seq",
            'owe media manager reads',
        );
    }

    /**
     * Owes one more read of each title folder the library holds, due now, because its media
     * manager or a trigger reported a change. A settled folder gets the last read of the
     * schedule, and a folder still owed keeps its count and falls due now.
     *
     * @param list<string> $titlePaths
     * @return Result<int> the folders owed a read now
     */
    public function reopen(array $titlePaths, ?string $now = null): Result
    {
        $now ??= DbClock::now();
        $titlePaths = array_values(array_unique(array_filter($titlePaths, static fn(string $path): bool => $path !== '')));
        $reopened = 0;
        foreach (array_chunk($titlePaths, 400) as $chunk) {
            $in = SqlFragment::inList('mt.title_path', $chunk, new SqlPlaceholderAllocator());
            $written = $this->ledger->write(fn(int $seq): Result => $this->runner->executeReturning(
                "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, written_at, written_seq)
                 SELECT :owed_reason, '', 0, mt.title_path, json_object('read_at', NULL, 'rescan_asked_at', NULL, 'rescanned_at', NULL), :reads, :now, :seq
                   FROM media_titles mt WHERE " . $in->sql . '
                 ON CONFLICT(reason, source, subject_id, subject_path) DO UPDATE SET due_at = NULL, written_seq = excluded.written_seq
                 RETURNING subject_path AS title_path',
                [...$in->bindings, ':owed_reason' => [OwedWorkLedger::MEDIA_MANAGER_READ, SQLITE3_TEXT], ':now' => [$now, SQLITE3_TEXT],
                    ':reads' => [self::readLimit() - 1, SQLITE3_INTEGER], ':seq' => [$seq, SQLITE3_INTEGER]],
                'reopen media manager reads',
                LogCategory::forClass(self::class),
            ), 'reopen media manager reads');
            if ($written->isFailure()) {
                return $written;
            }
            $reopened += count($written->getValue());
        }

        return Result::successWithInt($reopened, 'Owed reads reopened.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The reads an owed title gets before it settles: the scan's own and one per wait. */
    public static function readLimit(): int
    {
        return count(SettingsRegistry::MEDIAMANAGER_OWED_READ_DELAYS_HOURS) + 1;
    }

    /**
     * Records that a read this scan did not list a changed file of each title folder, owing the
     * folder when it was not owed yet.
     *
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    public function noteUnlisted(array $titlePaths, ?string $now = null): Result
    {
        return $this->insert(
            $titlePaths,
            $now ?? DbClock::now(),
            true,
            " DO UPDATE SET detail = json_set(detail, '$.read_at', COALESCE(json_extract(detail, '$.read_at'), json_extract(excluded.detail, '$.read_at'))),
                written_seq = excluded.written_seq",
            'note unlisted media manager files',
        );
    }

    /**
     * The owed title folders whose next read is due, oldest debt first.
     *
     * @return Result<list<string>>
     */
    public function due(?string $now = null): Result
    {
        $rows = $this->runner->fetchAll(
            /* bulk-read-allow: one path per owed title folder, which the reads retire; a first scan stopped after its walk owes every title */
            'SELECT subject_path AS title_path FROM scan_owed_work_items
              WHERE reason = :owed_reason
                AND (due_at IS NULL OR ' . DueTime::condition('due_at', ':now', max(SettingsRegistry::MEDIAMANAGER_OWED_READ_DELAYS_HOURS) * 3600)->sql . ')
              ORDER BY written_at, subject_path',
            [':owed_reason' => [OwedWorkLedger::MEDIA_MANAGER_READ, SQLITE3_TEXT], ':now' => [$now ?? DbClock::now(), SQLITE3_TEXT]],
            'due media manager reads',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $paths = array_map(static fn(array $row): string => RowCast::string($row['title_path'] ?? null), $rows->getValue());

        return Result::successWithArray($paths, 'Owed reads read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Retires the rows of the read titles the media manager answered for, counts a read on each
     * other one and drops the rows that reached the limit. A title whose every unlisted file is
     * one the service cannot list counts as answered, and the settlement names its reasons.
     *
     * @param list<int> $titleIds the titles a media manager read just covered
     * @return Result<MediaManagerOwedReadSettlement>
     */
    public function settleReads(array $titleIds, ?string $now = null): Result
    {
        $now ??= DbClock::now();
        $extensions = FileTypeService::primaryMediaExtensions();
        $explained = [];
        $dropped = [];
        foreach (array_chunk(array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0))), 400) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlBoundList::in('mt.id', $chunk, $allocator);
            $types = SqlFragment::placeholders($extensions === [] ? [''] : $extensions, $allocator, SQLITE3_TEXT);
            $reason = MediaManagerUnlistedFileReason::sql();

            $reasons = $this->runner->fetchAll(
                'SELECT mt.title_path AS title_path, ' . $reason->sql . ' AS unlisted_reason, COUNT(*) AS files
                   FROM media_titles mt
                   JOIN scan_owed_work_items o ON o.reason = :owed_reason AND o.subject_path = mt.title_path
                   JOIN mediamanager_titles s ON s.media_title_id = mt.id AND COALESCE(s.remote_id, \'\') <> \'\'
                   JOIN media_items mi ON mi.media_title_id = mt.id
                   JOIN media_files mf ON mf.media_item_id = mi.id
                  WHERE ' . $in->sql . '
                    AND mf.deleted_at IS NULL
                    AND lower(mf.file_extension) IN (' . $types->sql . ')
                    AND NOT EXISTS (SELECT 1 FROM mediamanager_files f WHERE f.media_file_id = mf.id AND f.connection_id = s.connection_id)
                  GROUP BY mt.title_path, unlisted_reason',
                [...$in->bindings, ...$types->bindings, ...$reason->bindings, ':owed_reason' => [OwedWorkLedger::MEDIA_MANAGER_READ, SQLITE3_TEXT]],
                'unlisted files of owed reads by reason',
                LogCategory::forClass(self::class),
            );
            if ($reasons->isFailure()) {
                return $reasons;
            }
            $byPath = [];
            foreach ($reasons->getValue() as $row) {
                $byPath[RowCast::string($row['title_path'] ?? null)][RowCast::string($row['unlisted_reason'] ?? null)] = RowCast::int($row['files'] ?? null);
            }

            $answered = $this->runner->executeReturning(
                'DELETE FROM scan_owed_work_items WHERE reason = :owed_reason AND subject_path IN (
                    SELECT mt.title_path FROM media_titles mt
                     WHERE ' . $in->sql . '
                       AND (EXISTS (SELECT 1 FROM mediamanager_title_absences p WHERE p.media_title_id = mt.id)
                            OR (EXISTS (SELECT 1 FROM mediamanager_titles s WHERE s.media_title_id = mt.id)
                                AND NOT EXISTS (SELECT 1 FROM mediamanager_titles s
                                                 WHERE s.media_title_id = mt.id AND s.remote_updated_at IS NULL)
                                AND NOT EXISTS (SELECT 1 FROM mediamanager_titles s
                                                  JOIN media_items mi ON mi.media_title_id = mt.id
                                                  JOIN media_files mf ON mf.media_item_id = mi.id
                                                 WHERE s.media_title_id = mt.id AND COALESCE(s.remote_id, \'\') <> \'\'
                                                   AND mf.deleted_at IS NULL
                                                   AND lower(mf.file_extension) IN (' . $types->sql . ')
                                                   AND NOT EXISTS (SELECT 1 FROM mediamanager_files f
                                                                    WHERE f.media_file_id = mf.id AND f.connection_id = s.connection_id)
                                                   AND (' . $reason->sql . ') IS NULL))))
                 RETURNING subject_path AS title_path',
                [...$in->bindings, ...$types->bindings, ...$reason->bindings, ':owed_reason' => [OwedWorkLedger::MEDIA_MANAGER_READ, SQLITE3_TEXT]],
                'retire answered media manager reads',
                LogCategory::forClass(self::class),
            );
            if ($answered->isFailure()) {
                return $answered;
            }
            foreach ($answered->getValue() as $row) {
                $path = RowCast::string($row['title_path'] ?? null);
                $explanation = self::explanation($byPath[$path] ?? []);
                if ($explanation !== []) {
                    $explained[$path] = $explanation;
                }
            }

            $wait = self::waitAfterRead($allocator);
            $counted = $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
                "UPDATE scan_owed_work_items
                    SET attempts = attempts + 1, detail = json_set(detail, '$.read_at', :now),
                        due_at = datetime(:now, " . $wait->sql . ' || :unit), written_seq = :seq
                  WHERE reason = :owed_reason AND subject_path IN (SELECT mt.title_path FROM media_titles mt WHERE ' . $in->sql . ')',
                [...$in->bindings, ...$wait->bindings, ':owed_reason' => [OwedWorkLedger::MEDIA_MANAGER_READ, SQLITE3_TEXT],
                    ':now' => [$now, SQLITE3_TEXT], ':unit' => [' hours', SQLITE3_TEXT], ':seq' => [$seq, SQLITE3_INTEGER]],
                'count unanswered media manager reads',
                LogCategory::forClass(self::class),
            ), 'count unanswered media manager reads');
            if ($counted->isFailure()) {
                return $counted;
            }

            $spent = $this->runner->executeReturning(
                'DELETE FROM scan_owed_work_items
                  WHERE reason = :owed_reason AND attempts >= :limit AND subject_path IN (SELECT mt.title_path FROM media_titles mt WHERE ' . $in->sql . ')
                 RETURNING subject_path AS title_path',
                [...$in->bindings, ':owed_reason' => [OwedWorkLedger::MEDIA_MANAGER_READ, SQLITE3_TEXT], ':limit' => [self::readLimit(), SQLITE3_INTEGER]],
                'drop spent media manager reads',
                LogCategory::forClass(self::class),
            );
            if ($spent->isFailure()) {
                return $spent;
            }
            foreach ($spent->getValue() as $row) {
                $dropped[] = RowCast::string($row['title_path'] ?? null);
            }
        }

        return Result::successWithObject(new MediaManagerOwedReadSettlement($explained, $dropped), 'Media manager reads settled.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The hours the next read waits, chosen by the reads counted before this one. A read past
     * the last wait takes it too, and the drop that follows removes the row.
     */
    private static function waitAfterRead(SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $delays = SettingsRegistry::MEDIAMANAGER_OWED_READ_DELAYS_HOURS;
        $arms = [];
        $bindings = [];
        foreach ($delays as $reads => $hours) {
            $count = $allocator->next();
            $wait = $allocator->next();
            $arms[] = 'WHEN ' . $count . ' THEN ' . $wait;
            $bindings[$count] = [$reads, SQLITE3_INTEGER];
            $bindings[$wait] = [$hours, SQLITE3_INTEGER];
        }
        $last = $allocator->next();
        $bindings[$last] = [$delays[array_key_last($delays)] ?? 1, SQLITE3_INTEGER];

        return new SqlFragment('(CASE attempts ' . implode(' ', $arms) . ' ELSE ' . $last . ' END)', $bindings);
    }

    /**
     * The unlisted file counts of a retired title by reason. It is empty when the title had no
     * unlisted file, or one a rescan could list, which only an absence row retires.
     *
     * @param array<string, int> $counts the empty key counts files with no reason
     * @return array<value-of<MediaManagerUnlistedFileReason>, int>
     */
    private static function explanation(array $counts): array
    {
        if (isset($counts[''])) {
            return [];
        }
        $explanation = [];
        foreach (MediaManagerUnlistedFileReason::cases() as $case) {
            if (isset($counts[$case->value])) {
                $explanation[$case->value] = $counts[$case->value];
            }
        }

        return $explanation;
    }

    /**
     * Deletes the rows of these title folders, which no media manager covers.
     *
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    public function drop(array $titlePaths): Result
    {
        foreach (array_chunk(array_values(array_unique($titlePaths)), 500) as $chunk) {
            $in = SqlFragment::inList('subject_path', $chunk, new SqlPlaceholderAllocator());
            $deleted = $this->runner->execute(
                'DELETE FROM scan_owed_work_items WHERE reason = :owed_reason AND ' . $in->sql,
                [...$in->bindings, ':owed_reason' => [OwedWorkLedger::MEDIA_MANAGER_READ, SQLITE3_TEXT]],
                'drop media manager reads no connection covers',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        /** @var Result<null> */
        return Result::success('Uncovered reads dropped.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The owed title folders a read did not list a file of since the app last asked for a
     * rescan, with no rescan finished since, whose media manager of `$services` holds the title
     * by an id and lists no row for one of its live media files that a rescan could list.
     *
     * @param list<string> $services connection types, such as `sonarr`
     * @return Result<list<array{title_path: string, config_key: string, connection_id: int}>>
     */
    public function dueRescans(array $services): Result
    {
        $services = array_values(array_unique($services));
        $extensions = FileTypeService::primaryMediaExtensions();
        if ($services === [] || $extensions === []) {
            return Result::successWithArray([]);
        }

        $allocator = new SqlPlaceholderAllocator();
        $types = SqlBoundValues::of($services, $allocator, SQLITE3_TEXT);
        $media = SqlFragment::placeholders($extensions, $allocator, SQLITE3_TEXT);
        $reason = MediaManagerUnlistedFileReason::sql();
        $fetch = $this->runner->fetchAll(
            "SELECT /* bulk-read-allow: one row per owed title folder and media manager, which a read clears */ DISTINCT o.subject_path AS title_path, c.config_key AS config_key, c.id AS connection_id
               FROM scan_owed_work_items o
               JOIN media_titles t ON t.title_path = o.subject_path
               JOIN mediamanager_titles s ON s.media_title_id = t.id
               JOIN connections c ON c.id = s.connection_id
              WHERE o.reason = :owed_reason
                AND json_extract(o.detail, '$.read_at') IS NOT NULL AND json_extract(o.detail, '$.rescanned_at') IS NULL
                AND (json_extract(o.detail, '$.rescan_asked_at') IS NULL OR json_extract(o.detail, '$.rescan_asked_at') < json_extract(o.detail, '$.read_at'))
                AND s.service IN (" . $types->sql . ")
                AND COALESCE(s.remote_id, '') <> ''
                AND EXISTS (SELECT 1 FROM media_items mi
                              JOIN media_files mf ON mf.media_item_id = mi.id
                             WHERE mi.media_title_id = t.id AND mf.deleted_at IS NULL
                               AND lower(mf.file_extension) IN (" . $media->sql . ')
                               AND NOT EXISTS (SELECT 1 FROM mediamanager_files f
                                                WHERE f.media_file_id = mf.id AND f.connection_id = s.connection_id)
                               AND (' . $reason->sql . ') IS NULL)
              ORDER BY o.subject_path',
            [...$types->bindings, ...$media->bindings, ...$reason->bindings, ':owed_reason' => [OwedWorkLedger::MEDIA_MANAGER_READ, SQLITE3_TEXT]],
            'owed reads due a rescan',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        $out = [];
        foreach ($fetch->getValue() as $row) {
            $out[] = [
                'title_path'    => RowCast::string($row['title_path'] ?? null),
                'config_key'    => RowCast::string($row['config_key'] ?? null),
                'connection_id' => RowCast::int($row['connection_id'] ?? null),
            ];
        }

        return Result::successWithArray($out, 'Owed reads due a rescan read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records that the app asked for a rescan of each title folder.
     *
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    public function markAsked(array $titlePaths, ?string $now = null): Result
    {
        return $this->stamp('rescan_asked_at', $titlePaths, $now ?? DbClock::now(), 'record media manager rescans asked');
    }

    /**
     * Records that a rescan of each title folder finished, so the app does not ask again.
     *
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    public function markRescanned(array $titlePaths, ?string $now = null): Result
    {
        return $this->stamp('rescanned_at', $titlePaths, $now ?? DbClock::now(), 'record media manager rescans finished');
    }

    /**
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    private function insert(array $titlePaths, string $now, bool $read, string $onConflict, string $context): Result
    {
        $titlePaths = array_values(array_unique(array_filter($titlePaths, static fn(string $path): bool => $path !== '')));
        foreach (array_chunk($titlePaths, 400) as $chunk) {
            $values = [];
            $bindings = [
                ':owed_reason' => [OwedWorkLedger::MEDIA_MANAGER_READ, SQLITE3_TEXT],
                ':owed_at' => [$now, SQLITE3_TEXT],
                ':read_at' => [$read ? $now : null, $read ? SQLITE3_TEXT : SQLITE3_NULL],
            ];
            foreach ($chunk as $index => $path) {
                $values[] = "(:owed_reason, '', 0, :p" . $index . ", json_object('read_at', :read_at, 'rescan_asked_at', NULL, 'rescanned_at', NULL), :owed_at, :seq)";
                $bindings[':p' . $index] = [$path, SQLITE3_TEXT];
            }
            $written = $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
                /* sql-identifier: the VALUES list is placeholders built above, and the conflict clause is a literal of this class */
                'INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq) VALUES '
                . implode(', ', $values) . ' ON CONFLICT(reason, source, subject_id, subject_path)' . $onConflict,
                [...$bindings, ':seq' => [$seq, SQLITE3_INTEGER]],
                $context,
                LogCategory::forClass(self::class),
            ), $context);
            if ($written->isFailure()) {
                return $written;
            }
        }

        /** @var Result<null> */
        return Result::success('Owed reads recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param 'rescan_asked_at'|'rescanned_at' $column
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    private function stamp(string $column, array $titlePaths, string $now, string $context): Result
    {
        foreach (array_chunk(array_values(array_unique($titlePaths)), 500) as $chunk) {
            $in = SqlFragment::inList('subject_path', $chunk, new SqlPlaceholderAllocator());
            $written = $this->runner->execute(
                /* sql-identifier: the column is one of two literals the parameter type names */
                "UPDATE scan_owed_work_items SET detail = json_set(detail, '$." . $column . "', :now) WHERE reason = :owed_reason AND " . $in->sql,
                [':now' => [$now, SQLITE3_TEXT], ':owed_reason' => [OwedWorkLedger::MEDIA_MANAGER_READ, SQLITE3_TEXT], ...$in->bindings],
                $context,
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
        }

        /** @var Result<null> */
        return Result::success('Rescan recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Nfo\Reading\NfoReading;
use App\Nfo\Scan\NfoCandidate;

/**
 * Reads and writes `nfo_files`, the record of every NFO file a scan found in its place.
 *
 * A file that is new or changed owes a read, which {@see markRead()} settles. A file that is gone
 * keeps its row with `deleted_at` and loses its values. Writes run inside the caller's transaction.
 */
class NfoFileRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Every row in the scope by its path. No folder and no file is every row.
     *
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @return Result<array<string, NfoFileRow>>
     */
    public function rowsInScope(array $directories, array $files): Result
    {
        $rows = [];
        foreach (self::scopes($directories, $files) as $scope) {
            $read = $this->runner->fetchUntil(
                'SELECT ' . NfoFileRow::COLUMNS . ' FROM nfo_files WHERE (' . $scope->sql . ')',
                $scope->bindings,
                'nfoRowsInScope',
                static function (array $row) use (&$rows): bool {
                    $file = NfoFileRow::fromRow($row);
                    $rows[$file->path] = $file;

                    return true;
                },
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
        }

        return Result::successWithArray($rows, 'NFO rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the scope holds a file that owes a read, counting only the files owed at or after
     * `$owedSince` when it is given.
     *
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @return Result<int>
     */
    public function countOwed(array $directories, array $files, ?string $owedSince = null): Result
    {
        $count = 0;
        $since = self::owedSince($owedSince);
        foreach (self::scopes($directories, $files) as $scope) {
            $read = $this->runner->fetchScalarInt(
                'SELECT COUNT(*) FROM nfo_files INDEXED BY idx_nfo_files_owed
                  WHERE read_owed = 1 AND deleted_at IS NULL AND (' . $scope->sql . ')' . $since->sql,
                [...$scope->bindings, ...$since->bindings],
                'countOwedNfo',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            $count += $read->getValue();
        }

        return Result::successWithInt($count, '', LogLevel::Debug);
    }

    /**
     * The next files of the scope that owe a read, in path order after `$afterPath`, and only those
     * owed at or after `$owedSince` when it is given.
     *
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @return Result<list<NfoFileRow>>
     */
    public function owedAfter(array $directories, array $files, string $afterPath, int $limit, ?string $owedSince = null): Result
    {
        $rows = [];
        $since = self::owedSince($owedSince);
        foreach (self::scopes($directories, $files) as $scope) {
            $read = $this->runner->fetchAll(
                'SELECT ' . NfoFileRow::COLUMNS . ' FROM nfo_files INDEXED BY idx_nfo_files_owed
                  WHERE read_owed = 1 AND deleted_at IS NULL AND file_path > :after AND (' . $scope->sql . ')' . $since->sql . '
                  ORDER BY file_path LIMIT :limit',
                [...$scope->bindings, ...$since->bindings, ':after' => [$afterPath, SQLITE3_TEXT], ':limit' => [$limit, SQLITE3_INTEGER]],
                'owedNfoAfter',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            $rows = [...$rows, ...array_map(NfoFileRow::fromRow(...), $read->getValue())];
        }
        usort($rows, static fn(NfoFileRow $a, NfoFileRow $b): int => strcmp($a->path, $b->path));

        return Result::successWithArray(array_slice($rows, 0, $limit), 'Owed NFO files read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many files of the scope a recheck reads: those that are there, owe no read, and were read
     * with a hash to compare with.
     *
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @return Result<int>
     */
    public function countSettled(array $directories, array $files): Result
    {
        $count = 0;
        foreach (self::scopes($directories, $files) as $scope) {
            $read = $this->runner->fetchScalarInt(
                'SELECT COUNT(*) FROM nfo_files WHERE ' . self::SETTLED . ' AND (' . $scope->sql . ')',
                $scope->bindings,
                'countSettledNfo',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            $count += $read->getValue();
        }

        return Result::successWithInt($count, '', LogLevel::Debug);
    }

    /**
     * The next files of the scope a recheck reads, in path order after `$afterPath`. See
     * {@see countSettled()}.
     *
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @return Result<list<NfoFileRow>>
     */
    public function settledAfter(array $directories, array $files, string $afterPath, int $limit): Result
    {
        $rows = [];
        foreach (self::scopes($directories, $files) as $scope) {
            $read = $this->runner->fetchAll(
                'SELECT ' . NfoFileRow::COLUMNS . ' FROM nfo_files
                  WHERE ' . self::SETTLED . ' AND file_path > :after AND (' . $scope->sql . ')
                  ORDER BY file_path LIMIT :limit',
                [...$scope->bindings, ':after' => [$afterPath, SQLITE3_TEXT], ':limit' => [$limit, SQLITE3_INTEGER]],
                'settledNfoAfter',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            $rows = [...$rows, ...array_map(NfoFileRow::fromRow(...), $read->getValue())];
        }
        usort($rows, static fn(NfoFileRow $a, NfoFileRow $b): int => strcmp($a->path, $b->path));

        return Result::successWithArray(array_slice($rows, 0, $limit), 'Settled NFO files read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records a file that is new, that changed, or that is back, and owes its read. A row keeps
     * its id, and what a writer recorded on it. One whose role changed is read whole again, because
     * the same bytes say something else there.
     *
     * @return Result<int>
     */
    public function owe(NfoCandidate $candidate, string $now): Result
    {
        return $this->runner->execute(
            'INSERT INTO nfo_files (file_path, role_kind, file_size, file_mtime, read_owed, created_at, updated_at)
             VALUES (:path, :role, :size, :mtime, 1, :now, :now)
             ON CONFLICT (file_path) DO UPDATE SET
                content_hash = CASE WHEN role_kind = excluded.role_kind AND deleted_at IS NULL THEN content_hash END,
                role_kind = excluded.role_kind, file_size = excluded.file_size, file_mtime = excluded.file_mtime,
                read_owed = 1, deleted_at = NULL, updated_at = excluded.updated_at',
            [
                ':path'  => [$candidate->path, SQLITE3_TEXT],
                ':role'  => [$candidate->role->value, SQLITE3_TEXT],
                ':size'  => [$candidate->size, SQLITE3_INTEGER],
                ':mtime' => [$candidate->mtime, SQLITE3_INTEGER],
                ':now'   => [$now, SQLITE3_TEXT],
            ],
            'oweNfo',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Records what a read of the file found, and settles the read. A file that carries Tabularr's mark
     * is Tabularr's, whatever was recorded of it before, and takes what was recorded of one with its bytes.
     *
     * @return Result<int>
     */
    public function markRead(int $id, NfoReading $reading, string $state, ?string $rootName, ?string $skippedTags, bool $locked, string $now): Result
    {
        $problem = $reading->document->problem;

        return $this->runner->execute(
            'UPDATE nfo_files
                SET file_size = :size, file_mtime = :mtime, content_hash = :hash, state_kind = :state,
                    problem_kind = :problem, problem_line = :line, root_name = :root, skipped_tags_json = :skipped,
                    locked = :locked, read_owed = 0, read_at = :now, updated_at = :now,
                    written_at = CASE WHEN :by_tabularr AND written_hash IS NOT :hash THEN :now ELSE written_at END,
                    pinned_id = CASE WHEN :by_tabularr AND written_hash IS NOT :hash THEN COALESCE((SELECT o.pinned_id FROM nfo_files o WHERE o.written_hash = :hash AND o.pinned_id IS NOT NULL ORDER BY o.id DESC LIMIT 1), pinned_id) ELSE pinned_id END,
                    written_sources_json = CASE WHEN :by_tabularr AND written_hash IS NOT :hash THEN (SELECT o.written_sources_json FROM nfo_files o WHERE o.written_hash = :hash AND o.written_sources_json IS NOT NULL ORDER BY o.id DESC LIMIT 1) ELSE written_sources_json END,
                    written_hash = CASE WHEN :by_tabularr THEN :hash ELSE written_hash END,
                    filled_json = CASE WHEN :by_tabularr THEN NULL ELSE filled_json END
              WHERE id = :id',
            [
                ':id'      => [$id, SQLITE3_INTEGER],
                ':by_tabularr' => [$reading->byTabularr ? 1 : 0, SQLITE3_INTEGER],
                ':size'    => [$reading->size, SQLITE3_INTEGER],
                ':mtime'   => [$reading->mtime, SQLITE3_INTEGER],
                ':hash'    => $reading->hash === null ? [null, SQLITE3_NULL] : [$reading->hash, SQLITE3_BLOB],
                ':state'   => [$state, SQLITE3_TEXT],
                ':problem' => self::text($problem?->value),
                ':line'    => self::integer($reading->document->problemLine),
                ':root'    => self::text($rootName),
                ':skipped' => self::text($skippedTags),
                ':locked'  => [$locked ? 1 : 0, SQLITE3_INTEGER],
                ':now'     => [$now, SQLITE3_TEXT],
            ],
            'markNfoRead',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The files Tabularr filled tags into, gone ones too, with the hash of their bytes or null.
     *
     * @return Result<array<int, string|null>> by file id
     */
    public function filledHashes(): Result
    {
        $rows = $this->runner->fetchAll('SELECT id, content_hash FROM nfo_files WHERE filled_json IS NOT NULL', [], 'nfoFilledHashes', LogCategory::forClass(self::class));
        if ($rows->isFailure()) {
            return $rows;
        }
        $hashes = [];
        foreach ($rows->getValue() as $row) {
            $hashes[RowCast::int($row['id'] ?? null)] = RowCast::nullableString($row['content_hash'] ?? null);
        }

        return Result::successWithArray($hashes, '', LogLevel::Debug);
    }

    /**
     * What Fill Missing Tags recorded of a file, as stored, or ''.
     *
     * @return Result<string>
     */
    public function filledOf(int $id): Result
    {
        $row = $this->runner->fetchOne('SELECT filled_json FROM nfo_files WHERE id = :id', [':id' => [$id, SQLITE3_INTEGER]], 'nfoFilledOf', LogCategory::forClass(self::class));

        return $row->isFailure() ? $row : Result::successWithString(RowCast::string($row->getValue()['filled_json'] ?? null), '', LogLevel::Debug);
    }

    /**
     * Records the tags Fill Missing Tags added that stand in the file now, or that none do.
     *
     * @return Result<int>
     */
    public function setFilled(int $id, ?string $filled): Result
    {
        return $this->runner->execute(
            'UPDATE nfo_files SET filled_json = :filled WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER], ':filled' => [$filled, $filled === null ? SQLITE3_NULL : SQLITE3_TEXT]],
            'setNfoFilled',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Settles the read of a file whose content is the one read before, such as one a tool wrote
     * again or a restore touched.
     *
     * @return Result<int>
     */
    public function markUnchanged(int $id, NfoReading $reading, string $now): Result
    {
        return $this->runner->execute(
            'UPDATE nfo_files SET file_size = :size, file_mtime = :mtime, read_owed = 0, read_at = :now, updated_at = :now
              WHERE id = :id',
            [
                ':id'    => [$id, SQLITE3_INTEGER],
                ':size'  => [$reading->size, SQLITE3_INTEGER],
                ':mtime' => [$reading->mtime, SQLITE3_INTEGER],
                ':now'   => [$now, SQLITE3_TEXT],
            ],
            'markNfoUnchanged',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Owes a read of every file of the scope again, whatever was read before.
     *
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @return Result<int>
     */
    public function oweScope(array $directories, array $files, string $now): Result
    {
        $owed = 0;
        foreach (self::scopes($directories, $files) as $scope) {
            $written = $this->runner->execute(
                'UPDATE nfo_files SET read_owed = 1, content_hash = NULL, updated_at = :now
                  WHERE deleted_at IS NULL AND (' . $scope->sql . ')',
                [...$scope->bindings, ':now' => [$now, SQLITE3_TEXT]],
                'oweNfoScope',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
            $owed += $written->getValue();
        }

        return Result::successWithInt($owed, '', LogLevel::Debug);
    }

    /**
     * Marks files gone and drops their values. Their rows stay.
     *
     * @param list<int> $ids
     * @return Result<NfoLostValues> What lost a value another file may give.
     */
    public function markGone(array $ids, string $now): Result
    {
        $titles = [];
        $entries = [];
        $sharing = [];
        foreach (array_chunk($ids, SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
            $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            $inFile = SqlFragment::inList('nfo_file_id', $chunk, new SqlPlaceholderAllocator());
            $lostTitles = $this->runner->fetchColumnList(
                'SELECT DISTINCT media_title_id FROM nfo_files WHERE media_title_id IS NOT NULL AND ' . $in->sql,
                $in->bindings,
                'nfoTitlesOfGoneFiles',
                LogCategory::forClass(self::class),
            );
            if ($lostTitles->isFailure()) {
                return $lostTitles;
            }
            $lostEntries = $this->runner->fetchColumnList(
                'SELECT DISTINCT media_entry_id FROM nfo_entries WHERE is_winner = 1 AND ' . $inFile->sql,
                $inFile->bindings,
                'nfoEntriesOfGoneFiles',
                LogCategory::forClass(self::class),
            );
            if ($lostEntries->isFailure()) {
                return $lostEntries;
            }
            $inA = SqlFragment::inList('a.nfo_file_id', $chunk, new SqlPlaceholderAllocator());
            $shared = $this->runner->fetchColumnList(
                'SELECT DISTINCT b.media_title_id FROM nfo_titles a
                   JOIN nfo_titles b ON b.musicbrainz_release_id = a.musicbrainz_release_id AND b.is_winner = 1 AND b.media_title_id IS NOT a.media_title_id
                  WHERE a.musicbrainz_release_id IS NOT NULL AND b.media_title_id IS NOT NULL AND ' . $inA->sql,
                $inA->bindings,
                'albumsOfGoneReleases',
                LogCategory::forClass(self::class),
            );
            if ($shared->isFailure()) {
                return $shared;
            }
            $sharing = [...$sharing, ...array_map(RowCast::int(...), $shared->getValue())];
            $titles = [...$titles, ...array_map(RowCast::int(...), $lostTitles->getValue())];
            $entries = [...$entries, ...array_map(RowCast::int(...), $lostEntries->getValue())];
            foreach (['nfo_titles', 'nfo_volumes', 'nfo_entries', 'nfo_people'] as $table) {
                $deleted = $this->runner->execute('DELETE FROM ' . $table . ' WHERE ' . $inFile->sql, $inFile->bindings, 'deleteGoneNfoValues', LogCategory::forClass(self::class));
                if ($deleted->isFailure()) {
                    return $deleted;
                }
            }
            $marked = $this->runner->execute(
                // A media server keeps what it read of a file Tabularr wrote, so its title stays known. A file
                // Tabularr filled tags into keeps its bytes' hash too, so the file is known again where it moved.
                'UPDATE nfo_files SET deleted_at = :now, read_owed = 0, state_kind = NULL,
                        content_hash = CASE WHEN written_hash IS NULL AND filled_json IS NOT NULL THEN content_hash END,
                        media_title_id = CASE WHEN written_hash IS NULL AND filled_json IS NULL THEN NULL ELSE media_title_id END, updated_at = :now
                  WHERE deleted_at IS NULL AND ' . $in->sql,
                [...$in->bindings, ':now' => [$now, SQLITE3_TEXT]],
                'markNfoGone',
                LogCategory::forClass(self::class),
            );
            if ($marked->isFailure()) {
                return $marked;
            }
        }

        return Result::successWithObject(new NfoLostValues(array_values(array_unique($titles)), array_values(array_unique($entries)), array_values(array_unique($sharing))), '', LogLevel::Debug);
    }

    /**
     * Deletes the rows the ids name with their values, for a folder that reads no NFO files any more.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function delete(array $ids): Result
    {
        $deleted = 0;
        foreach (array_chunk($ids, SettingsRegistry::NFO_ID_CHUNK) as $chunk) {
            $inFile = SqlFragment::inList('nfo_file_id', $chunk, new SqlPlaceholderAllocator());
            foreach (['nfo_titles', 'nfo_volumes', 'nfo_entries', 'nfo_people'] as $table) {
                $values = $this->runner->execute('DELETE FROM ' . $table . ' WHERE ' . $inFile->sql, $inFile->bindings, 'deleteNfoValues', LogCategory::forClass(self::class));
                if ($values->isFailure()) {
                    return $values;
                }
            }
            $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->execute('DELETE FROM nfo_files WHERE ' . $in->sql, $in->bindings, 'deleteNfoFiles', LogCategory::forClass(self::class));
            if ($rows->isFailure()) {
                return $rows;
            }
            $deleted += $rows->getValue();
        }

        return Result::successWithInt($deleted, '', LogLevel::Debug);
    }

    /**
     * Those of the library paths that hold a file Tabularr wrote, or held one that may have moved.
     *
     * @param list<string> $paths
     * @param bool $filledToo Whether a file Tabularr filled tags into counts too.
     * @return Result<list<string>>
     */
    public function writtenRoots(array $paths, bool $filledToo = false): Result
    {
        $ours = $filledToo ? '(written_hash IS NOT NULL OR filled_json IS NOT NULL)' : 'written_hash IS NOT NULL';
        $any = $this->runner->exists('SELECT 1 FROM nfo_files WHERE ' . $ours, [], 'nfoWasWritten', LogCategory::forClass(self::class));
        if ($any->isFailure()) {
            return $any;
        }
        $roots = [];
        foreach ($any->getValue() ? $paths : [] as $path) {
            $prefix = rtrim($path, '/');
            $held = $this->runner->exists(
                'SELECT 1 FROM nfo_files WHERE file_path >= :lo AND file_path < :hi AND ' . $ours,
                [':lo' => [$prefix . '/', SQLITE3_TEXT], ':hi' => [$prefix . '0', SQLITE3_TEXT]],
                'nfoWrittenUnder',
                LogCategory::forClass(self::class),
            );
            if ($held->isFailure()) {
                return $held;
            }
            if ($held->getValue()) {
                $roots[] = $path;
            }
        }

        return Result::successWithArray($roots, '', LogLevel::Debug);
    }

    /**
     * Whether a file Tabularr wrote has this size and time, so one that is new at its path may be it.
     *
     * @return Result<bool>
     */
    public function mayBeWritten(int $size, int $mtime): Result
    {
        return $this->runner->exists(
            'SELECT 1 FROM nfo_files INDEXED BY idx_nfo_files_written_stat WHERE written_hash IS NOT NULL AND file_size = :size AND file_mtime = :mtime',
            [':size' => [$size, SQLITE3_INTEGER], ':mtime' => [$mtime, SQLITE3_INTEGER]],
            'nfoWrittenOfStat',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The next rows by id, whatever their state, for a sweep of them all.
     *
     * @return Result<list<array{id: int, path: string, deleted_at: string|null, written: bool, changed: bool}>> `written` by Tabularr, and `changed` by somebody else since.
     */
    public function pageAfter(int $afterId, int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT id, file_path, deleted_at, written_hash IS NOT NULL OR filled_json IS NOT NULL AS written, written_hash IS NOT NULL AND content_hash IS NOT NULL AND content_hash <> written_hash AS changed FROM nfo_files WHERE id > :after ORDER BY id LIMIT :limit',
            [':after' => [$afterId, SQLITE3_INTEGER], ':limit' => [$limit, SQLITE3_INTEGER]],
            'nfoRowsAfter',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id'         => RowCast::int($row['id'] ?? null),
            'path'       => RowCast::string($row['file_path'] ?? null),
            'deleted_at' => RowCast::nullableString($row['deleted_at'] ?? null),
            'written'    => RowCast::int($row['written'] ?? null) === 1,
            'changed'    => RowCast::int($row['changed'] ?? null) === 1,
        ], $rows->getValue()), '', LogLevel::Debug);
    }

    /** A file a recheck reads: there, owing no read, of a known role, and read with a hash. */
    private const string SETTLED = 'deleted_at IS NULL AND read_owed = 0 AND role_kind IS NOT NULL AND content_hash IS NOT NULL';

    /**
     * The scope as fragments on `file_path`, or the one fragment that holds every row.
     *
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @return list<SqlFragment>
     */
    private static function scopes(array $directories, array $files): array
    {
        return $directories === [] && $files === [] ? [new SqlFragment('1 = 1')] : PathScopeCondition::chunks($directories, $files);
    }

    /**
     * The condition that keeps the files owed at or after `$owedSince`, or none. A walk that owes a
     * file stamps its row, so this is what that walk owed.
     */
    private static function owedSince(?string $owedSince): SqlFragment
    {
        return $owedSince === null
            ? new SqlFragment('')
            : new SqlFragment(' AND updated_at >= :owedSince', [':owedSince' => [$owedSince, SQLITE3_TEXT]]);
    }

    /** @return array{0: string|null, 1: int} */
    private static function text(?string $value): array
    {
        return [$value, $value === null ? SQLITE3_NULL : SQLITE3_TEXT];
    }

    /** @return array{0: int|null, 1: int} */
    private static function integer(?int $value): array
    {
        return [$value, $value === null ? SQLITE3_NULL : SQLITE3_INTEGER];
    }
}

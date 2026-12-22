<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * The table `job_plan_entries`, which holds the entries of each run's plan, one row each, while
 * `job_inputs.plan_json` holds the rest of the plan, see {@see \App\Core\Database\Schema\CurrentSchema::JOB_PLAN_ENTRIES}.
 *
 * A run whose task reads its plan in pages reads the entries a page at a time in the order of their
 * path, and looks one up by its path, so a move of 200,000 files never holds its plan whole. A reader
 * that needs the whole plan reads it through {@see JobInputRepository::plan()}, which puts the entries
 * back in the plan in their order.
 *
 * The request that launches a run can write its entries before the run exists, in the draft of its
 * own database connection, see {@see PlanEntryDraft}, which the launch then gives the run with
 * {@see adoptDraft()} inside the transaction that inserts it. Each repository of the jobs table makes
 * one with {@see on()} on its own statement runner, so a write here belongs to the transaction around it.
 */
final readonly class JobPlanEntryRepository
{
    /** Entries one INSERT writes, five bound values each, well inside SQLite's limit. */
    private const int ROWS_PER_INSERT = 400;

    /** A page of a run's entries in the order of their path, which `idx_job_plan_entries_path` serves. */
    public const string PAGE_BY_PATH_SQL = 'SELECT seq, path_key, entry_json FROM job_plan_entries
              WHERE job_id = :job AND (path_key, seq) > (:key, :seq)
              ORDER BY path_key, seq LIMIT :limit';

    /**
     * A page of a run's entries in or below a folder, which `idx_job_plan_entries_path` serves as one range
     * from the folder to the end of the names below it, with the folder's own siblings whose name goes on
     * past it, such as `Show 2` beside `Show`, left out by the test of the character after the folder.
     */
    public const string PAGE_BELOW_SQL = "SELECT seq, path_key, entry_json FROM job_plan_entries
              WHERE job_id = :job AND (path_key, seq) > (:key, :seq) AND path_key < :folder || '0'
                AND (path_key = :folder OR substr(path_key, length(:folder) + 1, 1) = '/')
              ORDER BY path_key, seq LIMIT :limit";

    /** The entries of a run whose file goes into one folder, which `idx_job_plan_entries_to_folder` serves. */
    public const string INTO_SQL = 'SELECT seq, path_key, entry_json FROM job_plan_entries WHERE job_id = :job AND to_folder_key = :to ORDER BY seq';

    private function __construct(private SqliteStatementRunner $runner) {}

    /** The table as the statement runner of a repository of the jobs table reads and writes it. */
    public static function on(SqliteStatementRunner $runner): self
    {
        return new self($runner);
    }

    /**
     * Writes entries of run `$jobId`'s plan, the first at place `$firstSeq`, inside the caller's
     * transaction. `$folderOf` names the folder an entry's file goes into, for a plan whose entries go
     * to folders.
     *
     * @param list<array<string, mixed>> $entries
     * @param (\Closure(array<string, mixed>): ?string)|null $folderOf
     * @return Result<int> how many it wrote
     */
    public function insertEntries(int $jobId, array $entries, int $firstSeq = 0, ?\Closure $folderOf = null): Result
    {
        $written = 0;
        foreach (array_chunk($entries, self::ROWS_PER_INSERT) as $chunk) {
            $values = [];
            $bindings = [];
            foreach ($chunk as $i => $entry) {
                $row = self::row($entry, $folderOf);
                if ($row === null) {
                    return Result::invalidJsonFailure('Could not encode a plan entry as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
                }
                $values[] = "(:job, :seq{$i}, :path{$i}, :to{$i}, :entry{$i})";
                $bindings[":seq{$i}"] = [$firstSeq + $written + $i, SQLITE3_INTEGER];
                $bindings[":path{$i}"] = [$row['path_key'], SQLITE3_TEXT];
                $bindings[":to{$i}"] = [$row['to_folder_key'], $row['to_folder_key'] === null ? SQLITE3_NULL : SQLITE3_TEXT];
                $bindings[":entry{$i}"] = [$row['entry_json'], SQLITE3_TEXT];
            }
            $bindings[':job'] = [$jobId, SQLITE3_INTEGER];
            $inserted = $this->runner->execute(
                /* sql-identifier: the placeholders are built above */
                'INSERT INTO job_plan_entries (job_id, seq, path_key, to_folder_key, entry_json) VALUES ' . implode(', ', $values),
                $bindings,
                'insert plan entries',
                LogCategory::forClass(self::class),
            );
            if ($inserted->isFailure()) {
                return $inserted;
            }
            $written += count($chunk);
        }

        return Result::successWithInt($written, 'Wrote the entries of the plan.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stored columns of one entry: its path and the folder it goes into, each in the spelling the
     * run compares paths by, and the entry as JSON. Null when the entry cannot be encoded.
     *
     * @param array<string, mixed> $entry
     * @param (\Closure(array<string, mixed>): ?string)|null $folderOf
     * @return array{path_key: string, to_folder_key: ?string, entry_json: string}|null
     */
    public static function row(array $entry, ?\Closure $folderOf): ?array
    {
        $json = Json::encodeStored($entry);
        if ($json === null) {
            return null;
        }
        $path = $entry['path'] ?? '';
        $folder = $folderOf?->__invoke($entry);

        return [
            'path_key' => PathNormalizer::onDiskKey(is_string($path) ? $path : ''),
            'to_folder_key' => $folder === null ? null : PathNormalizer::onDiskKey($folder),
            'entry_json' => $json,
        ];
    }

    /**
     * Gives run `$jobId` the entries the draft of this connection holds, inside the caller's
     * transaction, and empties the draft.
     *
     * @return Result<int> how many entries the run took
     */
    public function adoptDraft(int $jobId): Result
    {
        $taken = $this->runner->execute(
            'INSERT INTO job_plan_entries (job_id, seq, path_key, to_folder_key, entry_json)
             SELECT :job, seq, path_key, to_folder_key, entry_json FROM ' . PlanEntryDraft::TABLE . ' ORDER BY seq',
            [':job' => [$jobId, SQLITE3_INTEGER]],
            'adopt plan entry draft',
            LogCategory::forClass(self::class),
        );
        if ($taken->isFailure()) {
            return $taken;
        }
        $emptied = $this->runner->execute('DELETE FROM ' . PlanEntryDraft::TABLE, [], 'empty plan entry draft', LogCategory::forClass(self::class));

        return $emptied->isFailure() ? $emptied : $taken;
    }

    /**
     * Gives run `$toJobId` a copy of the entries of run `$fromJobId`, inside the caller's transaction,
     * as a retry of a run takes the plan of the run it retries.
     *
     * @return Result<int>
     */
    public function copyEntries(int $fromJobId, int $toJobId): Result
    {
        return $this->runner->execute(
            'INSERT INTO job_plan_entries (job_id, seq, path_key, to_folder_key, entry_json)
             SELECT :to, seq, path_key, to_folder_key, entry_json FROM job_plan_entries WHERE job_id = :from ORDER BY seq',
            [':to' => [$toJobId, SQLITE3_INTEGER], ':from' => [$fromJobId, SQLITE3_INTEGER]],
            'copy plan entries',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Takes every entry of run `$jobId` away, inside the caller's transaction.
     *
     * @return Result<int>
     */
    public function deleteEntries(int $jobId): Result
    {
        return $this->runner->execute(
            'DELETE FROM job_plan_entries WHERE job_id = :job',
            [':job' => [$jobId, SQLITE3_INTEGER]],
            'delete plan entries',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many entries run `$jobId`'s plan holds as rows.
     *
     * @return Result<int>
     */
    public function count(int $jobId): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM job_plan_entries WHERE job_id = :job',
            [':job' => [$jobId, SQLITE3_INTEGER]],
            'count plan entries',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * One page of run `$jobId`'s entries in the order of their path, after the entry `$after` names by
     * its path and its place, or from the first when it is null.
     *
     * @param array{0: string, 1: int}|null $after
     * @return Result<list<array{seq: int, path_key: string, entry: array<string, mixed>}>>
     */
    public function pageByPath(int $jobId, ?array $after, int $limit): Result
    {
        return $this->entries(
            self::PAGE_BY_PATH_SQL,
            [
                ':job' => [$jobId, SQLITE3_INTEGER],
                ':key' => [$after[0] ?? '', SQLITE3_TEXT],
                ':seq' => [$after === null ? -1 : $after[1], SQLITE3_INTEGER],
                ':limit' => [$limit, SQLITE3_INTEGER],
            ],
            'plan entries page by path',
        );
    }

    /**
     * One page of run `$jobId`'s entries whose path is `$folderKey` or lies below it, in the order of
     * their path, after the entry `$after` names, or from the first when it is null.
     *
     * @param array{0: string, 1: int}|null $after
     * @return Result<list<array{seq: int, path_key: string, entry: array<string, mixed>}>>
     */
    public function pageBelow(int $jobId, string $folderKey, ?array $after, int $limit): Result
    {
        $folderKey = rtrim($folderKey, '/');

        return $this->entries(
            self::PAGE_BELOW_SQL,
            [
                ':job' => [$jobId, SQLITE3_INTEGER],
                ':folder' => [$folderKey, SQLITE3_TEXT],
                ':key' => [$after[0] ?? $folderKey, SQLITE3_TEXT],
                ':seq' => [$after === null ? -1 : $after[1], SQLITE3_INTEGER],
                ':limit' => [$limit, SQLITE3_INTEGER],
            ],
            'plan entries page below a folder',
        );
    }

    /**
     * The entries of run `$jobId` at the paths `$pathKeys` name, in the order of their path and place.
     *
     * @param list<string> $pathKeys
     * @return Result<list<array{seq: int, path_key: string, entry: array<string, mixed>}>>
     */
    public function atPaths(int $jobId, array $pathKeys): Result
    {
        if ($pathKeys === []) {
            return Result::successWithArray([], 'No path to look up.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->entries(
            'SELECT e.seq, e.path_key, e.entry_json FROM json_each(:keys) AS k
               JOIN job_plan_entries e ON e.job_id = :job AND e.path_key = k.value
              ORDER BY e.path_key, e.seq',
            [':job' => [$jobId, SQLITE3_INTEGER], ':keys' => [Json::encodeValue(array_values($pathKeys)) ?? '[]', SQLITE3_TEXT]],
            'plan entries at paths',
        );
    }

    /**
     * The entries of run `$jobId` whose file goes into the folder `$toFolderKey` names, in plan order.
     *
     * @return Result<list<array{seq: int, path_key: string, entry: array<string, mixed>}>>
     */
    public function into(int $jobId, string $toFolderKey): Result
    {
        return $this->entries(
            self::INTO_SQL,
            [':job' => [$jobId, SQLITE3_INTEGER], ':to' => [$toFolderKey, SQLITE3_TEXT]],
            'plan entries into a folder',
        );
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<array{seq: int, path_key: string, entry: array<string, mixed>}>>
     */
    private function entries(string $sql, array $bindings, string $context): Result
    {
        /* sql-identifier: every caller of this method passes one of the literal statements of this class */
        $rows = $this->runner->fetchAll($sql, $bindings, $context, LogCategory::forClass(self::class));
        if ($rows->isFailure()) {
            return $rows;
        }
        $entries = [];
        foreach ($rows->getValue() as $row) {
            /** @var array<string, mixed> $entry */
            $entry = Json::decodeStoredArrayOrEmpty(RowCast::string($row['entry_json'] ?? null));
            $entries[] = ['seq' => RowCast::int($row['seq'] ?? null), 'path_key' => RowCast::string($row['path_key'] ?? null), 'entry' => $entry];
        }

        return Result::successWithArray($entries, 'Read entries of the plan.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

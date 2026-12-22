<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * The entries of a plan that a request writes a page at a time before it launches the run, so the
 * request never holds them whole, as the dialog of Move Files writes the entries of a move of 200,000
 * files. The launch gives them to the run it inserts, see {@see JobPlanEntryRepository::adoptDraft()}.
 *
 * They are kept in a temporary table of the request's own database connection, which SQLite keeps in a
 * file of its own and frees with the connection, so a request that ends however it ends leaves nothing
 * behind in the database, and writing them takes no lock that another process waits for. {@see start()}
 * empties what an earlier request of the same connection left. Besides the columns of
 * `job_plan_entries`, a draft keeps the path each entry's file is written to, which
 * {@see sharedDestinations()} asks before the launch.
 */
class PlanEntryDraft
{
    /** The temporary table of the draft. */
    public const string TABLE = 'temp.job_plan_entry_draft';

    private readonly SqliteStatementRunner $runner;

    /** Entries the draft holds. */
    private int $count = 0;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $runnerFactory, LoggerInterface $logger)
    {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger);
    }

    /**
     * Makes the draft empty.
     *
     * @return Result<int>
     */
    public function start(): Result
    {
        $this->count = 0;
        $made = $this->runner->execute(
            'CREATE TEMP TABLE IF NOT EXISTS job_plan_entry_draft (
                seq INTEGER PRIMARY KEY, path_key TEXT NOT NULL, to_folder_key TEXT, to_key TEXT, entry_json TEXT NOT NULL)',
            [],
            'make plan entry draft',
            LogCategory::forClass(self::class),
        );

        return $made->isFailure() ? $made : $this->runner->execute('DELETE FROM ' . self::TABLE, [], 'empty plan entry draft', LogCategory::forClass(self::class));
    }

    /**
     * Makes the draft a copy of the entries of run `$jobId`'s plan, as a retry of the run takes them,
     * without reading them into PHP.
     *
     * @return Result<int> how many entries the draft holds
     */
    public function fromRun(int $jobId): Result
    {
        $started = $this->start();
        if ($started->isFailure()) {
            return $started;
        }
        $copied = $this->runner->execute(
            'INSERT INTO ' . self::TABLE . ' (seq, path_key, to_folder_key, to_key, entry_json)
             SELECT seq, path_key, to_folder_key, NULL, entry_json FROM job_plan_entries WHERE job_id = :job ORDER BY seq',
            [':job' => [$jobId, SQLITE3_INTEGER]],
            'copy run entries into the plan entry draft',
            LogCategory::forClass(self::class),
        );
        if ($copied->isFailure()) {
            return $copied;
        }
        $this->count = $copied->getValue();

        return Result::successWithInt($this->count, 'Copied the entries of the run into the draft of the plan.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes the draft a copy of the entries of run `$jobId`'s plan whose path is one of `$pathKeys`, each in
     * the spelling {@see PathNormalizer::onDiskKey()} gives, in their order, as a retry of some of the run's
     * files takes them, without reading the plan into PHP.
     *
     * @param list<string> $pathKeys
     * @return Result<int> how many entries the draft holds
     */
    public function fromRunAt(int $jobId, array $pathKeys): Result
    {
        $started = $this->start();
        if ($started->isFailure()) {
            return $started;
        }
        $keys = Json::encodeStored(array_values(array_unique($pathKeys)));
        if ($keys === null) {
            return Result::invalidJsonFailure('Could not encode the paths of the files to retry as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
        }
        $copied = $this->runner->execute(
            'INSERT INTO ' . self::TABLE . ' (seq, path_key, to_folder_key, to_key, entry_json)
             SELECT e.seq, e.path_key, e.to_folder_key, NULL, e.entry_json FROM job_plan_entries e
              WHERE e.job_id = :job AND e.path_key IN (SELECT k.value FROM json_each(:keys) AS k) ORDER BY e.seq',
            [':job' => [$jobId, SQLITE3_INTEGER], ':keys' => [$keys, SQLITE3_TEXT]],
            'copy run entries at paths into the plan entry draft',
            LogCategory::forClass(self::class),
        );
        if ($copied->isFailure()) {
            return $copied;
        }
        $this->count = $copied->getValue();

        return Result::successWithInt($this->count, 'Copied the entries of the files into the draft of the plan.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The path of each entry the draft holds, each once, in the order of the entries, and the key each is
     * found by, as {@see PathNormalizer::onDiskKey()} gives it.
     *
     * @return Result<array<string, string>> the path by its key
     */
    public function paths(): Result
    {
        $paths = [];
        $read = $this->runner->fetchUntil(
            'SELECT path_key, entry_json FROM ' . self::TABLE . ' ORDER BY seq',
            [],
            'paths of the plan entry draft',
            static function (array $row) use (&$paths): bool {
                $key = RowCast::string($row['path_key'] ?? null);
                if (!isset($paths[$key])) {
                    $path = Json::decodeStoredArrayOrEmpty(RowCast::string($row['entry_json'] ?? null))['path'] ?? '';
                    $paths[$key] = is_string($path) ? $path : '';
                }

                return true;
            },
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithArray($paths, 'Read the paths of the draft.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds entries after those the draft holds. `$destinationOf` names the path an entry's file is
     * written to, or null for an entry that goes nowhere.
     *
     * @param list<array<string, mixed>> $entries
     * @param \Closure(array<string, mixed>): ?string $destinationOf
     * @return Result<int> how many entries the draft holds now
     */
    public function add(array $entries, \Closure $destinationOf): Result
    {
        foreach (array_chunk($entries, 400) as $chunk) {
            $values = [];
            $bindings = [];
            foreach ($chunk as $i => $entry) {
                $destination = $destinationOf($entry);
                $row = JobPlanEntryRepository::row($entry, static fn(): ?string => $destination === null ? null : dirname($destination));
                if ($row === null) {
                    return Result::invalidJsonFailure('Could not encode a plan entry as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
                }
                $values[] = "(:seq{$i}, :path{$i}, :to{$i}, :key{$i}, :entry{$i})";
                $bindings[":seq{$i}"] = [$this->count + $i, SQLITE3_INTEGER];
                $bindings[":path{$i}"] = [$row['path_key'], SQLITE3_TEXT];
                $bindings[":to{$i}"] = [$row['to_folder_key'], $row['to_folder_key'] === null ? SQLITE3_NULL : SQLITE3_TEXT];
                $bindings[":key{$i}"] = $destination === null ? [null, SQLITE3_NULL] : [PathNormalizer::onDiskKey($destination), SQLITE3_TEXT];
                $bindings[":entry{$i}"] = [$row['entry_json'], SQLITE3_TEXT];
            }
            $added = $this->runner->execute(
                /* sql-identifier: the placeholders are built above */
                'INSERT INTO ' . self::TABLE . ' (seq, path_key, to_folder_key, to_key, entry_json) VALUES ' . implode(', ', $values),
                $bindings,
                'add to plan entry draft',
                LogCategory::forClass(self::class),
            );
            if ($added->isFailure()) {
                return $added;
            }
            $this->count += count($chunk);
        }

        return Result::successWithInt($this->count, 'Added entries to the draft of the plan.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** How many entries the draft holds. */
    public function count(): int
    {
        return $this->count;
    }

    /**
     * The first `$limit` paths that two entries of different files would both be written to.
     *
     * @return Result<list<string>>
     */
    public function sharedDestinations(int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT d.entry_json FROM ' . self::TABLE . ' d JOIN (
                SELECT to_key, MIN(seq) AS seq FROM ' . self::TABLE . ' WHERE to_key IS NOT NULL
                 GROUP BY to_key HAVING COUNT(DISTINCT path_key) > 1 ORDER BY MIN(seq) LIMIT :limit) s ON s.seq = d.seq
              ORDER BY d.seq',
            [':limit' => [$limit, SQLITE3_INTEGER]],
            'shared destinations of the plan entry draft',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(
            static function (array $row): string {
                $entry = Json::decodeStoredArrayOrEmpty(RowCast::string($row['entry_json'] ?? null));
                $path = $entry['new_path'] ?? $entry['path'] ?? '';

                return is_string($path) ? $path : '';
            },
            $rows->getValue(),
        ), 'Read the shared destinations of the draft.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many paths two entries of different files would both be written to.
     *
     * @return Result<int>
     */
    public function sharedDestinationCount(): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM (SELECT to_key FROM ' . self::TABLE . ' WHERE to_key IS NOT NULL GROUP BY to_key HAVING COUNT(DISTINCT path_key) > 1)',
            [],
            'count shared destinations of the plan entry draft',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Empties the draft, for a launch that was refused.
     *
     * @return Result<int>
     */
    public function discard(): Result
    {
        $this->count = 0;

        return $this->runner->execute('DELETE FROM ' . self::TABLE, [], 'discard plan entry draft', LogCategory::forClass(self::class));
    }
}

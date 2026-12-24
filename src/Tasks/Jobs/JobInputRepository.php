<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * The table `job_inputs`, which holds what a run was given to work on: its list of files or
 * folders, the files a folder watcher's events named, and its plan, whose entries are rows of
 * `job_plan_entries`, see {@see JobPlanEntryRepository}.
 *
 * They are not in the run's row of `jobs`, because SQLite writes a row whole each time one of its
 * columns changes, and a run's progress changes its row several times a second. A move of 50,000
 * files has a plan and a list of 30 MB, which every progress update would write again. A run that
 * was given none of the three has no row here, and the row goes with its run.
 *
 * `jobs.target_count` and `jobs.has_plan` say which of them a run has, so a reader that only asks
 * whether a run has a plan opens no plan, and a run whose row here is gone or damaged is told from
 * one that never had any. Each repository of the jobs table makes one with {@see on()} on its own
 * statement runner, so a write here belongs to the transaction around it.
 */
final readonly class JobInputRepository
{
    /** The list of each run by its id, where a waiting scan's folders are read through the key on their job. */
    public const string TARGET_PATHS_SQL = 'SELECT ids.value AS job_id, COALESCE((SELECT i.target_paths_json FROM job_inputs i WHERE i.job_id = ids.value),
                (SELECT json_group_array(folder) FROM (SELECT o.folder FROM scan_owed_folders o WHERE o.job_id = ids.value ORDER BY o.id))) AS target_paths_json
           FROM json_each(:ids) AS ids';

    private function __construct(private SqliteStatementRunner $runner) {}

    /** The table as the statement runner of a repository of the jobs table reads and writes it. */
    public static function on(SqliteStatementRunner $runner): self
    {
        return new self($runner);
    }

    /**
     * What the runs of one read were given, for {@see TaskJob::fromRow()}. Every row of the read is
     * named at once, because a reader may ask the first run for its list before it decodes the next row.
     *
     * @param array<array<array-key, mixed>> $rows
     */
    public function ofOneRead(array $rows, ResultHandler $resultHandler): JobInputs
    {
        return JobInputs::from($this, array_values(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows)), $resultHandler);
    }

    /**
     * Writes what a new run was given, inside the transaction that inserts the run. Each document is
     * stored JSON, or null for a run without it, and a run without all three gets no row. The plan is
     * written without its entries, which become rows of `job_plan_entries`: the entries `$plan` holds,
     * or those of the draft of this connection when `$fromDraft` says so, see {@see PlanEntryDraft}.
     *
     * @param array<string, mixed>|null $plan
     * @param (\Closure(array<string, mixed>): ?string)|null $folderOf the folder an entry's file goes into, for a plan whose entries go to folders
     * @return Result<int>
     */
    public function insert(int $jobId, ?string $targetPathsJson, ?string $watchedFilesJson, ?array $plan, bool $fromDraft = false, ?\Closure $folderOf = null): Result
    {
        $entries = self::entriesOf($plan);
        $planJson = null;
        if ($plan !== null) {
            if ($entries !== [] || $fromDraft) {
                unset($plan['entries']);
            }
            $planJson = Json::encodeStored($plan);
            if ($planJson === null) {
                return Result::invalidJsonFailure('Could not encode job_inputs.plan_json as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
            }
        }
        if ($targetPathsJson === null && $watchedFilesJson === null && $planJson === null) {
            return Result::successWithInt(0, 'The run was given no list and no plan.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $rows = JobPlanEntryRepository::on($this->runner);
        $written = $fromDraft ? $rows->adoptDraft($jobId) : $rows->insertEntries($jobId, $entries, 0, $folderOf);
        if ($written->isFailure()) {
            return $written;
        }

        return $this->runner->execute(
            'INSERT INTO job_inputs (job_id, target_paths_json, watched_files_json, plan_json) VALUES (:id, :targets, :watched, :plan)',
            [
                ':id'      => [$jobId, SQLITE3_INTEGER],
                ':targets' => [$targetPathsJson, $targetPathsJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':watched' => [$watchedFilesJson, $watchedFilesJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':plan'    => [$planJson, $planJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ],
            'insert job inputs',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives a run another list of folders, inside the caller's transaction, which writes the list's
     * length to `jobs.target_count` too. An empty list is stored as none.
     *
     * @param list<string> $paths
     * @return Result<int>
     */
    public function replaceTargetPaths(int $jobId, array $paths): Result
    {
        $json = $paths === [] ? null : Json::encodeStored($paths);
        if ($json === null && $paths !== []) {
            return Result::invalidJsonFailure('Could not encode job_inputs.target_paths_json as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
        }

        return $this->runner->execute(
            'INSERT INTO job_inputs (job_id, target_paths_json) VALUES (:id, :targets)
             ON CONFLICT(job_id) DO UPDATE SET target_paths_json = excluded.target_paths_json',
            [':id' => [$jobId, SQLITE3_INTEGER], ':targets' => [$json, $json === null ? SQLITE3_NULL : SQLITE3_TEXT]],
            'replace job target paths',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The entries of a plan as a list, or none when it holds no list of entries.
     *
     * @param array<string, mixed>|null $plan
     * @return list<array<string, mixed>>
     */
    private static function entriesOf(?array $plan): array
    {
        $entries = $plan['entries'] ?? null;
        if (!is_array($entries) || !array_is_list($entries)) {
            return [];
        }
        $list = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                return [];
            }
            /** @var array<string, mixed> $entry */
            $list[] = $entry;
        }

        return $list;
    }

    /**
     * Gives a run the plan it made when it started, in place of the one it was launched with, so what
     * reads the run's plan later, such as what a stopped run still owes, reads every entry. Its entries
     * take the place of the run's rows. A plan that holds no entries keeps the rows the run wrote, as an
     * undo that writes its entries a page at a time does, see {@see JobPlanEntryRepository::insertEntries()}.
     *
     * @param array<string, mixed> $plan
     * @param (\Closure(array<string, mixed>): ?string)|null $folderOf
     * @return Result<int>
     */
    public function replacePlan(int $jobId, array $plan, ?\Closure $folderOf = null): Result
    {
        $entries = self::entriesOf($plan);
        if ($entries !== []) {
            $rows = JobPlanEntryRepository::on($this->runner);
            $deleted = $rows->deleteEntries($jobId);
            $written = $deleted->isFailure() ? $deleted : $rows->insertEntries($jobId, $entries, 0, $folderOf);
            if ($written->isFailure()) {
                return $written;
            }
        }
        unset($plan['entries']);
        $json = Json::encodeStored($plan);
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode job_inputs.plan_json as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
        }

        return $this->runner->execute(
            'INSERT INTO job_inputs (job_id, plan_json) VALUES (:id, :plan)
             ON CONFLICT(job_id) DO UPDATE SET plan_json = excluded.plan_json',
            [':id' => [$jobId, SQLITE3_INTEGER], ':plan' => [$json, SQLITE3_TEXT]],
            'replace job plan',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives an ended scan the folders that were read for it, inside the caller's transaction, unless it
     * holds a list of its own.
     *
     * @param list<string> $paths
     * @return Result<int>
     */
    public function keepTargetPaths(int $jobId, array $paths): Result
    {
        return $this->runner->execute(
            'INSERT INTO job_inputs (job_id, target_paths_json) SELECT :id, :targets WHERE :targets IS NOT NULL
             ON CONFLICT(job_id) DO UPDATE SET target_paths_json = COALESCE(job_inputs.target_paths_json, excluded.target_paths_json)',
            [':id' => [$jobId, SQLITE3_INTEGER], ':targets' => $paths === [] ? [null, SQLITE3_NULL] : [Json::encodeStored($paths), SQLITE3_TEXT]],
            'keep job target paths',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives every ended scan that still has folders in `scan_owed_folders` those folders as its list,
     * inside the caller's transaction, so the record of a canceled or failed scan names them once its
     * rows there are deleted.
     *
     * @return Result<int>
     */
    public function keepOwedFoldersOfEndedRuns(): Result
    {
        $waiting = "FROM jobs WHERE finished_at IS NOT NULL AND target_count = 0 AND id IN (SELECT job_id FROM scan_owed_folders)";
        $kept = $this->runner->execute(
            /* sql-identifier: the condition is the literal above */
            'INSERT INTO job_inputs (job_id, target_paths_json)
             SELECT id, (SELECT json_group_array(folder) FROM (SELECT o.folder FROM scan_owed_folders o WHERE o.job_id = jobs.id ORDER BY o.id)) ' . $waiting
            . ' ON CONFLICT(job_id) DO UPDATE SET target_paths_json = excluded.target_paths_json',
            [],
            'keep owed folders of ended runs',
            LogCategory::forClass(self::class),
        );

        return $kept->isFailure() || $kept->getValue() === 0 ? $kept : $this->runner->execute(
            'UPDATE jobs SET target_count = (SELECT COUNT(*) FROM scan_owed_folders o WHERE o.job_id = jobs.id)
              WHERE finished_at IS NOT NULL AND target_count = 0 AND id IN (SELECT job_id FROM scan_owed_folders)',
            [],
            'count owed folders of ended runs',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The stored list of each of these runs by job id, as the JSON text of the column. A run without
     * a list of its own is absent, but for a waiting scan, whose folders wait in `scan_owed_folders`
     * and are listed from there in the order they were asked for, see {@see ScanFoldersOwedRepository}.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, string>>
     */
    public function targetPaths(array $jobIds): Result
    {
        $rows = $this->runner->fetchAll(
            self::TARGET_PATHS_SQL,
            [':ids' => [Json::encodeValue($jobIds) ?? '[]', SQLITE3_TEXT]],
            'read job target paths',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $lists = [];
        foreach ($rows->getValue() as $row) {
            $json = RowCast::string($row['target_paths_json'] ?? null);
            if ($json !== '' && $json !== '[]') {
                $lists[RowCast::int($row['job_id'] ?? null)] = $json;
            }
        }

        return Result::successWithArray($lists, 'Read the lists of the runs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Bytes of a stored list that {@see eachTargetPath()} reads at a time. */
    private const int LIST_SLICE_BYTES = 1_048_576;

    /**
     * Hands each path of one run's list to `$onPath`, in the order of the list, so the list never
     * passes whole through the process that asks, which can be the background runner with 128 MB.
     *
     * The list is read a slice of {@see LIST_SLICE_BYTES} at a time, and each path is read out of the
     * slices as the JSON string it is stored as, because SQLite's own `json_each()` parses the whole
     * document first, which for a list of hundreds of thousands of files took the runner to 234 MB. A list that is no
     * JSON array hands over none. A waiting scan's folders are read from `scan_owed_folders` as
     * {@see targetPaths()} reads them.
     *
     * @param \Closure(string): void $onPath
     * @return Result<int> how many paths it handed over
     */
    public function eachTargetPath(int $jobId, \Closure $onPath): Result
    {
        $size = $this->runner->fetchOne(
            "SELECT length(CAST(target_paths_json AS BLOB)) AS bytes, substr(CAST(target_paths_json AS BLOB), 1, 1) AS first,
                    substr(CAST(rtrim(target_paths_json, ' ' || char(9, 10, 13)) AS BLOB), -1, 1) AS last
               FROM job_inputs WHERE job_id = :id AND target_paths_json IS NOT NULL",
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'size of a job list',
            LogCategory::forClass(self::class),
        );
        if ($size->isFailure()) {
            return $size;
        }
        $row = $size->getValue();
        if (!is_array($row)) {
            return $this->eachOwedFolder($jobId, $onPath);
        }
        $bytes = RowCast::int($row['bytes'] ?? null);
        if (RowCast::string($row['first'] ?? null) !== '[' || RowCast::string($row['last'] ?? null) !== ']') {
            return Result::successWithInt(0, 'The list of the run is no JSON array.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $handed = 0;
        $carry = '';
        for ($from = 1; $from <= $bytes; $from += self::LIST_SLICE_BYTES) {
            $slice = $this->runner->fetchOne(
                'SELECT substr(CAST(target_paths_json AS BLOB), :from, :length) AS slice FROM job_inputs WHERE job_id = :id',
                [':id' => [$jobId, SQLITE3_INTEGER], ':from' => [$from, SQLITE3_INTEGER], ':length' => [self::LIST_SLICE_BYTES, SQLITE3_INTEGER]],
                'slice of a job list',
                LogCategory::forClass(self::class),
            );
            if ($slice->isFailure()) {
                return $slice;
            }
            $value = $slice->getValue();
            $carry = self::handPaths($carry . RowCast::string(is_array($value) ? ($value['slice'] ?? null) : null), $onPath, $handed);
        }

        return Result::successWithInt($handed, 'Read the list of the run a slice at a time.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Hands each whole JSON string of `$text` to `$onPath` as the path it holds, counting them in
     * `$handed`, and gives back the text from the start of a string the slice cut, which the next
     * slice goes on.
     *
     * @param \Closure(string): void $onPath
     */
    private static function handPaths(string $text, \Closure $onPath, int &$handed): string
    {
        $at = 0;
        while (($open = strpos($text, '"', $at)) !== false) {
            $close = $open + 1;
            while (true) {
                $close = strpos($text, '"', $close);
                if ($close === false) {
                    return substr($text, $open);
                }
                $backslashes = 0;
                while ($text[$close - 1 - $backslashes] === '\\') {
                    $backslashes++;
                }
                if ($backslashes % 2 === 0) {
                    break;
                }
                $close++;
            }
            // A path that is not UTF-8 is stored with its bytes as they are, which only decodeStored() reads.
            $path = Json::decodeStored(substr($text, $open, $close - $open + 1), $error);
            if (is_string($path) && $path !== '') {
                $onPath($path);
                $handed++;
            }
            $at = $close + 1;
        }

        return '';
    }

    /**
     * Hands each folder a waiting scan owes to `$onPath`, in the order they were asked for.
     *
     * @param \Closure(string): void $onPath
     * @return Result<int>
     */
    private function eachOwedFolder(int $jobId, \Closure $onPath): Result
    {
        return $this->runner->fetchUntil(
            'SELECT folder FROM scan_owed_folders WHERE job_id = :id ORDER BY id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'read owed folders one at a time',
            static function (array $row) use ($onPath): bool {
                $folder = RowCast::string($row['folder'] ?? null);
                if ($folder !== '') {
                    $onPath($folder);
                }

                return true;
            },
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The stored plan of one run as JSON text with its entries in their order, or an empty text when it
     * has none. It holds the whole plan, so a run whose task reads its plan in pages never asks for it.
     *
     * @return Result<string>
     */
    public function plan(int $jobId): Result
    {
        $row = $this->runner->fetchOne(
            "SELECT CASE WHEN i.plan_json IS NOT NULL AND json_valid(i.plan_json) AND EXISTS (SELECT 1 FROM job_plan_entries e WHERE e.job_id = i.job_id)
                         THEN json_set(i.plan_json, '$.entries', json((SELECT json_group_array(json(entry_json)) FROM (SELECT entry_json FROM job_plan_entries e WHERE e.job_id = i.job_id ORDER BY e.seq))))
                         ELSE i.plan_json END AS plan_json
               FROM job_inputs i WHERE i.job_id = :id",
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'read job plan',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $value = $row->getValue();

        return Result::successWithString(RowCast::string(is_array($value) ? ($value['plan_json'] ?? null) : null), 'Read the plan of the run.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stored plan of each of these runs without its entries, by job id, as JSON text. A run
     * without a plan, or with one that is not valid JSON, is absent.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, string>>
     */
    public function planChoices(array $jobIds): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT i.job_id, json_remove(i.plan_json, '$.entries') AS choices
               FROM json_each(:ids) AS ids CROSS JOIN job_inputs i ON i.job_id = ids.value
              WHERE i.plan_json IS NOT NULL AND json_valid(i.plan_json)",
            [':ids' => [Json::encodeValue($jobIds) ?? '[]', SQLITE3_TEXT]],
            'read job plan choices',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $choices = [];
        foreach ($rows->getValue() as $row) {
            $choices[RowCast::int($row['job_id'] ?? null)] = RowCast::string($row['choices'] ?? null);
        }

        return Result::successWithArray($choices, 'Read the choices of the plans.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The files a folder watcher's events named on these runs, each once and in the order the events
     * came, read one row at a time so the list never passes through a JSON decode. One waiting scan
     * held 73,717 of them, 14 MB of JSON.
     *
     * @param list<int> $jobIds
     * @return Result<list<string>>
     */
    public function watchedFiles(array $jobIds): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No run to read the watched files of.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $this->runner->fetchAll(
            'SELECT watched.value AS file FROM json_each(:ids) AS ids CROSS JOIN job_inputs i ON i.job_id = ids.value, json_each(i.watched_files_json) AS watched'
            . " WHERE json_valid(i.watched_files_json) AND watched.type = 'text' ORDER BY ids.key, watched.key",
            [':ids' => [Json::encodeValue($jobIds) ?? '[]', SQLITE3_TEXT]],
            'read watched files',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $files = [];
        foreach ($rows->getValue() as $row) {
            $file = RowCast::string($row['file'] ?? null);
            if ($file !== '') {
                $files[$file] = true;
            }
        }

        return Result::successWithArray(array_map(strval(...), array_keys($files)), 'Read the watched files.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds watched files to a waiting scan, inside the caller's transaction. The files it holds keep
     * their places, and a new file goes after them unless the scan holds it already.
     *
     * @param non-empty-list<string> $files
     * @return Result<int>
     */
    public function addWatchedFiles(int $jobId, array $files): Result
    {
        $json = Json::encodeStored($files);
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode the watched files as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
        }

        return $this->runner->execute(
            "INSERT INTO job_inputs (job_id, watched_files_json) VALUES (:id, :watched)
             ON CONFLICT(job_id) DO UPDATE SET watched_files_json = (SELECT json_group_array(file) FROM (
                 SELECT file, MIN(place) AS place FROM (
                     SELECT held.value AS file, held.key AS place
                       FROM json_each(CASE WHEN json_valid(job_inputs.watched_files_json) THEN job_inputs.watched_files_json ELSE '[]' END) AS held
                      WHERE held.type = 'text'
                     UNION ALL SELECT added.value, 1000000000 + added.key FROM json_each(excluded.watched_files_json) AS added
                 ) GROUP BY file ORDER BY place))",
            [':id' => [$jobId, SQLITE3_INTEGER], ':watched' => [$json, SQLITE3_TEXT]],
            'add watched files',
            LogCategory::forClass(self::class),
        );
    }
}

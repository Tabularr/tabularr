<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;

/**
 * v373 to v374: makes `job_plan_entries` and moves the entries of every stored plan out of
 * `job_inputs.plan_json` into it, one row each, so a run reads its plan a page at a time, see
 * {@see CurrentSchema::JOB_PLAN_ENTRIES}.
 *
 * The runs move one at a time, each in one transaction that writes its rows and takes the entries out
 * of its plan, so a step that is stopped partway leaves every run whole in one of the two places, and
 * the next start moves the runs that are left. A plan's entries are read one row at a time, so a plan
 * of 200,000 entries never passes whole through PHP. A plan whose entries are no list keeps them where
 * they are, so its run says that its plan is damaged as before, and an empty list stays in the plan.
 *
 * The folder each entry of a Move Files or Copy Files run puts its file into is written as those tasks
 * read it: the entry's `new_path`, or the plan's `destination_dir` with the file's own name.
 */
final class V374PlanEntriesAsRows implements MigrationStep
{
    /** The task keys of Move Files and Copy Files, whose entries each go to a folder. */
    private const array TASKS_WITH_FOLDERS = ['61183c70', '24498c2a'];

    public function targetVersion(): int
    {
        return 374;
    }

    public function describe(): string
    {
        return 'Moving the entries of each plan into a table of their own';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::JOB_PLAN_ENTRIES as $sql) {
            /* sql-identifier: JOB_PLAN_ENTRIES holds only literal DDL */
            if (!$db->exec($sql)) {
                return $this->failed($db, 'Could not create the table of plan entries');
            }
        }
        $after = 0;
        while (true) {
            $next = $db->querySingle(
                "SELECT i.job_id || ' ' || COALESCE(j.task_key, '') FROM job_inputs i LEFT JOIN jobs j ON j.id = i.job_id
                  WHERE i.job_id > " . $after . " AND json_valid(i.plan_json) AND json_type(i.plan_json, '$.entries') = 'array'
                    AND json_array_length(i.plan_json, '$.entries') > 0
                  ORDER BY i.job_id LIMIT 1",
            );
            if ($next === null) {
                break;
            }
            if (!is_string($next)) {
                return $this->failed($db, 'Could not read the next plan to move');
            }
            [$id, $taskKey] = explode(' ', $next . ' ', 2);
            $after = Cast::toInt($id);
            if (!$this->move($db, $logger, $after, in_array(trim($taskKey), self::TASKS_WITH_FOLDERS, true))) {
                $db->exec('ROLLBACK');

                return $this->failed($db, 'Could not move the entries of the plan of run #' . $after);
            }
        }

        return Result::success('The entries of the plans are in a table of their own.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Moves the entries of one run's plan in one transaction. */
    private function move(SqliteConnection $db, LoggerInterface $logger, int $jobId, bool $toFolders): bool
    {
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return false;
        }
        $runner = new SqliteStatementRunner($db, $logger);
        $category = LogCategory::forClass(self::class);
        $destination = $toFolders ? $db->querySingle("SELECT json_extract(plan_json, '$.destination_dir') FROM job_inputs WHERE job_id = " . $jobId) : null;
        $destination = is_string($destination) ? trim($destination) : '';
        $written = true;
        $read = $runner->fetchUntil(
            "SELECT e.key AS seq, e.value AS entry FROM job_inputs i, json_each(i.plan_json, '$.entries') e WHERE i.job_id = :id ORDER BY e.key",
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'read plan entries to move',
            static function (array $row) use ($runner, $jobId, $toFolders, $destination, $category, &$written): bool {
                $text = Cast::toString($row['entry'] ?? '');
                $entry = Json::decodeStoredArrayOrEmpty($text);
                $path = Cast::toString($entry['path'] ?? '');
                $newPath = Cast::toString($entry['new_path'] ?? '');
                $to = !$toFolders ? null : (!PathNormalizer::isBlank($newPath) ? dirname($newPath) : ($destination !== '' ? $destination : null));
                $written = $runner->execute(
                    'INSERT INTO job_plan_entries (job_id, seq, path_key, to_folder_key, entry_json) VALUES (:id, :seq, :path, :to, :entry)',
                    [
                        ':id' => [$jobId, SQLITE3_INTEGER],
                        ':seq' => [Cast::toInt($row['seq'] ?? 0), SQLITE3_INTEGER],
                        ':path' => [PathNormalizer::onDiskKey($path), SQLITE3_TEXT],
                        ':to' => $to === null ? [null, SQLITE3_NULL] : [PathNormalizer::onDiskKey($to), SQLITE3_TEXT],
                        ':entry' => [$text, SQLITE3_TEXT],
                    ],
                    'move a plan entry into its row',
                    $category,
                )->isSuccess();

                return $written;
            },
            $category,
        );

        return $read->isSuccess() && $written
            && $db->exec("UPDATE job_inputs SET plan_json = json_remove(plan_json, '$.entries') WHERE job_id = " . $jobId)
            && $db->exec('COMMIT');
    }

    /** @return Result<null> */
    private function failed(SqliteConnection $db, string $what): Result
    {
        return Result::databaseFailure($what . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
    }
}

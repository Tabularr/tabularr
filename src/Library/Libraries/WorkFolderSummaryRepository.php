<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Config\Model\LibraryKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * Reads the work folders the Libraries settings page lists, each with its file count and
 * when a task last ran on its files.
 *
 * Last use is the later of two records. `runtime.job_listed_files` names every run, dry runs
 * included, and a run's start dates it. The list is pruned with the task history, and
 * `task_processed_files` outlives that pruning. Each count seeks
 * `idx_media_files_library_live` on the work folder's id.
 */
class WorkFolderSummaryRepository
{
    /** `bulk-read-allow`: one row per work folder, because `media_files` is read only inside aggregates. */
    private const string SQL_SUMMARIES = <<<'SQL'
        SELECT /* bulk-read-allow */ l.id, l.config_key, l.name, lp.path,
               (SELECT COUNT(*) FROM media_files mf INDEXED BY idx_media_files_library_live
                 WHERE mf.library_id = l.id AND mf.deleted_at IS NULL) AS file_count,
               (SELECT MAX(tpf.updated_at) FROM media_files mf INDEXED BY idx_media_files_library_live
                  JOIN task_processed_files tpf ON tpf.media_file_id = mf.id
                 WHERE mf.library_id = l.id AND mf.deleted_at IS NULL) AS last_processed_at,
               (SELECT MAX(COALESCE(j.started_at, j.created_at)) FROM media_files mf INDEXED BY idx_media_files_library_live
                  JOIN "runtime"."job_listed_files" jl ON jl.media_file_id = mf.id AND jl.media_file_id > 0
                  JOIN jobs j ON j.id = jl.job_id
                 WHERE mf.library_id = l.id AND mf.deleted_at IS NULL) AS last_run_at
          FROM libraries l
          JOIN library_paths lp ON lp.library_id = l.id AND lp.deleted_at IS NULL
         WHERE l.kind = :kind AND l.deleted_at IS NULL
         ORDER BY l.name COLLATE NOCASE, l.id
        SQL;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * Every work folder that is not removed, by name.
     *
     * @return Result<list<WorkFolderSummary>>
     */
    public function listSummaries(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            self::SQL_SUMMARIES,
            [':kind' => [LibraryKind::WorkFolder->value, SQLITE3_TEXT]],
            'listSummaries',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $summaries = array_values(array_map(WorkFolderSummary::fromRow(...), $fetchResult->getValue()));

        return Result::successWithArray($summaries, 'Listed ' . CountFormatter::withNoun(count($summaries), 'work folder', 'work folders') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}

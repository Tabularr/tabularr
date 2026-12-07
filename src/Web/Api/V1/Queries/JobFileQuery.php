<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\History\JobFileState;

/**
 * Reads the files of a run for `GET /api/v1/jobs/{id}/files`, in the order the run listed them.
 *
 * The list's primary key is `(job_id, seq)`, so a page is a seek on it, and a state filter
 * reads `idx_job_listed_files_state`, which ends in `seq` too.
 */
final class JobFileQuery extends KeysetQuery
{
    /** The one order a job's files take, the run's own. */
    public const array SORT_EXPRESSIONS = ['position' => 'l.seq'];

    /**
     * @return Result<list<array{record: JobFileRecord, keyset: array<string, scalar|null>}>>
     */
    public function page(int $jobId, ?JobFileState $state, KeysetOrder $order, int $fetchLimit): Result
    {
        $conditions = ['l.job_id = :job_id'];
        $bindings = [':job_id' => [$jobId, SQLITE3_INTEGER]];
        if ($state !== null) {
            $conditions[] = 'l.state = :state';
            $bindings[':state'] = [$state->value, SQLITE3_INTEGER];
        }

        $page = $this->fetchPage(JobFileRecord::COLUMNS, JobFileRecord::FROM, $conditions, $bindings, $order, $fetchLimit, 'v1 job files page');
        if ($page->isFailure()) {
            return $page;
        }

        $records = [];
        foreach ($page->getValue() as $entry) {
            $records[] = ['record' => JobFileRecord::fromRow($entry['row']), 'keyset' => $entry['keyset']];
        }

        return Result::successWithArray($records, 'Job files read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Maps each of `$paths` that names a file the run wrote a version of to the path of that
     * version. A split maps to its first output, and a path the run wrote nothing from is left
     * out.
     *
     * It reads only the outputs of `$paths`, which are the paths the run's launch named, because
     * the end event of the run maps those and no others. A run over most of a large library
     * writes hundreds of thousands of versions, and its launch names a folder or a few files.
     * The source's own row gives its path, and the job file's path stands in for a source whose
     * row a purge removed.
     *
     * @param list<string> $paths
     * @return Result<array<string, string>>
     */
    public function outputPaths(int $jobId, array $paths): Result
    {
        if ($paths === []) {
            return Result::successWithArray([], 'The launch named no path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $named = [':job_id' => [$jobId, SQLITE3_INTEGER], ':paths' => [Json::encodeValue(array_values($paths)) ?? '[]', SQLITE3_TEXT]];
        $rows = $this->runner->fetchAll(
            'SELECT COALESCE(src.file_path, jf.file_path) AS source_path, out.file_path AS output_path
             FROM "runtime"."job_files" jf
             JOIN media_files out ON out.id = jf.new_media_file_id
             LEFT JOIN media_files src ON src.id = jf.media_file_id
             WHERE jf.job_id = :job_id AND jf.new_media_file_id IS NOT NULL
               AND (src.file_path IN (SELECT value FROM json_each(:paths))
                    OR (src.id IS NULL AND jf.file_path IN (SELECT value FROM json_each(:paths))))
             ORDER BY jf.id',
            $named,
            'v1 job output paths',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $paths = [];
        foreach ($rows->getValue() as $row) {
            $source = RowCast::string($row['source_path'] ?? null);
            if ($source !== '' && !isset($paths[$source])) {
                $paths[$source] = RowCast::string($row['output_path'] ?? null);
            }
        }

        return Result::successWithArray($paths, 'Job output paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}

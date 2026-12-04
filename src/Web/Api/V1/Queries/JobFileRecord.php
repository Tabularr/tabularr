<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Utils\RowCast;
use App\Tasks\Execution\History\JobFileState;

/**
 * One file a run listed, as v1 reads it from `runtime.job_listed_files` and its detail row.
 */
final readonly class JobFileRecord
{
    /**
     * The summary is the report's, or the reason a run recorded without a report. A report
     * that is not valid JSON has none, because `json_extract()` fails on it.
     */
    public const string COLUMNS = <<<'SQL'
        l.seq, l.state, l.media_file_id, tfh.new_media_file_id, tfh.resolved_at,
        COALESCE(CASE WHEN json_valid(tfh.report_json) THEN json_extract(tfh.report_json, '$.summary') END, r.summary) AS summary,
        COALESCE(mf.file_path, tfh.file_path) AS file_path,
        tfh.raw_output IS NOT NULL AS has_log
        SQL;

    /** The FROM clause {@see COLUMNS} reads, the joins the task monitor reads its rows with. */
    public const string FROM = <<<'SQL'
        "runtime"."job_listed_files" l
        LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
        LEFT JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
        LEFT JOIN media_files mf ON mf.id = l.media_file_id
        SQL;

    public function __construct(
        public int $position,
        public JobFileState $state,
        public ?int $fileId,
        public ?int $outputFileId,
        public ?string $path,
        public ?string $summary,
        public ?string $resolvedAt,
        public bool $hasLog,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $fileId = RowCast::int($row['media_file_id'] ?? null);
        $outputFileId = RowCast::nullableInt($row['new_media_file_id'] ?? null);
        $summary = RowCast::nullableString($row['summary'] ?? null);

        return new self(
            position: RowCast::int($row['seq'] ?? null),
            state: JobFileState::tryFrom(RowCast::int($row['state'] ?? null)) ?? JobFileState::Queued,
            fileId: $fileId > 0 ? $fileId : null,
            outputFileId: $outputFileId !== null && $outputFileId > 0 ? $outputFileId : null,
            path: RowCast::nullableString($row['file_path'] ?? null),
            summary: $summary === null || trim($summary) === '' ? null : $summary,
            resolvedAt: RowCast::nullableString($row['resolved_at'] ?? null),
            hasLog: RowCast::int($row['has_log'] ?? null) === 1,
        );
    }
}

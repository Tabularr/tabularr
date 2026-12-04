<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Utils\RowCast;

/** Carries a finished scan's duration and file accounting. */
final readonly class ScheduleRun
{
    public function __construct(
        public string $startedAt,
        public string $finishedAt,
        public int $fileCount,
        public int $changed,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::string($row['started_at']),
            RowCast::string($row['finished_at']),
            RowCast::int($row['result_total']),
            RowCast::int($row['result_changed']),
        );
    }
}

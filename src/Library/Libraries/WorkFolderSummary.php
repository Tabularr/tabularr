<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Core\Utils\RowCast;

/**
 * One work folder as the Libraries settings page lists it: its row, its one path, how many
 * live files it holds and when a task last ran on them.
 *
 * `lastUsedAt` is null when no run on its files is on record, which a pruned task history
 * can also cause.
 */
final readonly class WorkFolderSummary
{
    public function __construct(
        public int     $id,
        public string  $configKey,
        public string  $name,
        public string  $path,
        public int     $fileCount,
        public ?string $lastUsedAt,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     */
    public static function fromRow(array $row): self
    {
        $lastProcessed = RowCast::nullableString($row['last_processed_at'] ?? null);
        $lastRun = RowCast::nullableString($row['last_run_at'] ?? null);
        $lastUsedAt = $lastProcessed === null || ($lastRun !== null && $lastRun > $lastProcessed) ? $lastRun : $lastProcessed;

        return new self(
            id        : RowCast::int($row['id'] ?? null),
            configKey : RowCast::string($row['config_key'] ?? null),
            name      : RowCast::string($row['name'] ?? null),
            path      : RowCast::string($row['path'] ?? null),
            fileCount : RowCast::int($row['file_count'] ?? null),
            lastUsedAt: $lastUsedAt,
        );
    }
}

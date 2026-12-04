<?php

declare(strict_types=1);

namespace App\Library\History;

use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;

/**
 * How a logical file left the library: its last version's removal time and reason.
 *
 * `removedAt` is naive UTC and is when a scan or a task noticed the removal. `taskKey` names
 * the task that trashed the file or last evaluated it, and is null for a file deleted outside
 * the app. `inTrash` is null when the file was never trashed, true while the trash still holds
 * its copy, and false once the copy is gone.
 */
final readonly class FileRemoval
{
    public function __construct(
        public string $removedAt,
        public string $reason,
        public ?string $taskKey,
        public ?bool $inTrash,
    ) {}

    /**
     * The removal from the history row, or null when the row's item still has a live version.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): ?self
    {
        $removedAt = RowCast::nullableString($row['removed_at'] ?? null);
        if ($removedAt === null) {
            return null;
        }

        return new self(
            $removedAt,
            RowCast::string($row['removed_reason'] ?? null),
            RowCast::nullableString($row['removed_task_key'] ?? null),
            RowCast::nullableBool($row['removed_in_trash'] ?? null),
        );
    }

    /** True when the library or library path left the app, so the file may still be on disk. */
    public function isLibraryRemoval(): bool
    {
        return $this->reason === DeleteReason::LIBRARY_DELETED || $this->reason === DeleteReason::LIBRARY_PATH_DELETED;
    }
}

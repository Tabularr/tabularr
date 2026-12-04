<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Core\Utils\RowCast;
use App\Library\Files\TrashLedgerQuery;
use App\Library\Files\TrashRemovalReason;

/**
 * One row of the durable trash ledgers, as the Trash settings page reads it. A deleted file is
 * a `media_file_trash_entries` entry joined to the `media_files` row it belongs to, reading its
 * own columns once a purge removed that row. A backup copy is a `task_trash_copies` row, where
 * `filename` is the copy's own name and `filePath` is its source file.
 *
 * This is the one read model allowed to carry a row whose copy is gone, meaning
 * `removedAt !== null`. Every other consumer of `trashed_path` joins
 * `AND mft.deleted_at IS NULL` and never sees them. See
 * {@see \App\Library\Files\TrashRemovalReason}.
 */
final readonly class TrashLedgerEntry
{
    public const string KIND_FILE = TrashLedgerQuery::KIND_FILE;
    public const string KIND_COPY = TrashLedgerQuery::KIND_COPY;

    public function __construct(
        public int $mediaFileId,
        public string $trashedPath,
        public ?string $removedAt,
        public ?string $removedReason,
        public string $filename,
        public string $filePath,
        public ?int $fileSize,
        public ?string $deletedAt,
        public string $deletedReason,
        /**
         * The job whose per-file log covers this trashing, and that log's `job_files` row.
         * Both are 0 when no run left one. Together they are what
         * `/partials/task-log/{job}?media_file_id=…&file_history_id=…` wants, so the page
         * can offer the View Log button the task monitor draws.
         */
        public int $logJobId = 0,
        public int $logFileHistoryId = 0,
        public string $changeTaskKey = '',
        public string $kind = self::KIND_FILE,
        /** The entry's `media_file_id`, or the backup copy's `task_trash_copies.id`. */
        public int $rowId = 0,
        /** A backup copy's role. Empty for a deleted file. */
        public string $role = '',
        /** The row's `media_files` row is gone, because a purge removed it. */
        public bool $purged = false,
        /** The volume the copy was on when it was trashed, or null for a row older than the record. */
        public ?string $trashVolume = null,
    ) {}

    /** The key the page selects a row by, because the two ledgers' ids overlap. */
    public function key(): string
    {
        return $this->kind . ':' . ($this->rowId > 0 ? $this->rowId : $this->mediaFileId);
    }

    public function isBackupCopy(): bool
    {
        return $this->kind === self::KIND_COPY;
    }

    /**
     * Whether a task log exists for this row. A backup copy's run may keep no per-file row, and
     * the log of the run still answers what made the copy.
     */
    public function hasTaskLog(): bool
    {
        return $this->logJobId > 0 && ($this->isBackupCopy() || $this->logFileHistoryId > 0);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        // The pair is written together, so it is read together. A reason without a
        // timestamp renders as a removal with no date, which is the shape the legacy
        // backfill reserves for itself. The ledger's `deleted_at` and `deleted_reason` arrive
        // aliased, because the row also carries the file's own `deleted_at`.
        $removedAt = RowCast::nullableString($row['removed_at'] ?? null);
        $removedReason = RowCast::nullableString($row['removed_reason'] ?? null);
        if ($removedAt === null || $removedAt === '') {
            $removedAt = null;
            $removedReason = null;
        }

        return new self(
            mediaFileId: RowCast::int($row['media_file_id'] ?? 0),
            trashedPath: RowCast::string($row['trashed_path'] ?? ''),
            removedAt: $removedAt,
            removedReason: $removedReason,
            filename: RowCast::string($row['filename'] ?? ''),
            filePath: RowCast::string($row['file_path'] ?? ''),
            fileSize: ($row['file_size'] ?? null) === null ? null : RowCast::int($row['file_size']),
            deletedAt: RowCast::nullableString($row['deleted_at'] ?? null),
            deletedReason: RowCast::string($row['deleted_reason'] ?? ''),
            logJobId: RowCast::int($row['log_job_id'] ?? 0),
            logFileHistoryId: RowCast::int($row['log_file_history_id'] ?? 0),
            changeTaskKey: RowCast::string($row['change_task_key'] ?? ''),
            kind: RowCast::string($row['kind'] ?? self::KIND_FILE),
            rowId: RowCast::int($row['row_id'] ?? 0),
            role: RowCast::string($row['role'] ?? ''),
            purged: RowCast::int($row['purged'] ?? 0) === 1,
            trashVolume: RowCast::nullableString($row['trash_volume'] ?? null),
        );
    }

    /** The ledger believes the copy is still sitting in the trash directory. */
    public function isInTrash(): bool
    {
        return $this->removedAt === null;
    }

    /**
     * The file is back in the library and live again, because a restore cleared its
     * `deleted_at` and `deleted_reason`.
     *
     * The page has to know, because it renders those two cleared columns as "trashed on"
     * and "why". Running the delete-reason vocabulary over the resulting empty string
     * produces "Removed", which is false for a file sitting live on disk.
     */
    public function isLiveAgain(): bool
    {
        return $this->kind === self::KIND_FILE && !$this->purged && $this->deletedAt === null;
    }

    /**
     * Whether the removal date is a real cleanup date rather than the floor the legacy
     * backfill wrote. An `unknown` row's `deleted_at` is the file's soft-delete time, and
     * the copy left at some unrecorded moment after that, so presenting it as a removal
     * date would invent a fact the app never had.
     */
    public function hasRealRemovalDate(): bool
    {
        return $this->removedAt !== null && $this->removedReason !== TrashRemovalReason::UNKNOWN;
    }
}

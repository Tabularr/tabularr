<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * The Source chip above the Settings, Trash table, saying what put the file in the trash.
 *
 * Backup Copies asks for the `task_trash_copies` rows, which a deleted-file reason does not
 * describe. The other two ask for `media_file_trash_entries` rows.
 *
 * It is the chip that keeps the page usable. `processed` rows, the originals a task
 * rewrote, outnumber user deletions by orders of magnitude on a working library, so
 * without a way to ask for the deletions the interesting rows sit behind thousands of
 * routine ones.
 *
 * The reason sets are the `deleted_reason` values that can reach the ledger. `consumed` is
 * absent, because {@see \App\Tasks\Batch\Processors\OutputFileReconciler} soft-deletes a
 * consumed auxiliary file without a trash destination, so those bytes never reach the
 * trash directory and no ledger row exists for them.
 */
enum TrashLedgerSource: string
{
    case All  = '';
    case User = 'user';
    case Task = 'task';
    case BackupCopies = 'backup-copies';

    public function label(): string
    {
        return match ($this) {
            self::All  => 'All Sources',
            self::User => 'Deleted by User',
            self::Task => 'Replaced by a Task',
            self::BackupCopies => 'Backup Copies',
        };
    }

    /**
     * The `media_files.deleted_reason` values this chip admits. It is empty for All,
     * which adds no predicate rather than an IN over every known reason, so a row written
     * by a future reason still appears in the unfiltered view.
     *
     * @return list<string>
     */
    public function deleteReasons(): array
    {
        return match ($this) {
            self::All, self::BackupCopies => [],
            // An upload's Replace is the user's choice, made file by file in the dialog.
            self::User => [DeleteReason::TRASHED, DeleteReason::FOLDER_TRASHED, DeleteReason::UPLOAD_REPLACED],
            self::Task => [DeleteReason::PROCESSED, DeleteReason::ROLLED_BACK],
        };
    }

    /** The kind of ledger row this chip admits, or null for both. */
    public function rowKind(): ?string
    {
        return match ($this) {
            self::All          => null,
            self::User, self::Task => 'file',
            self::BackupCopies => 'copy',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(
            static fn(self $case): array => ['value' => $case->value, 'label' => $case->label()],
            self::cases(),
        );
    }
}

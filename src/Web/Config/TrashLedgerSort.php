<?php

declare(strict_types=1);

namespace App\Web\Config;

/** The sortable columns of the trash ledger. */
enum TrashLedgerSort: string
{
    case File = 'file';
    case Size = 'size';
    case Trashed = 'trashed';
    case Why = 'why';
    case Extension = 'extension';

    /**
     * Returns a fixed SQL expression for the selected column, over the column names
     * {@see \App\Web\Repositories\TrashLedgerRepository} gives both ledgers.
     */
    public function expression(): string
    {
        return match ($this) {
            self::File => 'filename COLLATE NOCASE',
            self::Size => 'file_size',
            self::Trashed => 'COALESCE(deleted_at, removed_at)',
            self::Why => 'trash_reason_label(kind, role, deleted_at, deleted_reason, change_task_key) COLLATE NOCASE',
            self::Extension => 'COALESCE(file_extension, trash_extension(filename)) COLLATE NOCASE',
        };
    }
}

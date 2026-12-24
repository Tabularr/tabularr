<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * A title folder that a run asked Sonarr or Radarr to move, as one `title-folder-move` row of the owed
 * work ledger holds it: the folder's path before and after the move, the process of the run, and what
 * {@see OwedRenameNote} says of the run and of the attempts to finish the row.
 */
final readonly class OwedTitleFolderMove
{
    public function __construct(
        public int $id,
        public string $oldPath,
        public string $newPath,
        public ProcessIdentity $writer,
        public OwedRenameNote $note = new OwedRenameNote(),
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $detail = Json::decodeStoredArrayOrEmpty(RowCast::string($row['detail'] ?? ''));

        return new self(
            RowCast::int($row['id'] ?? 0),
            RowCast::string($row['old_path'] ?? ''),
            RowCast::string($detail['new_path'] ?? ''),
            new ProcessIdentity(RowCast::int($detail['worker_pid'] ?? 0), RowCast::string($detail['worker_start_mark'] ?? '')),
            OwedRenameNote::from($detail),
        );
    }
}

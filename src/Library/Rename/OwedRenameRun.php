<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * A run of a task that writes an Undo list, as one `rename-run` row of the owed work ledger holds it: the
 * process that runs it, when it began, as a Unix time, and what {@see OwedRenameNote} says of the run,
 * whose job is the one whose Undo list names the renames.
 */
final readonly class OwedRenameRun
{
    public function __construct(
        public int $id,
        public ProcessIdentity $writer,
        public int $writtenAt,
        public OwedRenameNote $note = new OwedRenameNote(),
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['id'] ?? 0),
            new ProcessIdentity(RowCast::int($row['worker_pid'] ?? 0), RowCast::string($row['worker_start_mark'] ?? '')),
            RowCast::int($row['written_at'] ?? 0),
            OwedRenameNote::from(Json::decodeStoredArrayOrEmpty(RowCast::string($row['detail'] ?? ''))),
        );
    }
}

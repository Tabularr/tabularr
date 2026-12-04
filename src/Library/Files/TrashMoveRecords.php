<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Models\Result;

/**
 * The record a move into the trash writes before the bytes move, and takes back when the move
 * fails. {@see OwedTrashRecords} keeps it in the main database.
 */
interface TrashMoveRecords
{
    /** @return Result<int> The record's id. */
    public function owe(string $trashPath, string $sourcePath, string $anchorPath, ?TrashRecordHint $hint = null): Result;

    /** @return Result<int> The records deleted. */
    public function forget(string $trashPath): Result;

    /** @return Result<int> The records changed. */
    public function releaseTitle(int $jobId, string $titlePath): Result;

    /**
     * Whether a record of the copy at `$trashPath`, owed or settled, names `$sourcePath` as the
     * file it is a copy of, so a run can take a copy an earlier run of its own left there and
     * never one of another file that shares its name in the trash.
     *
     * @return Result<bool>
     */
    public function recordsCopyOf(string $trashPath, string $sourcePath): Result;
}

<?php

declare(strict_types=1);

namespace App\Library\Restore;

use App\Core\Models\Result;

/** Queues remote updates after a file and its library record are restored. */
interface RestoreCompletionQueue
{
    /** @return Result<mixed> */
    public function queue(int $mediaFileId, string $restoredPath): Result;
}

<?php

declare(strict_types=1);

namespace App\Library\Restore;

/**
 * Says why a restore must leave a file alone while an output a task made from it waits in Staged
 * Files, because the restore would set that file aside and leave the output with no original to
 * replace. The task engine answers it, which owns Staged Files.
 */
interface WaitingOutputs
{
    /** Why the file at this path must stay as it is, or null when no output waits for it. */
    public function refusalFor(string $path): ?string;
}

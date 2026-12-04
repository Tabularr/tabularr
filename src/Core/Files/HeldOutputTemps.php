<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Models\Result;

/**
 * The output temp files a user decision still holds, which no sweeper may delete.
 *
 * A staged output waits in `.tmp/` beside its original for as long as the user takes to
 * accept or reject it, so neither the age nor the owning process says whether it is
 * abandoned. {@see \App\Tasks\Staging\StagedOutputRepository} answers from the
 * `staged_outputs` table.
 */
interface HeldOutputTemps
{
    /**
     * Every held temp path, keyed by {@see \App\Core\Utils\PathNormalizer::onDiskKey()}.
     *
     * A sweeper that cannot get the answer deletes nothing, because a staged output lost to
     * a failed read is user work gone.
     *
     * @return Result<array<string, true>>
     */
    public function heldPathKeys(): Result;
}

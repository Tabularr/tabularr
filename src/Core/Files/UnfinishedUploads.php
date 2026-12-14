<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Models\Result;

/**
 * The browser uploads whose task has not ended yet, which no sweep may take the staging files of.
 *
 * The browser sends every byte of an upload while its task still waits in the queue, so an
 * upload whose files all arrived can wait unwritten for longer than a day behind other runs,
 * and its staging files then hold the only copy of what the person was told had arrived.
 * {@see \App\Tasks\User\Manage\UnfinishedUploadRuns} answers from the `jobs` table.
 */
interface UnfinishedUploads
{
    /**
     * The staging id of every upload whose task is queued, starting, running, or being
     * canceled, as keys.
     *
     * A sweep that cannot get the answer takes no upload's files, because a finished upload
     * lost to a failed read is the person's work gone.
     *
     * @return Result<array<string, true>>
     */
    public function stagingIds(): Result;
}

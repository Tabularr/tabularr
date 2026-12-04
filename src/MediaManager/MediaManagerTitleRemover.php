<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerTitleRemoval;

/**
 * Removes one title from the media manager that holds it, in two steps.
 *
 * {@see plan()} resolves the title before any file moves, so a title that cannot be resolved
 * stops a delete with every file in place. {@see remove()} sends the removal once every file of
 * the title is in the trash. {@see MediaManagerTitleRemovers} holds one service per type.
 */
interface MediaManagerTitleRemover extends ConnectionPort
{
    /**
     * Resolves which item removing this title deletes, and sends nothing.
     *
     * Success carries the removal. A no-op means there is nothing to remove, and the file work
     * still proceeds. A failure means the title cannot be resolved, so nothing may move.
     *
     * @param bool $addExclusion Whether the removal also keeps import lists from adding the title again.
     * @return Result<MediaManagerTitleRemoval>
     */
    public function plan(string $titlePath, bool $addExclusion): Result;

    /**
     * Sends one planned removal.
     *
     * A failure means the media manager still holds the title. A success carries true when
     * every part the plan asked for holds, and false when the title is gone but the exclusion
     * it asked for could not be verified.
     *
     * @return Result<bool>
     */
    public function remove(MediaManagerTitleRemoval $plan): Result;
}

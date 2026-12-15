<?php

declare(strict_types=1);

namespace App\ImageCache;

use App\Core\Models\Result;

/**
 * The port through which the artwork cache learns how new each title is, so that a trim drops the
 * posters nobody opened from the oldest title on.
 */
interface TitlesNewestFirst
{
    /**
     * The id of every title of the library, the newest first, as the Recently Added strip orders them.
     *
     * @return Result<list<int>>
     */
    public function newestFirst(): Result;
}

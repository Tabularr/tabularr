<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerAddDestination;
use App\MediaManager\Models\MediaManagerTitleAddition;

/**
 * Adds a title to a media manager that does not hold it, in two steps.
 *
 * {@see destination()} reads a connection's root folders and quality profiles once, and
 * {@see add()} adds one title through it. {@see MediaManagerTitleAdders} holds one service
 * per type.
 */
interface MediaManagerTitleAdder extends ConnectionPort
{
    /**
     * The connection a title is added through, by its `connections` id.
     *
     * A failure means the connection is gone, turned off or did not answer, so no title can
     * be added through it.
     *
     * @return Result<MediaManagerAddDestination>
     */
    public function destination(int $connectionId): Result;

    /**
     * Adds one title, or with `$dryRun` finds it and sends nothing.
     *
     * Success carries the media manager's id for the title, 0 on a dry run. A no-op means the
     * media manager holds the title already. A failure means it was not added, and the
     * message says why.
     *
     * @return Result<int>
     */
    public function add(MediaManagerAddDestination $destination, MediaManagerTitleAddition $addition, bool $dryRun): Result;
}

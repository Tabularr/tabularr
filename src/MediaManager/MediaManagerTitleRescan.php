<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerTitle;

/**
 * Rescans one title in the media manager that holds it, and waits for the rescan to finish.
 *
 * {@see MediaManagerTitleRescans} holds one service per type that can rescan a whole title, so
 * a type with no service is one a run never asks. {@see MediaManagerTitles} routes a title path
 * here.
 */
interface MediaManagerTitleRescan extends ConnectionPort
{
    /**
     * The title a title folder belongs to.
     *
     * A folder the media manager cannot speak for is a no-op, and so is a copy of a title it
     * holds at another folder. A folder with no id in its name, or an id the connection does
     * not hold, is a failure logged as a warning.
     *
     * @return Result<MediaManagerTitle>
     */
    public function resolveTitle(string $titlePath): Result;

    /**
     * Rescans the title and waits. A runtime failure means the media manager gave no answer and
     * may still finish, and any other failure means the rescan ended unsuccessfully.
     *
     * @param bool $mayAddTitles Whether the media manager may add a title it does not hold whose files it
     *     finds, as Lidarr adds an artist. A rescan a person asked for may, and one Tabularr sends by
     *     itself may not, because it would bring back a title the person deleted there.
     * @return Result<mixed>
     */
    public function rescanAndWait(MediaManagerTitle $title, bool $mayAddTitles): Result;
}

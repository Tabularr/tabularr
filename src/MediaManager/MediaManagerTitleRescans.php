<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerTitleRescan} of each media manager type that can rescan a whole title.
 *
 * @extends ConnectionPortRegistry<MediaManagerTitleRescan>
 */
final class MediaManagerTitleRescans extends ConnectionPortRegistry {}

<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerTitleRemover} of each media manager type that can remove a title.
 *
 * @extends ConnectionPortRegistry<MediaManagerTitleRemover>
 */
final class MediaManagerTitleRemovers extends ConnectionPortRegistry {}

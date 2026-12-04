<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerFilenameLayoutSource} of each media manager type that has a filename
 * layout, in the order maintenance refreshes them.
 *
 * @extends ConnectionPortRegistry<MediaManagerFilenameLayoutSource>
 */
final class MediaManagerFilenameLayoutSources extends ConnectionPortRegistry {}

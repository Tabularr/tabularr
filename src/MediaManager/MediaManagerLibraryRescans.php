<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerLibraryRescan} of each media manager type that can rescan a whole library.
 *
 * @extends ConnectionPortRegistry<MediaManagerLibraryRescan>
 */
final class MediaManagerLibraryRescans extends ConnectionPortRegistry {}

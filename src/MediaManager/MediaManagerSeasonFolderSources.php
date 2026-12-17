<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerSeasonFolderSource} of each media manager type that says whether a series
 * keeps its episodes in season folders.
 *
 * @extends ConnectionPortRegistry<MediaManagerSeasonFolderSource>
 */
final class MediaManagerSeasonFolderSources extends ConnectionPortRegistry {}

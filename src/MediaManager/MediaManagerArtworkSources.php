<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerArtworkSource} of each media manager type, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<MediaManagerArtworkSource>
 */
final class MediaManagerArtworkSources extends ConnectionPortRegistry {}

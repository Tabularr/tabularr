<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The watch history service of each media server type, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<MediaServerWatchHistory>
 */
final class MediaServerWatchHistories extends ConnectionPortRegistry {}

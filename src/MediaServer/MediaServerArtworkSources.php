<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaServerArtworkSource} of each media server type, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<MediaServerArtworkSource>
 */
final class MediaServerArtworkSources extends ConnectionPortRegistry {}

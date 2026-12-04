<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaServerCastPhotoSource} of each media server type, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<MediaServerCastPhotoSource>
 */
final class MediaServerCastPhotoSources extends ConnectionPortRegistry {}

<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The metadata lock service of each media server type, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<MediaServerMetadataLocks>
 */
final class MediaServerMetadataLocksRegistry extends ConnectionPortRegistry {}

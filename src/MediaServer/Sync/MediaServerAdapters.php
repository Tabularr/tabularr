<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The sync adapter of each media server type, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<MediaServerSyncAdapter<*, *>>
 */
final class MediaServerAdapters extends ConnectionPortRegistry {}

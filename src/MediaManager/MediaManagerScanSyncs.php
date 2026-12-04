<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerScanSync} of each media manager type.
 *
 * @extends ConnectionPortRegistry<MediaManagerScanSync>
 */
final class MediaManagerScanSyncs extends ConnectionPortRegistry {}

<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerTrashUnmonitor} of each media manager type that monitors items.
 *
 * @extends ConnectionPortRegistry<MediaManagerTrashUnmonitor>
 */
final class MediaManagerTrashUnmonitors extends ConnectionPortRegistry {}

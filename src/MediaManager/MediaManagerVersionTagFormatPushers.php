<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerVersionTagFormatPusher} of each media manager type that keeps a version
 * tag through a custom format.
 *
 * @extends ConnectionPortRegistry<MediaManagerVersionTagFormatPusher>
 */
final class MediaManagerVersionTagFormatPushers extends ConnectionPortRegistry {}

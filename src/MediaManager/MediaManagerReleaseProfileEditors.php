<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerReleaseProfileEditor} of each media manager type.
 *
 * @extends ConnectionPortRegistry<MediaManagerReleaseProfileEditor>
 */
final class MediaManagerReleaseProfileEditors extends ConnectionPortRegistry {}

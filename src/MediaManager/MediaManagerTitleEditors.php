<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerTitleEditor} of each media manager type whose titles can be edited.
 *
 * @extends ConnectionPortRegistry<MediaManagerTitleEditor>
 */
final class MediaManagerTitleEditors extends ConnectionPortRegistry {}

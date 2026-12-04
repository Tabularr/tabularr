<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerReleaseEditor} of each media manager type whose release facts can be edited.
 *
 * @extends ConnectionPortRegistry<MediaManagerReleaseEditor>
 */
final class MediaManagerReleaseEditors extends ConnectionPortRegistry {}

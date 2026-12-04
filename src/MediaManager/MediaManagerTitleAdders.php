<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerTitleAdder} of each media manager type that can add a title.
 *
 * @extends ConnectionPortRegistry<MediaManagerTitleAdder>
 */
final class MediaManagerTitleAdders extends ConnectionPortRegistry {}

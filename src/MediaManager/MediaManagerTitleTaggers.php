<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerTitleTagger} of each media manager type.
 *
 * @extends ConnectionPortRegistry<MediaManagerTitleTagger>
 */
final class MediaManagerTitleTaggers extends ConnectionPortRegistry {}

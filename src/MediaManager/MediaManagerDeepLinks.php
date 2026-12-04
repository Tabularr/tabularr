<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The deep link service of each media manager type.
 * @extends ConnectionPortRegistry<MediaManagerDeepLink>
 */
final class MediaManagerDeepLinks extends ConnectionPortRegistry {}

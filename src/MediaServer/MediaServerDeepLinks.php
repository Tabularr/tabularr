<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The deep link service of each media server type.
 * @extends ConnectionPortRegistry<MediaServerDeepLink>
 */
final class MediaServerDeepLinks extends ConnectionPortRegistry {}

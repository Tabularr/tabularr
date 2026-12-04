<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The episode order service of each media server type, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<MediaServerShowOrders>
 */
final class MediaServerShowOrdersRegistry extends ConnectionPortRegistry {}

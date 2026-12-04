<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The notify client of each media server type, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<MediaServerNotifyClient>
 */
final class MediaServerNotifyClients extends ConnectionPortRegistry {}

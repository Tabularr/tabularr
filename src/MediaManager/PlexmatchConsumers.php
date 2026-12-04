<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The media managers that may write `.plexmatch` files, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<PlexmatchConsumer>
 */
final class PlexmatchConsumers extends ConnectionPortRegistry {}

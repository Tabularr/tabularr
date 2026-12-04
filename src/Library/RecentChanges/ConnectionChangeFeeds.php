<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The change feed of each connection type that has one.
 * @extends ConnectionPortRegistry<ConnectionChangeFeed>
 */
final class ConnectionChangeFeeds extends ConnectionPortRegistry {}

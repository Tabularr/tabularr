<?php

declare(strict_types=1);

namespace App\Connections\Registry\Detection;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The detector of each connection type that can be found on a host.
 *
 * @extends ConnectionPortRegistry<ConnectionDetector>
 */
final class ConnectionDetectorRegistry extends ConnectionPortRegistry {}

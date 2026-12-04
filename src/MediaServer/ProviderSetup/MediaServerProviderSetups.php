<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The provider setup of each media server type that has one, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<MediaServerProviderSetup>
 */
final class MediaServerProviderSetups extends ConnectionPortRegistry {}

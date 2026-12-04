<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The `.plexmatch` reader of each media server type that has one, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<PlexmatchReader>
 */
final class PlexmatchReaders extends ConnectionPortRegistry {}

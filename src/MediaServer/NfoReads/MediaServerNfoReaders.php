<?php

declare(strict_types=1);

namespace App\MediaServer\NfoReads;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The NFO reader of each media server type that has one, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<MediaServerNfoReader>
 */
final class MediaServerNfoReaders extends ConnectionPortRegistry {}

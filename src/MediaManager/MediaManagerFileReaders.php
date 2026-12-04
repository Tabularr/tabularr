<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerFileReader} of each media manager type.
 *
 * @extends ConnectionPortRegistry<MediaManagerFileReader>
 */
final class MediaManagerFileReaders extends ConnectionPortRegistry {}

<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerSeriesTypeSource} of each media manager type that gives a series a type.
 *
 * @extends ConnectionPortRegistry<MediaManagerSeriesTypeSource>
 */
final class MediaManagerSeriesTypeSources extends ConnectionPortRegistry {}

<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerTitleListing} of each media manager type that can say where it lists a
 * title's item.
 *
 * @extends ConnectionPortRegistry<MediaManagerTitleListing>
 */
final class MediaManagerTitleListings extends ConnectionPortRegistry {}

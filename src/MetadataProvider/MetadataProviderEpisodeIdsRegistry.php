<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The episode id conversion of each metadata provider type that has one.
 *
 * @extends ConnectionPortRegistry<MetadataProviderEpisodeIds>
 */
final class MetadataProviderEpisodeIdsRegistry extends ConnectionPortRegistry {}

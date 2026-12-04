<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The episode service of each metadata provider type that serves episodes.
 *
 * @extends ConnectionPortRegistry<MetadataProviderEpisodes>
 */
final class MetadataProviderEpisodesRegistry extends ConnectionPortRegistry {}

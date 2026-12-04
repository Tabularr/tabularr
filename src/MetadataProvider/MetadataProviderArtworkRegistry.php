<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The image service of each metadata provider type.
 *
 * @extends ConnectionPortRegistry<MetadataProviderArtwork>
 */
final class MetadataProviderArtworkRegistry extends ConnectionPortRegistry {}

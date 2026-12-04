<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The title service of each metadata provider type.
 *
 * @extends ConnectionPortRegistry<MetadataProviderTitles>
 */
final class MetadataProviderTitlesRegistry extends ConnectionPortRegistry {}

<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerFileRenamer} of each media manager type that suggests file names.
 *
 * @extends ConnectionPortRegistry<MediaManagerFileRenamer>
 */
final class MediaManagerFileRenamers extends ConnectionPortRegistry {}

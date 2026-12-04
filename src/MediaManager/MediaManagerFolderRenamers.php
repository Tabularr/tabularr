<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerFolderRenamer} of each media manager type.
 *
 * @extends ConnectionPortRegistry<MediaManagerFolderRenamer>
 */
final class MediaManagerFolderRenamers extends ConnectionPortRegistry {}

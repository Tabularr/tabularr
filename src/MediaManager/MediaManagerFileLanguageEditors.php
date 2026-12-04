<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerFileLanguageEditor} of each media manager type.
 *
 * @extends ConnectionPortRegistry<MediaManagerFileLanguageEditor>
 */
final class MediaManagerFileLanguageEditors extends ConnectionPortRegistry {}

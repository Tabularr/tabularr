<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The reader of the media managers each subtitle manager type follows.
 * @extends ConnectionPortRegistry<SubtitleManagerFollows>
 */
final class SubtitleManagerFollowsRegistry extends ConnectionPortRegistry {}

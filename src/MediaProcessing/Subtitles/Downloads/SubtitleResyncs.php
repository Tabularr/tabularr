<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The sync of a downloaded subtitle that each subtitle manager type offers.
 * @extends ConnectionPortRegistry<SubtitleResync>
 */
final class SubtitleResyncs extends ConnectionPortRegistry {}

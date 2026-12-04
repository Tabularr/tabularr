<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The download history reader of each subtitle manager type.
 * @extends ConnectionPortRegistry<SubtitleDownloadHistory>
 */
final class SubtitleDownloadHistories extends ConnectionPortRegistry {}

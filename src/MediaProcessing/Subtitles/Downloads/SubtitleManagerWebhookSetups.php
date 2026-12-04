<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The webhook setup of each subtitle manager type.
 * @extends ConnectionPortRegistry<SubtitleManagerWebhookSetup>
 */
final class SubtitleManagerWebhookSetups extends ConnectionPortRegistry {}

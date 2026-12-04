<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The webhook setup of each media manager type.
 * @extends ConnectionPortRegistry<MediaManagerWebhookSetup>
 */
final class MediaManagerWebhookSetups extends ConnectionPortRegistry {}

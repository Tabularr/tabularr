<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The {@see MediaManagerFileRecords} of each media manager type that records files.
 *
 * @extends ConnectionPortRegistry<MediaManagerFileRecords>
 */
final class MediaManagerFileRecordPorts extends ConnectionPortRegistry {}

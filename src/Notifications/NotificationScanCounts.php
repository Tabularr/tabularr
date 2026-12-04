<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * What one scan found, as `scan.finished` carries it. `ScanCounts` in `api/openapi.yaml`
 * describes the same shape.
 *
 * `titlesNotAnnounced` counts the titles the scan added without a `title.added`, because the
 * scan was a library's first or passed the cap on announced titles.
 */
final readonly class NotificationScanCounts
{
    public function __construct(
        public int $filesScanned,
        public int $filesAdded,
        public int $filesChanged,
        public int $filesRenamed,
        public int $filesMoved,
        public int $filesMissing,
        public int $titlesAdded,
        public int $titlesNotAnnounced,
    ) {}
}

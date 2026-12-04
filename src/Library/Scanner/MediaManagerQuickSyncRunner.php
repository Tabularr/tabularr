<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\MediaManager\MediaManagerScanSyncs;

/**
 * Runs a quick media manager sync, which syncs only the titles that need it. Those have no
 * `mediamanager_titles` row, a row whose `remote_updated_at` is NULL, or a library path now
 * bound to another connection.
 *
 * An optional directory path limits the sync to a subtree, such as the directory the
 * library scanner has just scanned. It makes one pass per media manager type, each limited to
 * that type's titles, and logs their sum.
 */
class MediaManagerQuickSyncRunner
{
    public function __construct(
        private readonly MediaManagerScanSyncs $mediaManagerScanSyncs,
        private readonly LoggerInterface       $logger,
    ) {}

    public function run(?string $directoryPrefix = null): void
    {
        $this->logger->debug('run: directoryPrefix=' . ($directoryPrefix ?? 'ALL'), LogCategory::forClass(self::class));

        $updated = 0;
        $unchanged = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($this->mediaManagerScanSyncs->types() as $type) {
            $stats = $this->mediaManagerScanSyncs->forType($type)?->syncQuick($type, $directoryPrefix);
            if ($stats === null) {
                continue;
            }
            $updated += $stats->getUpdated();
            $unchanged += $stats->getUnchanged();
            $skipped += $stats->getSkipped();
            $failed += $stats->getFailed();
        }

        $this->logger->verbose('Media manager quick sync complete.');
        $this->logger->debug(sprintf(
            'Updated=%d Unchanged=%d Skipped=%d Failed=%d',
            $updated,
            $unchanged,
            $skipped,
            $failed,
        ));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Core\Progress\WorkProgressListener;
use App\Library\Merge\DeferredMerge;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Support\MediaServerSyncStats;

/**
 * The scan's Plex pass in the argument order the scan suites were written against, which was
 * the Plex adapter's own scoped entry point. See {@see ForwardingMediaServerSync}.
 */
interface PlexScanCalls
{
    /**
     * @param list<string> $scopePaths
     * @param array<string, list<string>> $pendingTitlePaths
     * @return array<string, MediaServerSyncStats>
     */
    public function syncScopedForPaths(
        array                 $scopePaths,
        bool                  $sweep,
        bool                  $checkFiles = false,
        bool                  $respectWatermark = false,
        ?WorkProgressListener $progress = null,
        MusicSectionMode      $musicSections = MusicSectionMode::Include,
        ?DeferredMerge        $deferredMerge = null,
        array                 $pendingTitlePaths = [],
    ): array;
}

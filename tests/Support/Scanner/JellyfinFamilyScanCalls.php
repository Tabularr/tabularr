<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Core\Progress\WorkProgressListener;
use App\Library\Merge\DeferredMerge;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Support\MediaServerSyncStats;

/**
 * The scan's Jellyfin and Emby pass in the argument order the scan suites were written
 * against, which was the Jellyfin family adapter's own scoped entry point. See
 * {@see ForwardingMediaServerSync}.
 */
interface JellyfinFamilyScanCalls
{
    /**
     * @param list<string> $scopePaths
     * @param array<string, list<string>> $pendingTitlePaths
     * @return array<string, MediaServerSyncStats>
     */
    public function syncScopedForPaths(
        MediaServerService    $service,
        array                 $scopePaths,
        bool                  $sweep,
        bool                  $respectWatermark = false,
        ?WorkProgressListener $progress = null,
        bool                  $fullWalk = true,
        MusicSectionMode      $musicSections = MusicSectionMode::Include,
        ?DeferredMerge        $deferredMerge = null,
        array                 $pendingTitlePaths = [],
        bool                  $sweepsAfterCountCheck = false,
    ): array;
}

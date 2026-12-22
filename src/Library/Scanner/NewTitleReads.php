<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Connections\Registry\ConnectionRole;
use App\Core\Progress\NullWorkProgress;
use App\MetadataProvider\MetadataProviderScanPhases;
use App\MetadataProvider\Models\MetadataProviderPassKind;

/**
 * Reads what a library scan reads for a title it finds, for one title folder that no scan has read
 * yet, outside a scan. Write .plexmatch Files reads a series Sonarr just imported this way, in the
 * run the import trigger starts before any scan, so it can plan the series' lines in that run.
 *
 * The reads are the scan's own: the media manager quick sync of the folder, which reads the Sonarr,
 * Radarr, or Lidarr row of a title that has none, and then each metadata provider's `Changed` pass
 * over the folder, which matches the title by the ids that row gives, fetches it, and for a series
 * fetches every order the provider offers. The fence holds the folder alone, as a scan given that
 * folder holds it. Nothing here asks a media server anything, and the caller merges the title, so
 * the episode map judges its files.
 */
class NewTitleReads
{
    public function __construct(
        private readonly MediaManagerQuickSyncRunner $mediaManagers,
        private readonly MetadataProviderScanPhases $providers,
    ) {}

    public function read(string $titlePath): void
    {
        $this->mediaManagers->run($titlePath);
        $fence = ScanFence::selected([$titlePath]);
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $this->providers->run($type, MetadataProviderPassKind::Changed, $fence->select([$titlePath]), $fence, new NullWorkProgress());
        }
    }
}

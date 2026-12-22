<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Connections\Registry\ConnectionRole;
use App\Core\Progress\NullWorkProgress;
use App\Library\Services\LiveFileRegistrar;
use App\MetadataProvider\MetadataProviderScanPhases;
use App\MetadataProvider\Models\MetadataProviderPassKind;

/**
 * Reads what a library scan reads for a title it finds, for one title folder, outside a scan. Write
 * .plexmatch Files reads a series Sonarr just imported this way, in the run the import trigger
 * starts before any scan, so it can plan every line of the series in that run.
 *
 * The reads are the scan's own. The folder is walked with the scan's file search and its filter, and
 * each file Tabularr does not hold yet is added through {@see LiveFileRegistrar}, which inserts a file
 * as the scan inserts one, because Sonarr imports the files of a series one by one and the run is
 * handed only the first. Then the media manager quick sync of the folder reads the Sonarr, Radarr, or
 * Lidarr row of the title and its files, and, for a title no scan has read, each metadata provider's
 * `Changed` pass over the folder matches the title by the ids that row gives, fetches it, and for a
 * series fetches every order the provider offers. The fence holds the folder alone, as a scan given
 * that folder holds it. MediaInfo is left to the next scan, as for any file a task adds. Nothing here
 * asks a media server anything, and the caller merges the title, so the episode map judges its files.
 */
class NewTitleReads
{
    public function __construct(
        private readonly FileSearch $search,
        private readonly LiveFileRegistrar $registrar,
        private readonly MediaManagerQuickSyncRunner $mediaManagers,
        private readonly MetadataProviderScanPhases $providers,
    ) {}

    /** @param bool $providers Whether the metadata providers are read too, for a title no scan has read. */
    public function read(string $titlePath, bool $providers): void
    {
        $this->search->searchScope([$titlePath], []);
        $files = $this->search->getFiles();
        $this->search->clear();
        foreach ($files as $file) {
            $this->registrar->register($file, $titlePath);
        }
        $this->mediaManagers->run($titlePath);
        if (!$providers) {
            return;
        }
        $fence = ScanFence::selected([$titlePath]);
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $this->providers->run($type, MetadataProviderPassKind::Changed, $fence->select([$titlePath]), $fence, new NullWorkProgress());
        }
    }
}

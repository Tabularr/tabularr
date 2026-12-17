<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\Result;
use App\MediaManager\MediaManagerSeasonFolderSource;

/** Reads whether Sonarr keeps a series' episodes in season folders, its Use Season Folders. */
final readonly class SonarrSeasonFolders implements MediaManagerSeasonFolderSource
{
    public function __construct(private ServarrProcessor $processor) {}

    public function types(): array
    {
        return ['sonarr'];
    }

    public function usesSeasonFolders(string $titlePath): Result
    {
        return $this->processor->seasonFolders($titlePath);
    }
}

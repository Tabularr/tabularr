<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;

/** Answers which Sonarr, Radarr or Lidarr connection owns a title path, through {@see ServarrContextProcessor}. */
final readonly class ServarrPathContexts implements MediaManagerPathContexts
{
    public function __construct(private ServarrContextProcessor $contextProcessor) {}

    public function contextFor(string $titlePath): ?MediaManagerPathContext
    {
        $context = $this->contextProcessor->create($titlePath);
        if ($context === null) {
            return null;
        }

        return new MediaManagerPathContext(
            $context->getType(),
            $context->getConnectionName(),
            $context->notifiesOnChanges(),
            $context->getConnectionKey(),
        );
    }

    public function libraryPathsOf(string $type): array
    {
        return $this->contextProcessor->assignedLibraryPaths(strtolower($type));
    }
}

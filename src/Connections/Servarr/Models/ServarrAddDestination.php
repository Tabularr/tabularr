<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\MediaManager\Models\MediaManagerAddDestination;

/**
 * A Sonarr, Radarr or Lidarr connection titles are added through, with its root folders, its
 * quality profiles by id and, for Lidarr, its metadata profile ids, each read once a run.
 */
final readonly class ServarrAddDestination implements MediaManagerAddDestination
{
    /**
     * @param list<array{path: string, metadataProfileId: int}> $rootFolders
     * @param array<int, string> $qualityProfiles
     * @param list<int> $metadataProfileIds
     */
    public function __construct(
        public ServarrContext $context,
        public array $rootFolders,
        public array $qualityProfiles,
        public array $metadataProfileIds = [],
    ) {}

    public function type(): string
    {
        return $this->context->getType();
    }

    public function connectionName(): string
    {
        return ConnectionTypeCatalog::displayName($this->context->getConnectionName(), $this->context->getType());
    }
}

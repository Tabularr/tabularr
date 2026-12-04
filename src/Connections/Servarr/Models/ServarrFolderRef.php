<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\MediaManager\Models\MediaManagerTitle;

/**
 * One Lidarr title folder, with the connection that holds it.
 *
 * Lidarr has no per-title item id to resolve, {@see \App\Connections\Servarr\Services\LidarrFolderRescan}
 * rescans the folder itself.
 */
final readonly class ServarrFolderRef implements MediaManagerTitle
{
    public function __construct(
        public ServarrContext $context,
        public string         $titlePath,
    ) {}

    public function type(): string
    {
        return $this->context->getType();
    }

    public function connectionName(): string
    {
        return $this->context->getConnectionName();
    }

    public function displayName(): string
    {
        return ConnectionTypeCatalog::displayName($this->connectionName(), $this->type());
    }
}

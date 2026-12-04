<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\MediaManager\Models\MediaManagerTitle;

/** One Sonarr series or Radarr movie, with the connection that holds it. */
final readonly class ServarrTitleRef implements MediaManagerTitle
{
    public function __construct(
        public ServarrContext $context,
        public int            $itemId,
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

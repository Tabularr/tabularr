<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionTypeCatalog;

/** The media manager connection whose library path covers a title path. */
final readonly class MediaManagerPathContext
{
    /**
     * @param string $type The connection's `connections.type`.
     * @param string $connectionName The connection's name, empty when it was saved without one.
     * @param bool $notifiesOnChanges Whether the connection's choice permits this app's changes.
     * @param string $connectionKey The connection's config key, which tells two of one name apart.
     */
    public function __construct(
        public string $type,
        public string $connectionName,
        public bool $notifiesOnChanges,
        public string $connectionKey = '',
    ) {}

    /** The connection's name, or its type's label when it was saved without one. */
    public function displayName(): string
    {
        return ConnectionTypeCatalog::displayName($this->connectionName, $this->type);
    }
}

<?php

declare(strict_types=1);

namespace App\MediaServer;

/** Runs every media server type's identity refresh, in the order the modules list them. */
final readonly class MediaServerIdentityRefreshes implements MediaServerIdentityRefresh
{
    /** @var list<MediaServerIdentityRefresh> */
    private array $refreshes;

    public function __construct(MediaServerIdentityRefresh ...$refreshes)
    {
        $this->refreshes = array_values($refreshes);
    }

    public function refreshAll(): void
    {
        foreach ($this->refreshes as $refresh) {
            $refresh->refreshAll();
        }
    }
}

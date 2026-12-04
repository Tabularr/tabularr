<?php

declare(strict_types=1);

namespace App\MediaManager;

/** Finds the media manager connection that owns a title path. */
interface MediaManagerPathContexts
{
    /** The connection whose library path covers this title path, or null when none does. */
    public function contextFor(string $titlePath): ?MediaManagerPathContext;

    /**
     * The library paths assigned to a usable connection of `$type`, in either place an adapter
     * resolves a title path from. No such connection reads a title that lies under none of them.
     *
     * @return list<string>
     */
    public function libraryPathsOf(string $type): array;
}

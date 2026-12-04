<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * The connection titles are added through, with what it answered once for every title.
 *
 * {@see \App\MediaManager\MediaManagerTitleAdder::destination()} returns it, and
 * {@see \App\MediaManager\MediaManagerTitleAdder::add()} reads it. Only the adapter that made
 * it reads what else it carries, so a caller routes it by {@see type()}.
 */
interface MediaManagerAddDestination
{
    /** The connection type, as `sonarr`. */
    public function type(): string;

    /** The connection's name, or its type's label when it was saved without one. */
    public function connectionName(): string;
}

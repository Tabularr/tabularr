<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * One title as its media manager holds it, resolved from a title path.
 *
 * {@see \App\MediaManager\MediaManagerTitleRescan::resolveTitle()} returns it, and the rescan
 * and rename ports take it back. Only the adapter that resolved it reads what else it carries,
 * so a caller routes it by {@see type()} to that adapter's service.
 */
interface MediaManagerTitle
{
    /** The connection type whose media manager holds the title. */
    public function type(): string;

    /** The connection's name, empty when it was saved without one. */
    public function connectionName(): string;

    /** The connection's name, or its type's label when the name is empty. */
    public function displayName(): string;
}

<?php

declare(strict_types=1);

// Flagged: App\Connections\Registry is the catalog, not an adapter.

namespace App\Connections\Registry;

final class Catalog
{
    public function isSeries(string $kind): bool
    {
        return $kind === 'series';
    }
}

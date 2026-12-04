<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\Tasks\TrackSelection\TrackSelector;

/** Offers the roles understood by the run-wide track selector. */
final class TrackRoleCatalogProvider implements ValueCatalogProvider
{
    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::TrackRole;
    }

    #[\Override]
    public function supplied(): array
    {
        $entries = [];
        foreach (TrackSelector::ROLES as $value => $label) {
            $entries[] = new CatalogEntry($value, $label);
        }
        return $entries;
    }

    #[\Override]
    public function library(): ?Result
    {
        return null;
    }
}

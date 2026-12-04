<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;

/**
 * Adapts one authority's list into the entries of one {@see ValueCatalog}.
 *
 * The data stays in its authority, such as `LanguageUtils` or `SubtitleFormat`, and a
 * provider holds no list of its own. {@see library()} answers null for a catalog with no
 * library source, which shows one list with no heading and no checkbox.
 */
interface ValueCatalogProvider
{
    /** The catalog this provider serves. */
    public function catalog(): ValueCatalog;

    /**
     * The values the field offers, in the authority's order.
     *
     * @return list<CatalogEntry>
     */
    public function supplied(): array;

    /**
     * The values the library holds, most used first, or null when the catalog has no
     * library source. A value outside {@see supplied()} is dropped by the registry.
     *
     * @return Result<list<string>>|null
     */
    public function library(): ?Result;
}

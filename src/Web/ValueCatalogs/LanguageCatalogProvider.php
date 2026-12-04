<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\Web\Repositories\TrackValueCountRepository;

/** Every language, ranked by the languages tracks of every type carry. */
final class LanguageCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly LanguageCatalog           $languages,
        private readonly TrackValueCountRepository $trackValues,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::Language;
    }

    #[\Override]
    public function supplied(): array
    {
        return $this->languages->entries();
    }

    #[\Override]
    public function library(): Result
    {
        return $this->trackValues->allLanguages();
    }
}

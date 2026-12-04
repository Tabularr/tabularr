<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\Tasks\TrackEdit\StreamKind;
use App\Web\Repositories\TrackValueCountRepository;

/** Every language, ranked by the languages audio tracks carry. */
final class AudioLanguageCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly LanguageCatalog           $languages,
        private readonly TrackValueCountRepository $trackValues,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::AudioLanguage;
    }

    #[\Override]
    public function supplied(): array
    {
        return $this->languages->entries();
    }

    #[\Override]
    public function library(): Result
    {
        return $this->trackValues->languages(StreamKind::Audio);
    }
}

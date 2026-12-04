<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\MediaInfo\Display\MediaInfoValueLists;
use App\Web\Repositories\TrackValueCountRepository;

/** MediaInfo channel layouts, ranked by the layouts audio tracks carry. */
final class ChannelLayoutCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly TrackValueCountRepository $trackValues,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::ChannelLayout;
    }

    #[\Override]
    public function supplied(): array
    {
        $entries = [];
        foreach (MediaInfoValueLists::CHANNEL_LAYOUTS as $layout => $name) {
            $entries[] = new CatalogEntry($layout, $name);
        }

        return $entries;
    }

    #[\Override]
    public function library(): Result
    {
        return $this->trackValues->channelLayouts();
    }
}

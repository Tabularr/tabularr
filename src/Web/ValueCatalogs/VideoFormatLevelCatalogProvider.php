<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\MediaInfo\Display\MediaInfoValueLists;
use App\Web\Repositories\TrackValueCountRepository;

/** H.264 and HEVC format levels, ranked by the levels video tracks carry. */
final class VideoFormatLevelCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly TrackValueCountRepository $trackValues,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::VideoFormatLevel;
    }

    #[\Override]
    public function supplied(): array
    {
        return array_map(
            static fn(string $level): CatalogEntry => new CatalogEntry($level, 'Level ' . $level),
            MediaInfoValueLists::FORMAT_LEVELS,
        );
    }

    #[\Override]
    public function library(): Result
    {
        return $this->trackValues->formatLevels();
    }
}

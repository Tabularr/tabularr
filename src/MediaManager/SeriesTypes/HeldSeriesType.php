<?php

declare(strict_types=1);

namespace App\MediaManager\SeriesTypes;

use App\Config\Model\SonarrSeriesType;

/**
 * What the library holds of the type Sonarr gives one series: the type, or null while Sonarr has
 * not been asked for it, and whether a Sonarr manages the series at all.
 *
 * `$connectionId` is the Sonarr the type is read from, the one whose library path holds the
 * series' folder, and 0 for a series no Sonarr manages. `$recorded` is whether the library's record
 * says that this Sonarr holds the series now, and not only that it held it once.
 */
final readonly class HeldSeriesType
{
    public function __construct(
        public int $mediaTitleId,
        public bool $managed,
        public int $connectionId,
        public ?SonarrSeriesType $type,
        public bool $recorded,
    ) {}

    /** Whether Sonarr manages the series and its type is still to be read. */
    public function isOwed(): bool
    {
        return $this->managed && $this->type === null;
    }
}

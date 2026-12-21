<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Config\Model\MediaKind;
use App\Library\ValueObjects\ScanWorkload;
use Override;

/**
 * A media manager's pass, such as Sonarr's, Radarr's, or Lidarr's, which reads the titles of its
 * kind. A forced pass reads every title of its kind in scope at its type's cost per title, the
 * new music left for wave 2 with its media info.
 */
final class MediaManagerStep extends LaneStep
{
    #[Override]
    protected function forcedFirstPassSeconds(ScanWorkload $whole): float
    {
        $kind = $this->phase->libraryKind();
        if ($kind === null) {
            return 0.0;
        }
        $titles = ($this->host()->work()->knownTitles[$kind->value] ?? 0) + match ($kind) {
            MediaKind::Series => $whole->newSeriesTitles,
            MediaKind::Movie => $whole->newOtherTitles - $whole->newSeriesTitles,
            MediaKind::Music => 0,
        };

        return self::seconds(max(0, $titles) * $this->phase->scanWeights()->forcedTitleMicroseconds);
    }

    #[Override]
    protected function unheldPassName(): string
    {
        return 'titles found by the file scan';
    }
}

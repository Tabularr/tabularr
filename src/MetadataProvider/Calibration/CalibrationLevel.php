<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

/**
 * How blind a matcher calibration run is.
 *
 * | Level | Withheld from the matcher | The user it stands for |
 * |---|---|---|
 * | Folder | The title folder's id token | Sonarr, Radarr or a media server, with plain folder names |
 * | Full | Every id, from folders and from every source | Files alone, no connected app |
 *
 * At Folder level the sources' own ids still answer first, as a pass would, and the matcher runs
 * only for a title no source names. At Full level the matcher runs for every title.
 */
enum CalibrationLevel: string
{
    case Folder = 'folder';
    case Full = 'full';

    public function label(): string
    {
        return match ($this) {
            self::Folder => 'Folder',
            self::Full   => 'Full',
        };
    }
}

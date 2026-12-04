<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Servarr\Models\ServarrApiFile;
use App\Core\Utils\Cast;

/** Maps remote release fields into the media manager snapshot. */
final class ServarrFileReleaseMapper
{
    /** @return array{release_group: ?string, quality_name: ?string, quality_source: ?string, quality_resolution: ?int, edition: ?string} */
    public static function map(ServarrApiFile $file): array
    {
        $quality = $file->quality['quality'] ?? [];
        $quality = is_array($quality) ? $quality : [];
        $resolution = Cast::toInt($quality['resolution'] ?? 0);
        return ['release_group' => $file->releaseGroup !== '' ? $file->releaseGroup : null,
            'quality_name' => Cast::toString($quality['name'] ?? '') ?: null,
            'quality_source' => Cast::toString($quality['source'] ?? '') ?: null,
            'quality_resolution' => $resolution > 0 ? $resolution : null,
            'edition' => $file->edition !== '' ? $file->edition : null];
    }
}

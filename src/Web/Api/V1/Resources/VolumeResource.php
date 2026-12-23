<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Web\Api\V1\Http\Timestamp;
use App\Web\Api\V1\Queries\VolumeRecord;

/**
 * The v1 JSON shape of a volume, `Volume` in `api/openapi.yaml`.
 */
final class VolumeResource
{
    /** @return array<string, mixed> */
    public static function toArray(VolumeRecord $volume): array
    {
        return [
            'id'         => $volume->id,
            'titleId'    => $volume->titleId,
            'number'     => $volume->number,
            'release'    => $volume->release,
            'name'       => $volume->name,
            'summary'    => $volume->summary,
            'entryCount' => $volume->entryCount,
            'createdAt'  => Timestamp::fromDb($volume->createdAt),
            'updatedAt'  => Timestamp::fromDb($volume->updatedAt),
        ];
    }
}

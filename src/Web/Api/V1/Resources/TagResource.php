<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Web\Api\V1\Http\Timestamp;
use App\Web\Api\V1\Queries\TagRecord;

/**
 * The v1 JSON shape of a tag, `Tag` in `api/openapi.yaml`.
 */
final class TagResource
{
    /** @return array<string, mixed> */
    public static function toArray(TagRecord $tag): array
    {
        return [
            'key'         => $tag->key,
            'name'        => $tag->name,
            'description' => $tag->description,
            'color'       => $tag->color,
            'icon'        => $tag->icon,
            'archived'    => $tag->archived,
            'group'       => $tag->groupId === null ? null : $tag->groupName,
            'titleCount'  => $tag->titleCount,
            'createdAt'   => Timestamp::fromDb($tag->createdAt),
            'updatedAt'   => Timestamp::fromDb($tag->updatedAt),
        ];
    }
}

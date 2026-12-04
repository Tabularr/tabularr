<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Web\Api\V1\Queries\TitleTagRecord;

/**
 * The v1 JSON shape of a tag on a title, `TitleTag` in `api/openapi.yaml`.
 */
final class TitleTagResource
{
    /** @return array{key: string, name: string, sources: list<string>} */
    public static function toArray(TitleTagRecord $tag): array
    {
        return ['key' => $tag->tagKey, 'name' => $tag->name, 'sources' => $tag->sources];
    }
}

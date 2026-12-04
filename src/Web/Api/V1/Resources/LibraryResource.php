<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Config\Model\MediaKind;
use App\Web\Api\V1\Http\Timestamp;
use App\Web\Api\V1\Queries\LibraryPathRecord;
use App\Web\Api\V1\Queries\LibraryRecord;

/**
 * The v1 JSON shape of a library, `Library` in `api/openapi.yaml`.
 */
final class LibraryResource
{
    /**
     * @param \Closure(string): string $path Translates a server path into the caller's view.
     * @return array<string, mixed>
     */
    public static function toArray(LibraryRecord $library, \Closure $path): array
    {
        return [
            'key'         => $library->key,
            'name'        => $library->name,
            'description' => $library->description,
            'type'        => $library->kind,
            'paths'       => array_map(static fn(LibraryPathRecord $libraryPath): array => [
                'path'                     => $path($libraryPath->path),
                'kind'                     => MediaKind::tryFrom($libraryPath->mediaType)?->value,
                'titleDepth'               => $libraryPath->titleDepth,
                'mediaManagerConnectionKey' => $libraryPath->mediaManagerConnectionKey,
            ], $library->paths),
            'createdAt'   => Timestamp::fromDb($library->createdAt),
            'updatedAt'   => Timestamp::fromDb($library->updatedAt),
        ];
    }
}

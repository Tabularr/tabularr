<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Web\Api\V1\Http\Timestamp;
use App\Web\Api\V1\Queries\FileRecord;
use App\Web\Api\V1\Queries\FileReleaseRecord;

/**
 * The v1 JSON shape of a file version, `File` in `api/openapi.yaml`.
 *
 * The id names one version. A rename, a move, a task's rewrite or a change on disk gives the
 * next version another id and the same `itemId`.
 */
final class FileResource
{
    /** The roles a file answers with, which {@see FileRecord::COLUMNS} reads from the file's line. */
    public const array ROLES = ['title', 'entry', 'dedicated', 'extra'];

    /**
     * @param \Closure(string): string $path Translates a server path into the caller's view.
     * @param bool $withRelease Whether the `release` include was asked for.
     * @return array<string, mixed>
     */
    public static function toArray(FileRecord $file, \Closure $path, bool $withRelease = false, ?FileReleaseRecord $release = null): array
    {
        $data = [
            'id'            => $file->id,
            'itemId'        => $file->itemId,
            'titleId'       => $file->titleId,
            'libraryKey'    => $file->libraryKey,
            'role'          => in_array($file->role, self::ROLES, true) ? $file->role : null,
            'partNumber'    => $file->partNumber,
            'entryIds'      => $file->entryIds,
            'path'          => $path($file->path),
            'name'          => $file->name,
            'extension'     => $file->extension,
            'sizeBytes'     => $file->sizeBytes,
            'modifiedAt'    => Timestamp::fromUnix($file->modifiedAt),
            'createdAt'     => Timestamp::fromDb($file->createdAt),
            'deletedAt'     => Timestamp::fromDb($file->deletedAt),
            'deletedReason' => $file->deletedReason,
        ];
        if ($withRelease) {
            $data['release'] = $release === null ? null : [
                'releaseSource'    => $release->source,
                'resolution'       => $release->resolution,
                'qualityName'      => $release->qualityName,
                'streamingService' => $release->streamingService,
                'releaseGroup'     => $release->releaseGroup,
                'edition'          => $release->edition,
                'proper'           => $release->proper,
                'repack'           => $release->repack,
                'version'          => $release->version,
                'edited'           => $release->edited,
            ];
        }

        return $data;
    }
}

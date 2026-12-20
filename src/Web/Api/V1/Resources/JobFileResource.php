<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Core\Utils\NameMark;
use App\Tasks\Execution\History\JobFileState;
use App\Web\Api\V1\Http\Timestamp;
use App\Web\Api\V1\Queries\JobFileRecord;

/**
 * The v1 JSON shape of one file of a run, `JobFile` in `api/openapi.yaml`.
 *
 * `state` is where the run stands with the file, the task monitor's tab for a resolved file.
 * `fileId` names the file version the run read, and `outputFileId` the version it wrote.
 */
final class JobFileResource
{
    /** The `state` value of each stored state. */
    public const array STATES = [
        JobFileState::Queued->value     => 'queued',
        JobFileState::Processing->value => 'processing',
        JobFileState::Changed->value    => 'changed',
        JobFileState::Unchanged->value  => 'unchanged',
        JobFileState::Skipped->value    => 'skipped',
        JobFileState::Failed->value     => 'failed',
        JobFileState::Staged->value     => 'staged',
    ];

    /**
     * @param \Closure(string): string $path Turns a server path into the caller's.
     * @return array<string, mixed>
     */
    public static function toArray(JobFileRecord $file, \Closure $path): array
    {
        return [
            'position'     => $file->position,
            'state'        => self::STATES[$file->state->value],
            'fileId'       => $file->fileId,
            'outputFileId' => $file->outputFileId,
            'path'         => $file->path === null ? null : $path($file->path),
            'summary'      => $file->summary === null ? null : NameMark::plain($file->summary),
            'resolvedAt'   => Timestamp::fromDb($file->resolvedAt),
            'hasLog'       => $file->hasLog,
        ];
    }
}

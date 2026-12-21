<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Core\Utils\NameMark;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Web\Api\V1\Http\Timestamp;
use App\Web\Repositories\FileHistoryIdentities;

/**
 * The v1 JSON shape of a file's history, `FileHistory` in `api/openapi.yaml`.
 *
 * The versions are the file's lineage as the History dialog walks it, through renames,
 * moves, task rewrites and a shared path, newest first, with the other files of each episode,
 * film, or extra it holds or held, which `ownVersion` tells apart. The task runs are the runs
 * that touched any of those files.
 */
final class FileHistoryResource
{
    /**
     * @param array{
     *     selected_media_file_id: int,
     *     media_item_id: int,
     *     files: list<array{id: int, file_path: string, filename: string, file_extension: string, file_size: int, file_mtime: int, created_at: string, deleted_at: string|null, deleted_reason: string|null, line?: string}>,
     *     task_rows: list<array{media_file_id: int, new_media_file_id: int, task_job_id: int|null, result_status: string, created_at: string, task_key: string, report_summary: string, effect: string|null}>
     * } $history As `FileHistoryRepository::fetchFileHistoryByMediaFileId()` answers it.
     * @param \Closure(string): string $path Translates a server path into the caller's view.
     * @return array<string, mixed>
     */
    public static function toArray(array $history, \Closure $path): array
    {
        return [
            'fileId'   => $history['selected_media_file_id'],
            'itemId'   => $history['media_item_id'] > 0 ? $history['media_item_id'] : null,
            'versions' => array_map(static fn(array $file): array => [
                'id'            => $file['id'],
                'path'          => $path($file['file_path']),
                'name'          => $file['filename'],
                'extension'     => $file['file_extension'],
                'sizeBytes'     => $file['file_size'],
                'modifiedAt'    => Timestamp::fromUnix($file['file_mtime']),
                'createdAt'     => Timestamp::fromDb($file['created_at']),
                'deletedAt'     => Timestamp::fromDb($file['deleted_at']),
                'deletedReason' => $file['deleted_reason'],
                'ownVersion'    => ($file['line'] ?? FileHistoryIdentities::OWN_LINE) === FileHistoryIdentities::OWN_LINE,
            ], $history['files']),
            'taskRuns' => array_map(static fn(array $run): array => [
                'jobId'     => $run['task_job_id'],
                'taskKey'   => $run['task_key'] === '' ? null : $run['task_key'],
                'state'     => self::state($run['result_status'], $run['effect']),
                'fileId'    => $run['media_file_id'],
                'newFileId' => $run['new_media_file_id'] > 0 ? $run['new_media_file_id'] : null,
                'summary'   => $run['report_summary'] === '' ? null : NameMark::plain($run['report_summary']),
                'ranAt'     => Timestamp::fromDb($run['created_at']),
            ], $history['task_rows']),
        ];
    }

    /**
     * A run's disposition of a version in the words of a job file's `state`. A file the run read
     * and left as it was is `unchanged`, and every kind of change, such as a rename, a move, or a
     * tag written to the media manager, is `changed`, which an evaluated row says in its effect.
     */
    public static function state(string $stored, ?string $effect = null): string
    {
        if ($stored === 'evaluated' && $effect !== null) {
            return match (JobFileEffect::tryFrom($effect)) {
                JobFileEffect::Changed => 'changed',
                JobFileEffect::Staged => 'staged',
                default => 'unchanged',
            };
        }

        return match ($stored) {
            'processing', 'skipped', 'failed', 'staged', 'unchanged', 'queued' => $stored,
            'evaluated', '' => 'unchanged',
            'error' => 'failed',
            default => 'changed',
        };
    }
}

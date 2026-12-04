<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Core\Utils\RowCast;
use JsonSerializable;

/**
 * Flat read-model for one row in the dynamic media table grid.
 *
 * The fixed columns are always present and typed. Any further column the selected
 * column preset asks for lands in `$extra` as mixed, and stays serializable to JSON for
 * the frontend table.
 *
 * `exists` is a file_exists check computed at fetch time and set afterward. `stale` is
 * set when the file exists on disk but its mtime or size differs from the DB record,
 * meaning the file has changed since the last scan.
 *
 * It is not readonly. The decoration pipeline, meaning resolveMediaManagerLookupColumns,
 * resolveFileColumnLookups, resolveMultiTrackColumns and the task-result merge, mutates
 * `$extra` in place after the fetch. This is a view DTO rather than a domain entity, so
 * mutable extra columns are a design choice.
 */
final class MediaTableRow implements JsonSerializable
{
    /**
     * Whether the table's filter matches this file, or null when nothing narrows the table.
     * {@see \App\Web\Repositories\MediaTableRepository} sets it after the fetch.
     */
    public ?bool $filterMatch = null;

    /** @param array<string, mixed> $extra preselected columns beyond the fixed set */
    public function __construct(
        public readonly int    $id,
        public readonly string $filename,
        public readonly string $filePath,
        public readonly string $fileExtension,
        public readonly int    $fileSize,
        public readonly int    $fileMtime,
        public readonly string $container,
        public readonly string $videoCodec,
        public readonly string $resolution,
        public readonly float  $duration,
        public readonly string $createdAt,
        public readonly string $title,
        public readonly string $basepath,
        public readonly string $groupLabel,
        public readonly string $mediaType,
        public readonly bool   $exists,
        /** @var array<string, mixed> */
        public array  $extra,
        public readonly bool   $stale = false,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row (already containing extra columns)
     * @param bool $exists file-exists check result
     * @param bool $stale file-is-stale check result (exists but mtime or size differs)
     */
    public static function fromRow(array $row, bool $exists = true, bool $stale = false): self
    {
        $fixedKeys = ['id', 'filename', 'file_path', 'file_extension', 'file_size', 'file_mtime',
            'container', 'video_codec', 'resolution', 'duration', 'created_at',
            'title', 'basepath', 'group_label', 'media_type', 'exists', 'stale', 'filter_match'];

        $extra = [];
        foreach ($row as $key => $value) {
            if (!in_array($key, $fixedKeys, true)) {
                $extra[$key] = $value;
            }
        }

        return new self(
            id           : RowCast::int($row['id'] ?? null),
            filename     : RowCast::string($row['filename'] ?? null),
            filePath     : RowCast::string($row['file_path'] ?? null),
            fileExtension: RowCast::string($row['file_extension'] ?? null),
            fileSize     : RowCast::int($row['file_size'] ?? null),
            fileMtime    : RowCast::int($row['file_mtime'] ?? null),
            container    : RowCast::string($row['container'] ?? null),
            videoCodec   : RowCast::string($row['video_codec'] ?? null),
            resolution   : RowCast::string($row['resolution'] ?? null),
            duration     : RowCast::float($row['duration'] ?? null),
            createdAt    : RowCast::string($row['created_at'] ?? null),
            title        : RowCast::string($row['title'] ?? null),
            basepath     : RowCast::string($row['basepath'] ?? null),
            groupLabel   : RowCast::string($row['group_label'] ?? null),
            mediaType    : RowCast::string($row['media_type'] ?? null),
            exists       : $exists,
            extra        : $extra,
            stale        : $stale,
        );
    }

    /**
     * Convert to the flat snake_case array shape the view/JSON boundary expects.
     *
     * Fixed columns are emitted in order, and then $extra is spread at the top level,
     * carrying col_*, media_title_id, __task_result and the rest. fromRow() excludes fixed
     * keys from extra. Serialization keeps fixed values when the extra bag contains a collision.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [
            'id'             => $this->id,
            'filename'       => $this->filename,
            'file_path'      => $this->filePath,
            'file_extension' => $this->fileExtension,
            'file_size'      => $this->fileSize,
            'file_mtime'     => $this->fileMtime,
            'container'      => $this->container,
            'video_codec'    => $this->videoCodec,
            'resolution'     => $this->resolution,
            'duration'       => $this->duration,
            'created_at'     => $this->createdAt,
            'title'          => $this->title,
            'basepath'       => $this->basepath,
            'group_label'    => $this->groupLabel,
            'media_type'     => $this->mediaType,
            'exists'         => $this->exists,
            'stale'          => $this->stale,
            'filter_match'   => $this->filterMatch,
        ];

        $out += $this->extra;

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}

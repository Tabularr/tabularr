<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * One title's `mediamanager_titles` row on an enabled connection, as Edit Title addresses it.
 *
 * `tagIds` are the stored remote tag ids as strings in ascending order, the form
 * {@see MediaManagerTitleState::$tagIds} takes. A `tags_json` that does not decode reads as none.
 */
final readonly class MediaManagerTitleEditTarget
{
    /** @param list<string> $tagIds */
    public function __construct(
        public int    $mediaTitleId,
        public int    $connectionId,
        public string $connectionName,
        public string $type,
        public string $remoteId,
        public array  $tagIds,
        public string $titlePath,
    ) {}

    /** @param array<string, mixed> $row raw SQLite ASSOC row */
    public static function fromRow(array $row): self
    {
        $tagsJson = RowCast::string($row['tags_json'] ?? null);
        $ids = Cast::toUniquePositiveIntList(trim($tagsJson) === '' ? [] : Json::decodeValue($tagsJson, $jsonError));
        sort($ids);

        return new self(
            mediaTitleId  : RowCast::int($row['media_title_id'] ?? null),
            connectionId  : RowCast::int($row['connection_id'] ?? null),
            connectionName: RowCast::string($row['connection_name'] ?? null),
            type          : RowCast::string($row['type'] ?? null),
            remoteId      : RowCast::string($row['remote_id'] ?? null),
            tagIds        : array_map(strval(...), $ids),
            titlePath     : RowCast::string($row['title_path'] ?? null),
        );
    }

    /** The reference the {@see \App\MediaManager\MediaManagerTitleEditor} takes. */
    public function ref(): MediaManagerTitleRef
    {
        return new MediaManagerTitleRef($this->connectionId, $this->type, $this->remoteId, $this->titlePath);
    }
}

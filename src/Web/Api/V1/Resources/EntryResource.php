<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Web\Api\V1\Http\Timestamp;
use App\Web\Api\V1\Queries\EntryRecord;

/**
 * The v1 JSON shape of an entry, `Entry` in `api/openapi.yaml`.
 */
final class EntryResource
{
    /** @return array<string, mixed> */
    public static function toArray(EntryRecord $entry): array
    {
        return [
            'id'                     => $entry->id,
            'volumeId'               => $entry->volumeId,
            'titleId'                => $entry->titleId,
            'number'                 => $entry->number,
            'absoluteNumber'         => $entry->absoluteNumber,
            'name'                   => $entry->name,
            'summary'                => $entry->summary,
            'durationSeconds'        => $entry->durationSeconds,
            'releaseDate'            => Timestamp::date($entry->releaseDate),
            'musicbrainzRecordingId' => $entry->musicbrainzRecordingId,
            'musicbrainzTrackId'     => $entry->musicbrainzTrackId,
            'musicbrainzWorkId'      => $entry->musicbrainzWorkId,
            'createdAt'              => Timestamp::fromDb($entry->createdAt),
            'updatedAt'              => Timestamp::fromDb($entry->updatedAt),
        ];
    }
}

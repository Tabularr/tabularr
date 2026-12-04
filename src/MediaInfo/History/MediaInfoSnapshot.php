<?php

declare(strict_types=1);

namespace App\MediaInfo\History;

use App\MediaInfo\Models\MediaInfoRecord;

/**
 * The curated MediaInfo a replaced version had, kept after its `mediainfo_*` rows are gone.
 *
 * `$record` carries only the fields {@see MediaInfoSnapshotFields} lists, and every other
 * field is null, so a compare reading it offers no "All fields" view.
 */
final readonly class MediaInfoSnapshot
{
    public function __construct(
        public int             $mediaFileId,
        public string          $capturedAt,
        public MediaInfoRecord $record,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Web\Presenters\MediaInfoCompare;

/**
 * Where a compare reads one version's MediaInfo. A live file's MediaInfo is the library's
 * stored record. A replaced version is read from its trashed copy, probed for every field,
 * and else from the snapshot kept when it was replaced, which holds only the curated fields,
 * so "All fields" is off. A staged output is probed from its file.
 */
enum CompareSource: string
{
    case Stored = 'stored';
    case TrashedCopy = 'trashed_copy';
    case Snapshot = 'snapshot';
    case StagedOutput = 'staged_output';

    /** Whether the version has every stored field, which "All fields" needs. */
    public function hasAllFields(): bool
    {
        return $this !== self::Snapshot;
    }
}

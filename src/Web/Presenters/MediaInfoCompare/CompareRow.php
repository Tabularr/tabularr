<?php

declare(strict_types=1);

namespace App\Web\Presenters\MediaInfoCompare;

use App\Web\Presenters\Diff\DiffTone;

/**
 * One row of the track map: General, Tags or a track, with each side's line and its fields.
 *
 * `$kind` is a key of {@see MediaInfoCompareKinds}. `$changes` are what the note line under
 * a changed or moved row lists. `$fields` is the curated field view, and `$extraFields` the
 * rest of the stored fields, empty when the Before side is a snapshot.
 */
final readonly class CompareRow
{
    /**
     * @param list<CompareField> $changes
     * @param list<CompareField> $fields
     * @param list<CompareField> $extraFields
     */
    public function __construct(
        public string       $kind,
        public DiffTone     $tone,
        public string       $section,
        public ?int         $beforeNumber,
        public ?int         $afterNumber,
        public ?CompareLine $before,
        public ?CompareLine $after,
        public array        $changes,
        public array        $fields,
        public array        $extraFields,
    ) {}

    /** A track has a number on at least one side, which General and Tags have on neither. */
    public function isTrack(): bool
    {
        return $this->beforeNumber !== null || $this->afterNumber !== null;
    }

    public function isChanged(): bool
    {
        return $this->kind !== MediaInfoCompareKinds::SAME;
    }
}

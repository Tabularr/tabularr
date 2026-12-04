<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;

/**
 * Finds the app's `.plexmatch` files in folders that hold no video anymore, as when the episodes
 * were moved without it or deleted.
 */
class PlexmatchLeftovers
{
    public function __construct(
        private readonly PlexmatchRepository $records,
        private readonly PlexmatchDisk $disk,
        private readonly PlexmatchSeriesRepository $series,
    ) {}

    /**
     * The ones below these folders, and those written for a series that is at one of these title
     * folders now.
     *
     * @param list<string>|null $folders null for every folder
     * @param list<string> $titlePaths
     * @return Result<list<PlexmatchRecord>>
     */
    public function among(?array $folders, array $titlePaths): Result
    {
        $all = $folders === [] ? Result::successWithArray([], '', LogLevel::Debug) : $this->records->all();
        $ofTitles = $all->isFailure() ? $all : $this->records->ofTitlesAt($titlePaths);
        if ($ofTitles->isFailure()) {
            return $ofTitles;
        }
        $found = [];
        foreach ($all->getValue() as $record) {
            if ($folders === null || array_any($folders, static fn(string $folder): bool => PathNormalizer::isAncestorOrEqualOnDisk(PathNormalizer::normalize($folder), $record->folder))) {
                $found[$record->folder] = $record;
            }
        }
        foreach ($ofTitles->getValue() as $record) {
            $found[$record->folder] = $record;
        }

        return Result::successWithArray(array_values(array_filter($found, $this->isLeft(...))), '', LogLevel::Debug);
    }

    /**
     * Whether the folder holds the file as the app wrote it, and no video. One the library still has
     * there counts, because its disk may be away and leave an empty folder.
     */
    public function isLeft(PlexmatchRecord $record): bool
    {
        $owner = $this->disk->owner($record->folder, $record);
        if ($owner->isFailure() || $owner->getValue() !== PlexmatchOwner::App || $this->disk->holdsVideo($record->folder)) {
            return false;
        }
        $known = $this->series->holdsVideo($record->folder);

        return $known->isSuccess() && !$known->getValue();
    }
}

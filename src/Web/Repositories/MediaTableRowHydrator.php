<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Web\Models\MediaTableRow;
use App\Web\Services\MediaDiskCheck;

/**
 * Turns raw media-table SQL rows into hydrated {@see MediaTableRow} models.
 *
 * A row is hydrated as present and unchanged, and nothing here touches the disk, so a block of
 * rows never waits on a share. Check Files on Disk asks about the rows in view once scrolling
 * rests, through {@see MediaDiskCheck}, and the grid marks them then.
 */
class MediaTableRowHydrator
{
    /**
     * Convert raw SQL result rows into hydrated MediaTableRow models.
     *
     * @param iterable<array<string, mixed>> $resultRows
     * @return list<MediaTableRow>
     */
    public function hydrateRows(iterable $resultRows): array
    {
        $rows = [];
        foreach ($resultRows as $row) {
            $rows[] = MediaTableRow::fromRow($row);
        }

        return $rows;
    }

    /**
     * Hydrate a single raw row into a MediaTableRow.
     *
     * @param array<string, mixed> $row
     */
    public function hydrateOne(array $row): MediaTableRow
    {
        return MediaTableRow::fromRow($row);
    }
}

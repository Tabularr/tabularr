<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/**
 * The date a folder history chart files each file under.
 */
enum FolderGrowthBasis: string
{
    /** A file arrives at its modification time, and a replaced version leaves when its successor arrives. */
    case FileDate = 'file';

    /** A file arrives and leaves at the scans that recorded it. */
    case DateFound = 'found';

    /** Reads a request's basis, where anything unrecognized is the file date. */
    public static function fromQuery(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::FileDate;
    }
}

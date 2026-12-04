<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The folders where a share belongs and nothing is mounted now, judged as a library scan judges
 * them, so a request reads a file under one as not answering rather than as gone.
 *
 * A Linux share that unmounts leaves its mount point as an empty folder that opens, so the disk
 * alone says every file under it is missing. The library domain answers this from `/etc/fstab`,
 * the mount record and the automounts.
 */
interface AwayShares
{
    /**
     * The folders where a share is away that are one of `$paths` or hold one.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function holding(array $paths): array;
}

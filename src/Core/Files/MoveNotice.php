<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Told of each file and folder {@see FileTransfer} is about to take away or to put down, before the
 * disk changes. The open run writes the folders down there, so a library scan leaves them until the
 * run is done with them. It is asked here rather than in each task, because every move of Tabularr
 * passes through these few calls, and a move that was refused before them touches nothing.
 */
interface MoveNotice
{
    /** A file or a link goes from `$source`, or stays there where it is null, to `$destination`. */
    public function beforeFileMove(?string $source, string $destination): void;

    /** A folder goes, with everything in it, from `$source` to `$destination`. */
    public function beforeFolderMove(string $source, string $destination): void;
}

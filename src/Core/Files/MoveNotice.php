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
    /**
     * A file or a link goes from `$source`, or stays there where it is null, to `$destination`.
     * `$byMediaManager` says Sonarr or Radarr makes the move because a run asked for it.
     */
    public function beforeFileMove(?string $source, string $destination, bool $byMediaManager = false): void;

    /**
     * A folder goes, with everything in it, from `$source` to `$destination`. `$byMediaManager`
     * says Sonarr or Radarr makes the move because a run asked for it.
     */
    public function beforeFolderMove(string $source, string $destination, bool $byMediaManager = false): void;

    /**
     * The files of a batch are about to go, each from its path to the one it gets, and the run writes
     * them down together, on the disk, before the first of them moves. {@see beforeFileMove()} is still
     * told of each one as it moves.
     *
     * @param list<array{string, string}> $moves
     */
    public function beforeFileMovesAhead(array $moves): void;
}

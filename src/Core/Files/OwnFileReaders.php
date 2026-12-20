<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Tabularr's own programs that read a file for a page, such as the conversion a player plays and the
 * FFmpeg that reads a waveform. Windows refuses to move, rename, or delete a file while a program
 * reads it, so {@see FileTransfer} asks here for the file just before it takes one away, whichever
 * task moves it. Every other system moves a file that is being read, so nothing is ended there.
 */
interface OwnFileReaders
{
    /**
     * Ends what Tabularr reads this file for, or every file inside this folder, and returns once the
     * programs let go of it. A program of another app keeps its hold, and the move that follows then
     * fails with what Windows says.
     */
    public function letGoOf(string $path): void;
}

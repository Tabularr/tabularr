<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\CountFormatter;

/**
 * What {@see EndedOutputTemps} removed for an ended process: the output files, and the folders of
 * the pictures Tesseract reads, each a folder that held many pictures, so a log line names each by
 * what it is rather than count a folder as a file.
 */
final readonly class RemovedOutputs
{
    public function __construct(
        public int $files = 0,
        public int $pictureFolders = 0,
    ) {}

    /** How many things were removed, files and folders together. */
    public function count(): int
    {
        return $this->files + $this->pictureFolders;
    }

    /** "1 output file and 1 folder of pictures", naming only what was removed. */
    public function phrase(): string
    {
        $parts = [];
        if ($this->files > 0) {
            $parts[] = CountFormatter::withNoun($this->files, 'output file', 'output files');
        }
        if ($this->pictureFolders > 0) {
            $parts[] = CountFormatter::withNoun($this->pictureFolders, 'folder of pictures', 'folders of pictures');
        }

        return implode(' and ', $parts);
    }
}

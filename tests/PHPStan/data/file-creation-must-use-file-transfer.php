<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

/**
 * The flagged side: a subtitle writer that creates files and folders beside a library file
 * with the raw functions, so each one lands at the service umask.
 */
class FakeSidecarWriter
{
    public function writeSidecar(string $path, string $text): void
    {
        file_put_contents($path, $text); // flagged
    }

    public function makeFolder(string $folder): void
    {
        \mkdir($folder, 0775, true); // flagged
    }

    public function stamp(string $path): void
    {
        @touch($path); // flagged
    }

    /** A mode that writes creates the file when it is missing. */
    public function openForWriting(string $path): void
    {
        $handle = fopen($path, 'wb'); // flagged
        $append = fopen($path, 'a'); // flagged
        $create = fopen($path, 'c+'); // flagged
    }

    /** A mode that is not a literal could be any of them. */
    public function openWithAModeFromSomewhere(string $path, string $mode): void
    {
        $handle = fopen($path, $mode); // flagged
    }

    public function scratch(string $directory): void
    {
        tempnam($directory, 'sub'); // flagged
        symlink($directory . '/a', $directory . '/b'); // flagged
        link($directory . '/a', $directory . '/c'); // flagged
    }

    public function splFile(string $path): void
    {
        new \SplFileObject($path, 'w'); // flagged
    }
}

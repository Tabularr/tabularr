<?php

declare(strict_types=1);

namespace Tests\Support\ImageCache {
    /** Controls artwork writes in an isolated test process. */
    final class ArtworkWriteFaults
    {
        public static bool $fullDisk = false;
        public static ?int $partialBytes = null;
        public static bool $failRename = false;
        public static ?\Closure $duringWrite = null;
        public static ?\Closure $beforeWrite = null;
        /** @var list<int> */
        public static array $flags = [];
    }
}

namespace App\ImageCache {
    use Tests\Support\ImageCache\ArtworkWriteFaults;

    /** Records write locks and injects a disk failure or another writer. */
    function file_put_contents(string $filename, string $data, int $flags = 0): int|false
    {
        ArtworkWriteFaults::$flags[] = $flags;
        if (ArtworkWriteFaults::$fullDisk) {
            return false;
        }
        $callback = ArtworkWriteFaults::$beforeWrite;
        ArtworkWriteFaults::$beforeWrite = null;
        if ($callback !== null) {
            $callback();
        }
        if (ArtworkWriteFaults::$partialBytes !== null) {
            return \file_put_contents($filename, substr($data, 0, ArtworkWriteFaults::$partialBytes), $flags);
        }
        $duringWrite = ArtworkWriteFaults::$duringWrite;
        ArtworkWriteFaults::$duringWrite = null;
        if ($duringWrite !== null) {
            \file_put_contents($filename, substr($data, 0, intdiv(strlen($data), 2)), $flags);
            $duringWrite();
        }
        return \file_put_contents($filename, $data, $flags);
    }

    /** Injects an installation failure in an isolated test process. */
    function rename(string $from, string $to): bool
    {
        return !ArtworkWriteFaults::$failRename && \rename($from, $to);
    }
}

<?php

declare(strict_types=1);

namespace App\Web\Models;

/**
 * How much disk one of the app's SQLite databases is using right now.
 *
 * `walBytes` is reported separately rather than folded into `bytes`, because the two
 * answer different questions. A VACUUM shrinks the main file. The write-ahead log is
 * transient and can be larger than the database it belongs to right after a heavy scan,
 * so a summed figure would read as a database that failed to compact.
 *
 * `reclaimableBytes` is part of `bytes` rather than on top of it. It is the freelist, the
 * space inside the file that a `VACUUM` would return to the filesystem, so it is a
 * breakdown of the size and never added to any total.
 */
final readonly class DatabaseFileUsage
{
    public function __construct(
        public string $label,
        public string $path,
        public bool   $exists,
        public int    $bytes,
        public int    $walBytes,
        /**
         * Free pages inside `bytes`, or null when the connection could not be asked.
         *
         * Null and zero are different answers. Zero is a compact database, which is what a
         * file looks like just after Optimize Databases. Null is no measurement, because
         * the file is absent or its schema is not attached to the connection that was
         * asked, and the page says nothing rather than claiming a compact file.
         */
        public ?int   $reclaimableBytes = null,
    ) {}

    /**
     * Measures one database file on disk. A missing file is not an error, because a
     * freshly configured install has no runtime.db until the first task runs.
     *
     * `$reclaimableBytes` comes from the caller, because it is read from an open
     * connection rather than from the filesystem. {@see \App\Core\Database\SqliteFreeSpace}
     * produces it.
     */
    public static function measure(string $label, string $path, ?int $reclaimableBytes = null): self
    {
        if (!is_file($path)) {
            return new self($label, $path, false, 0, 0);
        }

        return new self(
            label           : $label,
            path            : $path,
            exists          : true,
            bytes           : (int) filesize($path),
            // -shm is a fixed-size coordination map rather than stored data, so only
            // the WAL is worth reporting.
            walBytes        : is_file($path . '-wal') ? (int) filesize($path . '-wal') : 0,
            reclaimableBytes: $reclaimableBytes,
        );
    }

    public function totalBytes(): int
    {
        return $this->bytes + $this->walBytes;
    }
}

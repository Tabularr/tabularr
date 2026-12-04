<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/** Why a new database could not be built, in SQLite's words. The file is still empty. */
final readonly class FreshBuildFailure
{
    private const int SQLITE_IOERR = 10;
    private const int SQLITE_FULL = 13;

    /** A disk with less free space than this is full for a build, which needs about 4 MB. */
    private const int FULL_BELOW_BYTES = 1024 * 1024;

    public function __construct(
        public int    $code,
        public string $message,
    ) {}

    /**
     * Whether the disk that holds `$directory` is full. SQLite reports a failed write of its
     * shared memory there as an I/O error, so the free space decides that one.
     */
    public function isFullDisk(string $directory): bool
    {
        // An extended result code carries its primary code in the low byte.
        $code = $this->code & 0xFF;
        if ($code !== self::SQLITE_IOERR) {
            return $code === self::SQLITE_FULL;
        }
        $free = @disk_free_space($directory);

        return $free !== false && $free < self::FULL_BELOW_BYTES;
    }
}

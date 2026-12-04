<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The POSIX mode, owner and group of one file or folder, as `stat()` reported them.
 *
 * `$mode` holds the permission bits and the setuid, setgid and sticky bits, and never the
 * file type.
 */
final readonly class PermissionState
{
    public function __construct(
        public int $mode,
        public int $uid,
        public int $gid,
    ) {}

    public static function octal(int $mode): string
    {
        return sprintf('%04o', $mode & 07777);
    }
}

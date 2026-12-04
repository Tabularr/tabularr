<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

/** One backup file in the backup directory, as the recovery page and script list it. */
final readonly class BackupFile
{
    public function __construct(
        public string $name,
        public string $path,
        public int    $bytes,
        /** The file's modification time as a Unix timestamp. */
        public int    $modifiedAt,
    ) {}
}

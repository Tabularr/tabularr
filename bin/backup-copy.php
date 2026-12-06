<?php

declare(strict_types=1);

/**
 * Copies the database for Back Up Database, so the run can say how far the copy is while it runs.
 *
 *     php bin/backup-copy.php <database> <copy>
 *
 * The parent, {@see \App\Backup\BackupCopy}, made the copy's file empty and reads its size while
 * this child writes it with `VACUUM INTO`. The child writes `ready` before it opens the database,
 * and the reason on stderr when the copy fails.
 *
 * It loads only the autoloader, because the copy needs nothing the app's boot sets up.
 *
 * Exit codes: 0 = copied, 1 = the copy failed, 2 = the arguments were missing.
 */

use App\Backup\BackupCopy;

require_once __DIR__ . '/../vendor/autoload.php';

if (!isset($argv[1], $argv[2]) || $argv[1] === '' || $argv[2] === '') {
    exit(2);
}

fwrite(STDOUT, "ready\n");
fflush(STDOUT);
$copied = BackupCopy::vacuumInto($argv[1], $argv[2]);
if ($copied->isFailure()) {
    fwrite(STDERR, $copied->getMessage());
    exit(1);
}
exit(0);

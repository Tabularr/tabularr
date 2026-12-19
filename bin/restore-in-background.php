<?php

declare(strict_types=1);

use App\Backup\Recovery\BackgroundRestore;
use App\Backup\Recovery\BackgroundRestoreKind;
use App\Backup\Recovery\DatabaseRecovery;
use App\Backup\Recovery\NewerDataRestore;
use App\Config\AppDataRoot;
use App\Core\Logging\BootError;
use App\Core\Models\Result;
use App\Kernel\Bootstrap;
use App\Web\Services\BackgroundRestoreRun;

/**
 * Restores a backup that a gate page confirmed, in a process of its own, so the page shows the
 * restore's progress and closing the page does not stop it.
 *
 * {@see \App\Backup\Recovery\BackgroundRestoreLauncher} starts it with the kind of restore and
 * the backup's file name, after the page claimed the restore in {@see BackgroundRestore}. It
 * holds the record's lock for its whole run, so the page knows it runs, and a second process
 * started for the same claim ends at once. A restore for data from a newer version boots no
 * database, as the page that offers it does, and a restore for a database that does not open
 * boots to a look at the files, as bin/restore-backup.php does. The record is removed once the
 * backup is in place, and keeps the reason when the restore fails.
 */

const RESTORE_IN_BACKGROUND_USAGE = "Usage: restore-in-background.php --kind=offer|recovery --backup=<file name>\n";

// The parser in Bootstrap refuses options it does not know, so this script's own options leave
// both copies of argv before it boots.
/** @var list<string> $restoreArgv */
$restoreArgv = isset($GLOBALS['argv']) && is_array($GLOBALS['argv']) ? array_values(array_filter($GLOBALS['argv'], 'is_string')) : [];
$kindValue = '';
$backupName = '';
foreach (array_slice($restoreArgv, 1) as $arg) {
    if (str_starts_with($arg, '--kind=')) {
        $kindValue = substr($arg, strlen('--kind='));
    } elseif (str_starts_with($arg, '--backup=')) {
        $backupName = substr($arg, strlen('--backup='));
    }
}
$GLOBALS['argv'] = array_slice($restoreArgv, 0, 1);
$GLOBALS['argc'] = 1;
$_SERVER['argv'] = $GLOBALS['argv'];
$_SERVER['argc'] = 1;

require_once __DIR__ . '/_cli_bootstrap.php';

$kind = BackgroundRestoreKind::tryFrom($kindValue);
if ($kind === null || trim($backupName) === '') {
    fwrite(STDERR, RESTORE_IN_BACKGROUND_USAGE);
    exit(2);
}

$progress = BackgroundRestore::in(AppDataRoot::runtimeDir());
$held = $progress->holdForRun();
if ($held === null) {
    BootError::log('Another restore holds the lock of the restore in the background; exiting.', 'restore-in-background', 'INFO');
    exit(0);
}

$options = ['write-log-file' => true, 'formatting' => false];
$container = $kind === BackgroundRestoreKind::Offer
    ? (new Bootstrap())->restoreOfferContainer($options)
    : cli_boot($options, true)[1];

/** @var BackgroundRestoreRun $run */
$run = $container->get(BackgroundRestoreRun::class);
if ($kind === BackgroundRestoreKind::Offer) {
    /** @var NewerDataRestore $restore */
    $restore = $container->get(NewerDataRestore::class);
    $restored = $run->run($kind, static fn(Closure $onStep): Result => $restore->restore($backupName, $onStep));
} else {
    /** @var DatabaseRecovery $recovery */
    $recovery = $container->get(DatabaseRecovery::class);
    $restored = $run->run($kind, static fn(Closure $onStep): Result => $recovery->restore($backupName, $onStep));
}
// The next request finds a database it opens and brings it up to date behind the Updating the
// Database page, which the progress page reloads into.
exit($restored ? 0 : 1);

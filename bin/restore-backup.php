<?php

declare(strict_types=1);

use App\Auth\RecoveryAccount;
use App\Backup\Recovery\DatabaseRecovery;
use App\Core\Database\DatabaseFileState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqliteFileSwap;
use App\Core\Process\DataRootAccount;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ResultHandler;
use App\Web\Security\AuthPolicyFactory;

/**
 * Restores a backup or starts a new database when the app stopped at a database it cannot use.
 *
 * It is the command-line twin of the recovery page, for a server nobody can reach in a
 * browser. It changes nothing while the database opens, because Settings → Backups is the
 * restore path then. Nor does `--list`, or a choice that is refused, change a database file.
 * The file a choice replaces is set aside under a dated name, never deleted.
 * docs/DATABASE_RESTORE.md "Recovery at startup" has the steps.
 */

const RESTORE_BACKUP_USAGE = <<<'TXT'
    Usage: restore-backup.php --list
           restore-backup.php --backup=<file name>
           restore-backup.php --new-database

      --list            Show the database file, what is wrong with it, and the backups.
      --backup=<name>   Put the named backup in place of the database.
      --new-database    Set the database aside and start a new, empty one.

    Run it with the same TABULARR_DATA_DIR as Tabularr, as the account that runs Tabularr or as root.

    TXT;

// The parser in Bootstrap refuses options it does not know, so this script's own options
// leave both copies of argv before it boots.
/** @var list<string> $restoreArgv */
$restoreArgv = isset($GLOBALS['argv']) && is_array($GLOBALS['argv']) ? array_values(array_filter($GLOBALS['argv'], 'is_string')) : [];
$actions = [];
$backupName = '';
$keptArgv = [];
foreach ($restoreArgv as $index => $arg) {
    if ($index === 0) {
        $keptArgv[] = $arg;
    } elseif ($arg === '--list') {
        $actions[] = 'list';
    } elseif (str_starts_with($arg, '--backup=')) {
        $actions[] = 'restore';
        $backupName = substr($arg, strlen('--backup='));
    } elseif ($arg === '--new-database') {
        $actions[] = 'new';
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, RESTORE_BACKUP_USAGE);
        exit(0);
    } else {
        $keptArgv[] = $arg;
    }
}
if (count($actions) !== 1 || ($actions[0] === 'restore' && trim($backupName) === '')) {
    fwrite(STDERR, RESTORE_BACKUP_USAGE);
    exit(2);
}
$GLOBALS['argv'] = $keptArgv;
$GLOBALS['argc'] = count($keptArgv);
$_SERVER['argv'] = $keptArgv;
$_SERVER['argc'] = count($keptArgv);

require_once __DIR__ . '/_cli_bootstrap.php';

// Root would leave a log, a lock, or a database that the app cannot write.
$exitCode = DataRootAccount::runAsOwner([__FILE__, ...array_slice($restoreArgv, 1)]);
if ($exitCode !== null) {
    exit($exitCode);
}

[$bootstrap, $container] = cli_boot(['write-log-file' => true, 'formatting' => false], true);

/** @var DatabaseRecovery $recovery */
$recovery = $container->get(DatabaseRecovery::class);
/** @var ResultHandler $resultHandler */
$resultHandler = $container->get(ResultHandler::class);
$look = $bootstrap->databaseLook() ?? throw new LogicException('The database files were not looked at.');
$unavailable = $look->unavailable;

$parked = is_file(SqliteFileSwap::pendingPath($recovery->databasePath()));
$interrupted = is_file(SqliteFileSwap::journalPath($recovery->databasePath()));

// What a start would do with the database when it would not stop at it.
$version = $look->main->schemaVersion ?? SchemaMigrator::SCHEMA_VERSION;
$opensNormally = false;
$verdict = '';
if ($look->main->state !== DatabaseFileState::Usable) {
    $verdict = $look->main->state->describe() . ($parked || $interrupted ? '.' : ', and the next start builds a new one.');
} elseif ($version > SchemaMigrator::SCHEMA_VERSION) {
    $verdict = sprintf('A newer release of Tabularr made the database. It is at schema v%d, and this release reads schemas up to v%d.', $version, SchemaMigrator::SCHEMA_VERSION);
} elseif ($version < SchemaMigrator::MIN_SUPPORTED_VERSION) {
    $verdict = sprintf('The database is too old for this release. It is at schema v%d, and the oldest schema this release updates is v%d.', $version, SchemaMigrator::MIN_SUPPORTED_VERSION);
} else {
    $opensNormally = true;
    $verdict = 'The database opens normally.';
}

if ($actions[0] === 'list') {
    fwrite(STDOUT, 'Database file: ' . $recovery->databasePath() . PHP_EOL);
    fwrite(STDOUT, ($unavailable === null ? $verdict : $unavailable->inspection->summary()) . PHP_EOL);
    if ($interrupted) {
        fwrite(STDOUT, 'A restore was interrupted while it was put in place. The next start finishes it or takes it back.' . PHP_EOL);
    } elseif ($parked) {
        fwrite(STDOUT, 'A restore waits for the next start, which puts it in place. Settings → Status can cancel it.' . PHP_EOL);
    }

    $backups = $recovery->backupFiles();
    if ($backups === []) {
        fwrite(STDOUT, 'No backups were found in ' . $recovery->backupDirectory() . '.' . PHP_EOL);
        exit(0);
    }
    $dates = new DateFormatter(DateFormatter::FORMAT_ISO, date_default_timezone_get());
    $bytes = new ByteFormatter();
    fwrite(STDOUT, 'Backups in ' . $recovery->backupDirectory() . ', newest first:' . PHP_EOL);
    foreach ($backups as $backup) {
        fwrite(STDOUT, sprintf('  %s  %s  %s', $backup->name, $dates->logLine($backup->modifiedAt), $bytes->format($backup->bytes)) . PHP_EOL);
    }
    exit(0);
}

// The recovery files of such a swap may hold the only copy of the database, and a start settles it.
if ($interrupted) {
    fwrite(STDERR, 'A restore was interrupted while it was put in place, so nothing was changed. Start Tabularr, which finishes it or takes it back, and choose again if it still stops.' . PHP_EOL);
    exit(1);
}
if ($unavailable === null) {
    fwrite(STDERR, ($opensNormally
        ? 'The database opens normally, so nothing was changed. Restore a backup from Settings → Backups in Tabularr.'
        : $verdict . ' Nothing was changed.') . PHP_EOL);
    exit(1);
}
if (!$unavailable->offersChoices) {
    fwrite(STDERR, $unavailable->message() . PHP_EOL . 'This script replaces only a database that is damaged, empty, or missing, so nothing was changed.' . PHP_EOL);
    exit(1);
}

$result = $actions[0] === 'restore' ? $recovery->restore($backupName) : $recovery->startNew();
$result->log($resultHandler, 'restore-backup');
if ($result->isFailure()) {
    fwrite(STDERR, $result->getMessage() . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, $result->getValue() . PHP_EOL . 'Open Tabularr or start it again. If Tabularr is running, it picks up the change on its next page load.' . PHP_EOL);

if ($actions[0] === 'restore') {
    // The restored backup brings its own account.
    /** @var RecoveryAccount $recoveryAccount */
    $recoveryAccount = $container->get(RecoveryAccount::class);
    $recoveryAccount->clear();
} else {
    /** @var AuthPolicyFactory $authPolicyFactory */
    $authPolicyFactory = $container->get(AuthPolicyFactory::class);
    if ($authPolicyFactory->current()->isEnabled()) {
        fwrite(STDOUT, 'Sign-in is turned on, and the new database has no account yet. Set security_authentication_method to none in config.json, restart Tabularr, then set a new password on Settings → Security. The recovery page in a browser asks for the account instead.' . PHP_EOL);
    }
}
exit(0);

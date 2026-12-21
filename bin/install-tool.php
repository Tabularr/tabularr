<?php

declare(strict_types=1);

/**
 * Downloads and installs the external media tools this app shells out to.
 *
 *   php bin/install-tool.php --all
 *   php bin/install-tool.php --package=ffmpeg --package=mkvtoolnix
 *   php bin/install-tool.php --all --data-root="C:\ProgramData\Tabularr"
 *   php bin/install-tool.php --all --skip-system-provided
 *   php bin/install-tool.php --list
 *
 * It is idempotent. A package already at the pinned version is skipped without touching
 * the network, so re-running it, which the Windows installer does on every repair and
 * upgrade, costs nothing.
 *
 * `--skip-system-provided` additionally skips a package the machine already provides
 * ({@see \App\Tools\Provisioning\SystemToolProbe}). setup.exe passes it, because its
 * checkboxes are checked by default and a box that already has all three would otherwise
 * download 68 MB and shadow them. A hand-run install without the flag installs regardless,
 * which is what a broken system copy needs.
 *
 * This is the one implementation behind all three install surfaces: the setup.exe
 * checkboxes, the in-app Install button, and a user running it by hand. The installer
 * shells out to this rather than reimplementing download, verify and extract in Inno
 * Pascal or PowerShell. Never add a second copy of that logic anywhere.
 *
 * It does not use `cli_boot()`, under the same constraint as bin/provision.php: it runs
 * during installation, before config.json necessarily exists, before the database has been
 * created and before any media mount is present. `Bootstrap::initialize()` hard-exits on a
 * missing media directory, which is correct for a task runner and fatal for install
 * tooling. There is no container, no database and no settings here. The only thing it
 * needs from the app is where the data root is.
 *
 * Unlike provision.php it may use extensions, `curl` and `hash` among them, because by the
 * time tools are installed the runtime's php.ini is in place: the Windows installer runs
 * this after post-install.ps1. It must still never require the app to be bootable.
 *
 * `frankenphp php-cli` takes a script path positionally and accepts neither `-r` nor `-f`,
 * which is why this is a file rather than a one-liner in an installer script.
 *
 * Exit codes:
 *
 *   0  every requested package is installed, or already was
 *   1  usage error
 *   2  at least one package failed
 *
 * The Windows installer treats a non-zero exit as advisory rather than fatal. A machine
 * with no internet connection during setup must still end up with a working app, and the
 * in-app button covers the rest. See PACKAGING.md "Media tools".
 */

use App\Tools\Provisioning\SystemToolProbe;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolInstallerFactory;
use App\Tools\Provisioning\ToolPackage;

require_once __DIR__ . '/../vendor/autoload.php';

/** @var list<string> $argv */
$arguments = array_slice($argv, 1);

$requested = [];
$listOnly = false;
$logPath = null;
$skipSystemProvided = false;

foreach ($arguments as $argument) {
    if ($argument === '--skip-system-provided') {
        $skipSystemProvided = true;
        continue;
    }

    if (str_starts_with($argument, '--log=')) {
        $logPath = substr($argument, strlen('--log='));
        if ($logPath === '') {
            fwrite(STDERR, "install-tool: --log= needs a path\n");
            exit(1);
        }
        continue;
    }

    if ($argument === '--all') {
        $requested = ToolPackage::cases();
        continue;
    }

    if ($argument === '--list') {
        $listOnly = true;
        continue;
    }

    if (str_starts_with($argument, '--data-root=')) {
        // Set before anything reads it. AppDataRoot resolves TABULARR_DATA_DIR, and the installer
        // knows the destination while the environment of the process it spawns may not.
        $dataRoot = substr($argument, strlen('--data-root='));
        if ($dataRoot === '') {
            fwrite(STDERR, "install-tool: --data-root= needs a path\n");
            exit(1);
        }
        putenv("TABULARR_DATA_DIR={$dataRoot}");
        $_ENV['TABULARR_DATA_DIR'] = $dataRoot;
        continue;
    }

    if (str_starts_with($argument, '--package=')) {
        $name = substr($argument, strlen('--package='));
        $package = ToolPackage::tryFrom($name);
        if ($package === null) {
            $known = implode(', ', array_map(static fn(ToolPackage $p): string => $p->value, ToolPackage::cases()));
            fwrite(STDERR, "install-tool: unknown package '{$name}' (known: {$known})\n");
            exit(1);
        }
        $requested[] = $package;
        continue;
    }

    fwrite(STDERR, "install-tool: unrecognized argument '{$argument}'\n");
    fwrite(STDERR, "usage: install-tool.php [--all | --package=<name> ...] [--data-root=<path>] [--skip-system-provided] [--list]\n");
    exit(1);
}

/**
 * Write a line to a stream and, when `--log=` was given, append it to that file too.
 *
 * The Windows installer runs this hidden, with no console attached and nothing capturing
 * its streams, and the step is non-fatal, so without a log a failed tool download would
 * leave no trace anywhere. That is the difference between "the checkbox did nothing" and
 * "the checkbox could not reach mediaarea.net".
 *
 * Failure to open the log is ignored. This is diagnostics for an optional step, and
 * refusing to install a tool because its logging destination was unwritable would be the
 * tail wagging the dog.
 */
$emit = static function (string $line, bool $toStderr = false) use ($logPath): void {
    fwrite($toStderr ? STDERR : STDOUT, $line);

    if ($logPath !== null) {
        @file_put_contents($logPath, $line, FILE_APPEND | LOCK_EX);
    }
};

$catalog = new ToolDownloadCatalog();
$installer = ToolInstallerFactory::default($logPath);
$systemProbe = SystemToolProbe::default();

if ($listOnly) {
    foreach (ToolPackage::cases() as $package) {
        // A package the system's own packages provide, as Tesseract everywhere and the three media
        // tools outside Windows, has no download here to list.
        $download = $catalog->downloadOnThisHost($package);
        if ($download === null) {
            continue;
        }
        $installed = $installer->installedVersion($package);
        $emit(sprintf(
            "%-12s pinned %-8s installed %-10s %s\n",
            $package->value,
            $download->version,
            $installed ?? '-',
            $installed === $download->version ? 'up to date' : ($installed === null ? 'not installed' : 'update available'),
        ));
    }
    exit(0);
}

if ($requested === []) {
    $emit("install-tool: nothing to do — pass --all or --package=<name>\n", true);
    $emit("usage: install-tool.php [--all | --package=<name> ...] [--data-root=<path>] [--skip-system-provided] [--list]\n", true);
    exit(1);
}

// Deduplicate while keeping the order the user asked for: `--all --package=ffmpeg` should
// not download FFmpeg twice, and it is the kind of thing an installer script generates.
$unique = [];
foreach ($requested as $package) {
    $unique[$package->value] = $package;
}

$failed = 0;

foreach ($unique as $package) {
    // The catalog's FFmpeg, MediaInfo, and MKVToolNix are Windows builds, so a machine that is not
    // offered a package installs it with its own packages, as every machine installs Tesseract.
    $download = $catalog->downloadOnThisHost($package);
    if ($download === null) {
        $emit("install-tool: Tabularr downloads no {$package->label()}; install it with this system's own packages\n", true);
        continue;
    }

    // Asked BEFORE isCurrent(), because the two answers are about different copies:
    // isCurrent() is about a managed install this app performed, this is about the
    // machine's own. Skipping here is what stops setup.exe's default-checked checkboxes
    // downloading 68 MB over three tools the user already has - and then shadowing them,
    // since discovery prefers a managed copy over anything on PATH.
    //
    // Only when the caller asks. A hand-run `--package=ffmpeg` is an explicit "install
    // yours, mine is broken", and refusing it without a word would leave no way to say
    // that. post-install.ps1 passes the flag, and the in-app per-row button does not.
    if ($skipSystemProvided && $systemProbe->providesEntirePackage($package)) {
        $emit("install-tool: {$package->label()} is already provided by this system - skipped.\n");
        continue;
    }

    if ($installer->isCurrent($download)) {
        $emit("install-tool: {$package->label()} {$download->version} is already installed.\n");
        continue;
    }

    $emit(sprintf(
        "install-tool: installing %s %s (%.1f MB)...\n",
        $package->label(),
        $download->version,
        $download->totalBytes() / 1_048_576,
    ));

    // Progress on one rewritten line when a terminal is attached; a plain line per decade
    // of percent otherwise, because the installer captures this into install.log and a
    // carriage-return redraw there produces one unreadable mega-line.
    $interactive = stream_isatty(STDOUT);
    $lastReported = -1;

    $result = $installer->install(
        $download,
        static function (int $received, int $expected) use (&$lastReported, $interactive, $emit): void {
            if ($expected <= 0) {
                return;
            }

            $percent = (int) floor($received / $expected * 100);
            if ($interactive) {
                if ($percent !== $lastReported) {
                    $lastReported = $percent;
                    $emit(sprintf("\r  %3d%%", $percent));
                }

                return;
            }

            $decade = intdiv($percent, 10) * 10;
            if ($decade > $lastReported) {
                $lastReported = $decade;
                $emit("  {$decade}%\n");
            }
        },
    );

    if ($interactive && $lastReported >= 0) {
        $emit("\r      \r");
    }

    if ($result->isFailure()) {
        $emit("install-tool: {$result->getMessage()}\n", true);
        ++$failed;
        continue;
    }

    $emit("install-tool: {$result->getMessage()}\n");
}

exit($failed === 0 ? 0 : 2);

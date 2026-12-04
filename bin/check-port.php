<?php

declare(strict_types=1);

/**
 * Reports whether the port this app serves on is already taken, before anything tries to bind.
 *
 *   php bin/check-port.php                          # check server.port
 *   php bin/check-port.php --web-port=8811          # check an explicit web port instead
 *   php bin/check-port.php --wait-seconds=10        # let a port that is being released free up
 *   php bin/check-port.php --no-log                 # print the report and write no log file
 *
 * Exit codes: 0 = clear, 2 = undeterminable, which is reported and not fatal, 3 = a port is
 * held, 1 = bad arguments. A held port outranks an undeterminable one.
 *
 * A bind clash is one of the least legible failures this deployment has. On Windows
 * `frankenphp` exits 1 with `listen tcp :7676: Only one usage of each socket address
 * (protocol/network address/port) is normally permitted`, `run-app.ps1` reports "server
 * exited on its own (status 1)", WinSW restarts it on failure, it dies the same way, and
 * the service lands on Stopped with the one useful line buried in `tabularr.err.log`.
 * Every component behaves correctly and the user is told nothing. The same clash during
 * installation registers a service that will not stay up.
 *
 * It is a separate script and boot-free under the same constraints as `bin/provision.php`,
 * and for the same reason: it runs while the box is being set up or started, before the
 * database exists and before there is a container. `Bootstrap::initialize()` hard-exits on
 * a missing media directory, which is right for a task runner and wrong for start-up
 * tooling.
 *
 * It must also stay extension-free, with no sqlite3, mbstring or intl. The Windows
 * installer runs it through `frankenphp php-cli` on a bare bundle before any php.ini
 * exists, so an extension call anywhere in its dependency chain would make a fresh install
 * fail here with nothing pointing at the cause. `json_*`, `preg_*` and `proc_open` are
 * core. FFI is asked for only once `extension_loaded()` says it is there, so a bare bundle
 * reads `netstat` instead. `frankenphp php-cli` also takes a script path positionally and
 * accepts neither `-r` nor `-f`.
 *
 * The output goes to two places. The block is printed to stdout, which is what
 * `Start-Transcript` in `post-install.ps1` and WinSW's `.out.log` capture and what the
 * PowerShell callers read back, and it is recorded through
 * {@see \App\Core\Logging\BootError}, which puts it in `app.log`, in `<script>.log` and in
 * front of the user in the app's own Logs viewer. A raw console transcript therefore shows
 * the block twice, because BootError also writes to stderr. A duplicated diagnostic costs
 * a few lines and a missing one costs a support round-trip. `error_log()` is not an
 * option: it is banned here, and under FrankenPHP it lands in the service's stderr, which
 * a unit with `StandardError=null` discards.
 *
 * `--no-log` keeps the stdout half alone. The Linux packages run this as root, because only
 * root can name the process holding a port another account opened, and the log folder
 * belongs to the service account. A root append there would follow any link the account
 * planted, and `log_dir` in config.json, which the account can edit, could aim it anywhere.
 */

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\PortConflictReport;
use App\Core\Diagnostics\PortListenerTableFactory;
use App\Core\Diagnostics\PortRole;
use App\Core\Logging\BootError;
use App\Core\Utils\PathNormalizer;

require_once __DIR__ . '/../vendor/autoload.php';

const CHECK_PORT_EXIT_CLEAR = 0;
const CHECK_PORT_EXIT_BAD_ARGUMENTS = 1;
const CHECK_PORT_EXIT_UNDETERMINED = 2;
const CHECK_PORT_EXIT_CONFLICT = 3;

/** The per-process log name BootError writes beside app.log. */
$logScript = 'check-port';

/**
 * Read one `--name=value` (or `--name value`) integer option out of argv.
 *
 * A named function rather than a closure. PHPStan does not read a `@param` docblock
 * attached to a closure assignment, so the argument stays `mixed` and every string
 * function inside it is an error. `cli_boot()` in bin/_cli_bootstrap.php is a function for
 * the same reason.
 *
 * @param list<string> $arguments
 * @return int|null the value, null when absent, or -1 when present but not a number
 */
function check_port_int_option(array $arguments, string $name): ?int
{
    $count = count($arguments);
    for ($i = 0; $i < $count; $i++) {
        $argument = $arguments[$i];
        if (str_starts_with($argument, "--{$name}=")) {
            $raw = substr($argument, strlen($name) + 3);
            return ctype_digit($raw) ? (int) $raw : -1;
        }
        if ($argument === "--{$name}") {
            $raw = $arguments[$i + 1] ?? '';
            return ctype_digit($raw) ? (int) $raw : -1;
        }
    }

    return null;
}

// $GLOBALS rather than $argv, and filtered rather than annotated. $argv exists only when
// register_argc_argv is on, and narrowing by hand is what makes this a genuine
// list<string> instead of an @var claim the analyzer has to take on trust. Same shape as
// bin/_cli_bootstrap.php.
$rawArgv = $GLOBALS['argv'] ?? [];
$arguments = [];
foreach (is_array($rawArgv) ? array_slice($rawArgv, 1) : [] as $value) {
    if (is_string($value)) {
        $arguments[] = $value;
    }
}

$webPort = check_port_int_option($arguments, 'web-port');
$waitSeconds = check_port_int_option($arguments, 'wait-seconds') ?? 0;
$writesLogs = !in_array('--no-log', $arguments, true);

foreach (['web-port' => $webPort, 'wait-seconds' => $waitSeconds] as $name => $value) {
    if ($value === -1) {
        fwrite(STDERR, "check-port: --{$name} needs a whole number.\n");
        exit(CHECK_PORT_EXIT_BAD_ARGUMENTS);
    }
}

// AppDataRoot joins with '/', so the raw value comes out half and half on Windows, as
// `C:\ProgramData\Tabularr/config.json`. It is shown with that system's own separator, because a
// user pastes it into Notepad or Explorer. Nothing here is stored or compared.
$configPath = PathNormalizer::forDisplay(PathNormalizer::normalize(AppDataRoot::configJsonPath()));

// Read config.json without seeding it. A missing document uses the registry defaults.
$raw = @file_get_contents($configPath);
if (is_string($raw) && str_starts_with($raw, "\xEF\xBB\xBF")) {
    $raw = substr($raw, 3);
}
$document = is_string($raw) ? json_decode($raw, true) : null;
$global = is_array($document) ? ($document['global_config'] ?? null) : null;

if ($webPort === null) {
    $webPort = SettingsRegistry::defaultInt('server.port');
    $configured = is_array($global) ? ($global['server.port'] ?? null) : null;
    if (is_int($configured) || (is_string($configured) && ctype_digit($configured))) {
        $webPort = (int) $configured;
    }
}

/** @var array<int, PortRole> $portsToCheck */
$portsToCheck = [$webPort => PortRole::WebServer];

$table = (new PortListenerTableFactory())->forPortCheck();
$report = new PortConflictReport();
// One deadline for the whole run rather than one per port. --wait-seconds is a budget for
// giving a stop that just happened time to finish, and that stop releases every port at
// once. Per-port waits would multiply an installer's worst case by the number of ports
// checked.
$deadline = time() + max(0, $waitSeconds);
$conflicted = false;
$undetermined = false;

foreach ($portsToCheck as $port => $role) {
    while (true) {
        $listeners = $table->listenersOn($port);
        if ($listeners->isFailure()) {
            // A table read while it changes can come back unreadable and read fine a moment
            // later, so the wait budget is spent on it as on a port being released.
            if (time() < $deadline) {
                sleep(1);
                continue;
            }

            // Not fatal and not silent: "I could not ask the host" must never be
            // rendered as "the port is free". See PortConflictReport::unknownLines().
            $undetermined = true;
            if ($writesLogs) {
                BootError::logBlock($report->unknownLines($port, $listeners->getMessage()), $logScript, 'WARNING');
            }
            fwrite(STDOUT, implode("\n", $report->unknownLines($port, $listeners->getMessage())) . "\n");
            break;
        }

        $holders = $listeners->getValue();
        if ($holders === []) {
            break;
        }

        // A port can be handed over, by an upgrade that just stopped the old service or
        // a supervisor that just swept its own orphan, and is free a moment later.
        // Failing an install over that would be worse than the clash this script reports.
        if (time() < $deadline) {
            sleep(1);
            continue;
        }

        // The folder this script runs from is the program folder, so a holder from it is this Tabularr's own copy.
        $lines = $report->lines($port, $role, $holders, $configPath, dirname(__DIR__));
        if ($writesLogs) {
            BootError::logBlock($lines, $logScript, 'ERROR');
        }
        fwrite(STDOUT, implode("\n", $lines) . "\n");
        $conflicted = true;
        break;
    }
}

exit($conflicted ? CHECK_PORT_EXIT_CONFLICT : ($undetermined ? CHECK_PORT_EXIT_UNDETERMINED : CHECK_PORT_EXIT_CLEAR));

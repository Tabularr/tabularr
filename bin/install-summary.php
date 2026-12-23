<?php

declare(strict_types=1);

/**
 * The closing report of an install: where this installation put things, and whether the
 * app is answering.
 *
 *   frankenphp php-cli bin/install-summary.php
 *   frankenphp php-cli bin/install-summary.php --wait-seconds=20
 *   frankenphp php-cli bin/install-summary.php --service=tabularr
 *   frankenphp php-cli bin/install-summary.php --service=tabularr --startup-issue=/run/tabularr/startup-issue.txt
 *   frankenphp php-cli bin/install-summary.php --service=tabularr --state=failed
 *
 * `--state` is what the package's script knows about the service: `running`, the default,
 * asks whether it answers, and every other state of INSTALL_SUMMARY_STATES asks nothing.
 * `--startup-issue` names the file where run-app.sh says that it waits for a held port.
 *
 * Exit codes: 0 = answering, or a state that asks nothing, 4 = nothing answered before the
 * deadline, and nothing else. This is the closing message, and an installer that failed on
 * its own summary would be worse than one with no summary. The callers ignore the status
 * and print what this says.
 *
 * Only this app's own answer counts. Another program can hold the port and answer HTTP, so
 * the probe reads `/api/health` and looks for the name HealthResponse gives.
 *
 * The claim code of an install nobody has claimed is printed here, because what provisioning
 * prints is 45 to 116 lines above this in a package manager's output, and no store shows it.
 * {@see ClaimCodeCommand} gives the command that prints it again, as it gives the claim page's.
 *
 * It asks rather than asserts. An installer whose only evidence is that `systemctl start`
 * returned can announce an app that died eight seconds ago on a PHP fatal, and "should be
 * answering" is the wrong verb for the closing sentence of an install. Both platforms now
 * make the same claim on the same evidence.
 *
 * The port is read rather than assumed, for the same reason. `server.port` is editable,
 * and a summary naming 7676 on a box serving 8080 is a wrong answer delivered with
 * confidence.
 *
 * The paths are here because the database directory is the value that goes wrong without
 * saying so. A blank `db_dir` and a data root that was just created for the first time
 * both produce an app that renders every page perfectly and lists nothing. Printing the
 * directory this installation resolved, once, at the moment it was created, is what lets
 * an operator tell "no media indexed yet" from "reading the wrong database" without
 * knowing the app has that failure mode. See docs/DATA_DIRECTORY.md.
 *
 * It is boot-free and extension-free, like bin/provision.php and bin/check-port.php. There
 * is no `cli_boot()`, because this runs while the box is being set up, before the database
 * exists and before there is a container, and `Bootstrap::initialize()` hard-exits on a
 * missing media directory, which is right for a task runner and wrong for install tooling.
 *
 * It must also stay extension-free, with no sqlite3, mbstring, intl, sockets or curl. The
 * runtime bundle ships no compiled-in extensions and the installer runs this through
 * `frankenphp php-cli` before any php.ini exists, so one extension call anywhere in the
 * chain would end a fresh install with an undefined-function fatal in place of its report.
 * That rules out cURL for the probe, which is why the HTTP/1.0 request below is
 * hand-written, and it is why AF_INET is spelled as the literal 2: the constant comes from
 * ext-sockets while `net_get_interfaces()` is core.
 *
 * A running firewall can turn other computers away from the LAN address the report prints.
 * When firewalld or ufw does not allow the port, as {@see HostFirewall} reads it, the report
 * says other computers cannot reach the app yet and prints the commands that open the
 * configured port. When a ufw rule turns away the network an address is for, it names that
 * rule and prints no command, because only overriding the rule would open the port. The
 * package never opens it, because exposing the app to the network is the user's choice. The
 * check adds at most `HostFirewall::BUDGET_SECONDS` plus one second,
 * runs only when the report prints an address for another machine, and prints nothing when
 * it fails.
 *
 * The journal lines carry `sudo`. Without it `journalctl -u` prints `-- No entries --` for a
 * user outside `wheel`, `adm` and `systemd-journal`, which is every user on openSUSE.
 *
 * `frankenphp php-cli` takes a script path positionally and accepts neither `-r` nor `-f`.
 */

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Deployment\ClaimCodeCommand;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\InstallReportLayout;
use App\Config\Deployment\InstallReportNotes;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\HostFirewall;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Web\Services\HealthResponse;

require_once __DIR__ . '/../vendor/autoload.php';

const INSTALL_SUMMARY_EXIT_ANSWERING = 0;
const INSTALL_SUMMARY_EXIT_SILENT = 4;

/** How long to keep asking before reporting silence, when the caller does not say. */
const INSTALL_SUMMARY_DEFAULT_WAIT = 20;

/** Width of the rules that frame the report, and where a sentence wraps, which InstallReportLayout explains. */
const INSTALL_SUMMARY_RULE_WIDTH = InstallReportLayout::WIDTH;

/**
 * The most characters a row with its note in parentheses may take for the notes to line up in one
 * column: the rule's width after the report's own two-space indent, where its sentences end too.
 */
const INSTALL_SUMMARY_NOTE_LIMIT = INSTALL_SUMMARY_RULE_WIDTH + 2;

/** Column the values line up in, one clear of the longest label, "Print it again". */
const INSTALL_SUMMARY_LABEL_WIDTH = 15;

/** What run-app.sh writes into its startup issue while another program holds the port. */
const INSTALL_SUMMARY_WAITING = 'Tabularr Server is waiting, and starts by itself once the port is free.';

/** What a package's script can say about the service with `--state`. */
const INSTALL_SUMMARY_STATES = ['running', 'failed', 'turned-off', 'stopped', 'not-allowed', 'not-restarted', 'restart-failed', 'no-systemd', 'not-set-up', 'new'];

/**
 * Read one `--name=value` (or `--name value`) option out of argv.
 *
 * A named function rather than a closure, here and below, for the reason
 * `bin/check-port.php` gives: PHPStan does not read a `@param` docblock attached to a
 * closure assignment, so the argument stays `mixed` and every string call inside it is
 * an error.
 *
 * @param list<string> $arguments
 */
function install_summary_option(array $arguments, string $name): ?string
{
    $count = count($arguments);
    for ($i = 0; $i < $count; $i++) {
        $argument = $arguments[$i];
        if (str_starts_with($argument, "--{$name}=")) {
            return substr($argument, strlen($name) + 3);
        }
        if ($argument === "--{$name}") {
            return $arguments[$i + 1] ?? '';
        }
    }

    return null;
}

/**
 * What this app says of itself on this port right now, or null when it does not answer.
 *
 * The health answer names the app, which a bare TCP connect or any other program's HTTP
 * answer does not, and its `status` is returned, which is "running" while the server updates
 * its database. Any status counts as an answer, because a server that waits for a person
 * answers 503 and the address is still the one to open.
 */
function install_summary_http_ping(int $port): ?string
{
    $errno = 0;
    $error = '';
    $stream = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 2.0);
    if (!is_resource($stream)) {
        return null;
    }

    stream_set_timeout($stream, 3);
    @fwrite(
        $stream,
        "GET /api/health HTTP/1.0\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n"
        . "Accept: application/json\r\nUser-Agent: tabularr-install-summary\r\n\r\n",
    );

    // Looped, because a socket read returns what has arrived. EOF, the stream timeout, or
    // more than a health answer ever holds ends the loop.
    $response = '';
    while (strlen($response) < 8192) {
        $chunk = @fread($stream, 1024);
        if (!is_string($chunk) || $chunk === '') {
            break;
        }
        $response .= $chunk;
    }
    @fclose($stream);

    $headerEnd = strpos($response, "\r\n\r\n");
    $body = $headerEnd === false ? null : json_decode(substr($response, $headerEnd + 4), true);

    if (!str_starts_with($response, 'HTTP/') || !is_array($body) || ($body['service'] ?? null) !== HealthResponse::SERVICE) {
        return null;
    }

    return is_string($body['status'] ?? null) ? $body['status'] : '';
}

/**
 * Whether run-app.sh says it waits for a port another program holds.
 *
 * Only its own sentence is looked for and nothing of the file is printed, because the folder
 * belongs to the service account and this runs as root. The `n` keeps the open from waiting for
 * a writer where that account keeps something other than a file, which is not read.
 */
function install_summary_waits_for_the_port(string $startupIssue): bool
{
    $handle = $startupIssue === '' ? false : @fopen($startupIssue, 'rn');
    if ($handle === false) {
        return false;
    }
    $mode = fstat($handle)['mode'] ?? 0;
    $said = ($mode & 0170000) === 0100000 ? @stream_get_contents($handle, 8192) : false;
    fclose($handle);

    return is_string($said) && str_contains($said, INSTALL_SUMMARY_WAITING);
}

/**
 * Keeps asking until it answers, says that it waits for the port, or the budget runs out, and
 * returns the status it answered with, or null when it did not answer.
 */
function install_summary_answers(int $port, int $waitSeconds, string $startupIssue): ?string
{
    $deadline = time() + max(0, $waitSeconds);
    while (true) {
        $status = install_summary_http_ping($port);
        if ($status !== null) {
            return $status;
        }
        if (time() >= $deadline || install_summary_waits_for_the_port($startupIssue)) {
            return null;
        }
        sleep(1);
    }
}

/**
 * The addresses another machine could reach this one on.
 *
 * Worth printing because the app is a server: it is commonly installed on a box nobody
 * sits in front of - a VM, a NAS, a headless host - and `localhost` is the one URL that is
 * useless from where the operator is actually sitting.
 *
 * Loopback and link-local are dropped because neither is an answer to "from another
 * machine". IPv6 is left out rather than forgotten: a global v6 address needs bracket
 * syntax, and is often present and unroutable on these boxes, and a URL that does not
 * work is worse here than one that is missing.
 *
 * Virtual interfaces are dropped by name because their addresses look like real ones. A
 * media server is a prime host for Docker, libvirt and VM bridges, and without this the
 * report offers `http://172.17.0.1:7676/` (docker0) and a URL per `veth` beside the one
 * address that works, which makes the whole list untrustworthy rather than merely long.
 * It matches `br-` and not `br`: `br-<hash>` is a Docker-created network, while a bare
 * `br0` is very often the operator's own bridge and their only real NIC.
 *
 * The firewall check reads each address's network prefix from its netmask, and a missing or
 * unreadable netmask counts as the address alone.
 *
 * @return array<string, array{interface: string, prefix: int}> Each address, keyed by itself.
 */
function install_summary_lan_addresses(): array
{
    $interfaces = @net_get_interfaces();
    if (!is_array($interfaces)) {
        return [];
    }

    $virtualPrefixes = ['lo', 'docker', 'veth', 'virbr', 'br-', 'tun', 'tap', 'vmnet'];

    $addresses = [];
    foreach ($interfaces as $name => $interface) {
        if (!is_array($interface)) {
            continue;
        }
        foreach ($virtualPrefixes as $prefix) {
            if (str_starts_with((string) $name, $prefix)) {
                continue 2;
            }
        }
        $unicast = $interface['unicast'] ?? null;
        if (!is_array($unicast)) {
            continue;
        }

        foreach ($unicast as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $address = $entry['address'] ?? null;
            // 2 is AF_INET; see the extension-free note in the file header.
            if (($entry['family'] ?? null) !== 2 || !is_string($address)) {
                continue;
            }
            if (str_starts_with($address, '127.') || str_starts_with($address, '169.254.')) {
                continue;
            }
            $addresses[$address] ??= [
                'interface' => (string) $name,
                'prefix'    => install_summary_prefix($entry['netmask'] ?? null),
            ];
        }
    }

    return $addresses;
}

/** The prefix length of an IPv4 netmask such as `255.255.255.0`, or 32 when it is not one. */
function install_summary_prefix(mixed $netmask): int
{
    $long = is_string($netmask) ? ip2long($netmask) : false;
    if ($long === false) {
        return 32;
    }
    $prefix = substr_count(decbin($long), '1');

    // A netmask is ones then zeros, and anything else is not one.
    return $long === ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF) ? $prefix : 32;
}

/**
 * The report's opening sentence, wrapped and indented as the report's first line is. A sentence
 * that belongs to the rows takes {@see InstallReportLayout::rowSentence()} instead.
 *
 * @return list<string>
 */
function install_summary_sentence(string $sentence): array
{
    return array_map(
        static fn(string $line): string => InstallReportLayout::HEADLINE_INDENT . $line,
        explode("\n", wordwrap($sentence, INSTALL_SUMMARY_RULE_WIDTH)),
    );
}

/**
 * The claim code and the command that prints it again, or nothing once the install is claimed.
 *
 * @return list<string|array{0: string, 1: string}>
 */
function install_summary_claim_rows(): array
{
    $claim = ClaimCodeFile::atDataRoot();
    $code = $claim->isPending() ? $claim->read() : null;
    if ($code === null || $code->isFailure()) {
        return [];
    }

    return [
        // Short enough to share the notes' column beside an address such as 192.168.1.254.
        install_summary_noted('Claim code', $code->getValue(), '(the first page asks for it)'),
        // A package's report is read on Linux, whatever system a test runs it on.
        install_summary_row('Print it again', ClaimCodeCommand::forFile(AppDataRoot::claimCodePath(), HostPlatform::Linux, '')),
    ];
}

/** One `label   value` row; an empty label makes a continuation row under the last one. */
function install_summary_row(string $label, string $value): string
{
    return InstallReportLayout::ROW_INDENT . str_pad($label, INSTALL_SUMMARY_LABEL_WIDTH) . $value;
}

/**
 * A row and the note in parentheses that follows its value, which InstallReportNotes places.
 *
 * @return array{0: string, 1: string}
 */
function install_summary_noted(string $label, string $value, string $note): array
{
    return [install_summary_row($label, $value), $note];
}

$rawArgv = $GLOBALS['argv'] ?? [];
$arguments = [];
foreach (is_array($rawArgv) ? array_slice($rawArgv, 1) : [] as $value) {
    if (is_string($value)) {
        $arguments[] = $value;
    }
}

$state = install_summary_option($arguments, 'state') ?? 'running';
if (!in_array($state, INSTALL_SUMMARY_STATES, true)) {
    $state = 'running';
}
$probe = $state === 'running';
$service = install_summary_option($arguments, 'service') ?? '';
$startupIssue = install_summary_option($arguments, 'startup-issue') ?? '';
$rawWait = install_summary_option($arguments, 'wait-seconds');
$waitSeconds = $rawWait !== null && ctype_digit($rawWait)
    ? (int) $rawWait
    : INSTALL_SUMMARY_DEFAULT_WAIT;

// A summary must not be the thing that fails. Every value below has a defensible fallback,
// because a config.json that cannot be read is the situation where an operator most
// needs to be told where it was supposed to be.
$port = SettingsRegistry::defaultInt('server.port');
$dataRoot = PathNormalizer::normalize(AppDataRoot::resolve());
$configPath = PathNormalizer::normalize(AppDataRoot::configJsonPath());
$logDir = $dataRoot . '/logs';
$dbDir = $dataRoot . '/databases';

try {
    $config = new Config([], AppDataRoot::configJsonPath());
    $port = $config->fileSettingInt('server.port');
    $logDir = PathNormalizer::normalize($config->getLogDir());
    $dbDir = PathNormalizer::normalize($config->getDbDir());
} catch (Throwable $throwable) {
    // The loader's message is a sentence of its own. The JSON error alone reads on here.
    json_decode((string) @file_get_contents($configPath), true);
    $reason = json_last_error() === JSON_ERROR_NONE ? $throwable->getMessage() : json_last_error_msg();
    fwrite(STDOUT, "  Could not read {$configPath}: {$reason}\n");
    fwrite(STDOUT, "  The addresses and folders below are the defaults, not your settings.\n");
}

$status = $probe ? install_summary_answers($port, $waitSeconds, $startupIssue) : null;
$answering = $status !== null;
$waiting = $probe && !$answering && install_summary_waits_for_the_port($startupIssue);
$rule = str_repeat('-', INSTALL_SUMMARY_RULE_WIDTH);
$installed = AppVersion::NAME . ' ' . AppVersion::display() . ' is installed';
$address = "http://localhost:{$port}/";
$readLog = "sudo journalctl -u {$service} -n 50 --no-pager";
$claimRows = install_summary_claim_rows();

/** @var list<string|array{0: string, 1: string}> $lines */
$lines = ['', $rule, ''];
// Whether the rows above the folders already name the log's command.
$namesTheLog = false;

if ($answering) {
    // An update's own start begins the update of the database, which takes minutes on a large
    // library, and the address shows the Updating the Database page until it is done.
    array_push($lines, ...install_summary_sentence($installed . ' and running.' . ($status === MigrationStatus::Running->value
        ? ' It is updating its database, which can take several minutes for a large library, and the address below shows the progress until it is done.'
        : '')));
    $lines[] = '';
    $lines[] = install_summary_row('Open it at', $address);
    $lanAddresses = install_summary_lan_addresses();
    $first = true;
    foreach (array_keys($lanAddresses) as $lanAddress) {
        $url = "http://{$lanAddress}:{$port}/";
        $lines[] = $first ? install_summary_noted('', $url, '(from another computer)') : install_summary_row('', $url);
        $first = false;
    }
    try {
        $gaps = (new HostFirewall(new CommandOutputReader()))->gapsFor($port, $lanAddresses);
    } catch (Throwable) {
        // The note is the one part of the report that reads other programs, so it may fail alone.
        $gaps = [];
    }
    // The note belongs to the addresses above it, so it starts in their column.
    foreach ($gaps as $gap) {
        array_push($lines, ...InstallReportLayout::firewallNote($gap));
    }
} elseif ($waiting) {
    array_push($lines, ...install_summary_sentence("{$installed}. Another program is using port {$port}, so Tabularr starts by itself once that port is free."));
    $lines[] = '';
    $lines[] = install_summary_row('It opens at', $address);
} elseif ($state === 'failed') {
    array_push($lines, ...install_summary_sentence($installed . ', but it could not start.'));
    $lines[] = '';
    $lines[] = install_summary_row('Read why', $readLog);
    $lines[] = install_summary_row('Then start it', "sudo systemctl start {$service}");
    $lines[] = install_summary_row('It opens at', $address);
    $namesTheLog = true;
} elseif ($state === 'turned-off') {
    array_push($lines, ...install_summary_sentence($installed . '. It was left stopped, because its service is turned off on this computer.'));
    $lines[] = '';
    $lines[] = install_summary_row('Start it', "sudo systemctl enable --now {$service}");
    $lines[] = install_summary_row('It opens at', $address);
} elseif ($state === 'stopped') {
    array_push($lines, ...install_summary_sentence($installed . '. It was left stopped, as it was before.'));
    $lines[] = '';
    $lines[] = install_summary_row('Start it', "sudo systemctl start {$service}");
    $lines[] = install_summary_row('It opens at', $address);
} elseif ($state === 'not-allowed') {
    array_push($lines, ...install_summary_sentence($installed . '. It was not started, because /usr/sbin/policy-rc.d on this computer allows no service to start now, as in an image build or a container.'));
    $lines[] = '';
    $lines[] = install_summary_row('Start it', "sudo systemctl start {$service}");
    $lines[] = install_summary_row('It opens at', $address);
} elseif ($state === 'not-restarted' || $state === 'restart-failed') {
    array_push($lines, ...install_summary_sentence($installed . ', but the server still runs the version that was installed before it, because '
        . ($state === 'not-restarted' ? '/usr/sbin/policy-rc.d on this computer allows no service to restart now.' : 'its service did not restart.')
        . ' The tasks it starts fail until it restarts.'));
    $lines[] = '';
    $lines[] = install_summary_row('Restart it', "sudo systemctl restart {$service}");
    $lines[] = install_summary_row('It opens at', $address);
} elseif ($state === 'no-systemd') {
    array_push($lines, ...install_summary_sentence($installed . '. It was not started, because this system does not run systemd, which starts it and keeps it running.'));
    $claimRows = [];
} elseif ($state === 'not-set-up') {
    array_push($lines, ...install_summary_sentence($installed . ', but it is not set up, for the reason printed above.'));
    $claimRows = [];
} elseif ($state === 'new') {
    // One line, because it introduces the command below it. pacman prints nothing before it.
    $lines[] = "  {$installed}. Start it now and at every boot with:";
    $lines[] = '';
    $lines[] = "    sudo systemctl enable --now {$service}";
    $lines[] = '';
    $lines[] = install_summary_row('Then open', $address);
} else {
    array_push($lines, ...install_summary_sentence($installed . ', but it has not answered yet.'));
    $lines[] = '';
    $lines[] = install_summary_noted('Try', $address, '(it may still be starting)');
    if ($service !== '') {
        $lines[] = install_summary_row('Read its log', $readLog);
    }
    $namesTheLog = true;
}

// One row says it all while the databases and the logs are where they are by default. A folder
// the settings moved is named on a row of its own, because the database folder is the value
// that goes wrong without a word.
$lines[] = '';
$moved = array_filter(
    ['Databases' => $dbDir, 'Logs' => $logDir],
    static fn(string $folder): bool => $folder !== $dataRoot . '/databases' && $folder !== $dataRoot . '/logs',
);
// The note says "data" for the databases, because "(settings, databases, and logs)" ends past the
// report's width on an address as long as most home networks give, and every note then leaves the
// column that a reader finds them in.
$held = array_diff_key(['Settings' => 'settings', 'Databases' => 'data', 'Logs' => 'logs'], $moved);
$lines[] = install_summary_noted('Data folder', $dataRoot, '(' . ListWords::joined(array_values($held)) . ')');
foreach ($moved as $label => $folder) {
    $lines[] = install_summary_row($label, $folder);
}

if ($service !== '' && $state !== 'no-systemd') {
    $lines[] = install_summary_row('See its state', "systemctl status {$service}");
    if (!$namesTheLog) {
        $lines[] = install_summary_row('Read its log', "sudo journalctl -u {$service} -e");
    }
}

// The claim code and its command are the last rows. What a package manager prints after the
// report, such as needrestart's summary, pushes the report's top off the screen first, and the
// code is the one thing in it that a person has to act on.
if ($claimRows !== []) {
    $lines[] = '';
    array_push($lines, ...$claimRows);
}

$lines[] = '';
$lines[] = $rule;
$lines[] = '';

fwrite(STDOUT, implode("\n", InstallReportNotes::align($lines, INSTALL_SUMMARY_NOTE_LIMIT)) . "\n");

exit($probe && !$answering ? INSTALL_SUMMARY_EXIT_SILENT : INSTALL_SUMMARY_EXIT_ANSWERING);

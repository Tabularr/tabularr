<?php

declare(strict_types=1);

/**
 * Creates config.json if it is missing and fills in this installation's secrets.
 *
 *     php bin/provision.php [--port=<port>]
 *
 * `--port` sets `server.port` before the rest runs, which is how Setup's Use Port button moves an
 * install whose port another program holds. It runs while no server does, as every run of this
 * script does, and an address of this server and the record of the change follow it below as they
 * follow a port a person set by hand.
 *
 * It is idempotent. Existing secrets are never touched, and when there is nothing to do
 * the file is not rewritten at all.
 *
 * It carries one check that has nowhere else to live: the database directory must not be
 * on a network filesystem ({@see \App\Config\Loading\DatabaseDirectoryPreflight}). That
 * belongs here rather than at boot because this script is the first thing a container
 * runs, and the failure it catches is a hang that leaves an empty log directory behind, so
 * this is the last point at which a refusal still reaches `docker logs`.
 *
 * Every installer's install-time sequence is provision, then `render-caddyfile --write`,
 * then starting the service, in that order, because {@see
 * \App\Config\Deployment\CaddyfileRenderer} refuses to render an empty Mercure key. An
 * empty key means the hub rejects every publish and every subscription. See
 * docs/PACKAGING.md "Provisioning" and {@see \App\Config\Deployment\SecretProvisioner}
 * for what a secret is here and why the keys must be unique per install.
 *
 * It does not use `cli_boot()`, for the same reason bin/render-caddyfile.php does not and
 * more so: it runs while the box is being set up, before the media mounts exist and before
 * the database has been created. `Bootstrap::initialize()` hard-exits on a missing media
 * directory, which is the right rule for a task runner and the wrong one for install
 * tooling. There is no container, no database and no schema migration here, only the
 * config document.
 *
 * It must also stay extension-free, with no sqlite3, mbstring or intl. It is run by
 * `frankenphp php-cli` on a bare bundle before any php.ini exists, so an extension call
 * anywhere in its dependency chain makes every fresh install die during provisioning with
 * nothing pointing here. `json_*`, `base64_encode` and `random_bytes` are core.
 *
 * `frankenphp php-cli` takes a script path positionally and accepts neither `-r` nor `-f`,
 * which is why this is a file rather than a one-liner in an installer.
 *
 * It bypasses {@see \App\Config\Writing\ConfigJsonStore}, the declared single owner of the
 * config.json read-modify-write cycle. That is sanctioned here and nowhere else. The
 * store's obligations, normalization and bumping
 * {@see \App\Core\Cache\CacheNamespace::CONFIG_GLOBAL} so every live worker re-reads the
 * file, exist to reach running workers, and this script runs only when there are none by
 * construction: a package's postinst before the service starts, a container entrypoint
 * before `exec`, a systemd `ExecStartPre` before the server. It also cannot use the store,
 * which needs a container-built VersionedCache, and being boot-free is the point.
 *
 * Never run this against a live server. A running worker would keep serving the
 * pre-provision document from its cache. A live server has non-empty keys, so this script
 * writes nothing for them.
 *
 * Provisioning writes only what has to be decided before a start renders the Caddyfile: the empty
 * secrets, a Desktop Server's `server.listen` the first time it starts, an address of this server
 * that follows a `server.port` a person changed, with the record of that change in the runtime
 * folder, and the claim code's switch while a code waits to be entered, because {@see \App\Config\Deployment\ClaimCodeSwitch} is read before config.json
 * exists. Any other config.json edit belongs in ConfigJsonStore.
 */

use App\Config\AppDataRoot;
use App\Config\Deployment\CaddyfileRenderer;
use App\Config\Deployment\ClaimCodeCommand;
use App\Config\Deployment\ClaimCodeFile;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Config\Deployment\ListenScopeNotice;
use App\Config\Deployment\ListenScopeProvisioner;
use App\Config\Deployment\MercureHistoryReset;
use App\Config\Deployment\OwnAddressPortProvisioner;
use App\Config\Deployment\PortChangeNotice;
use App\Config\Deployment\RetiredClaimCodeNotice;
use App\Config\Deployment\SecretProvisioner;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\DatabaseDirectoryPreflight;
use App\Core\Lifecycle\ContainerData;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Net\ThisMachineNames;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthPolicy;
use App\Web\Security\AuthRequirement;

require_once __DIR__ . '/../vendor/autoload.php';

// The port Setup asks for, or null. Anything else on the command line is not read.
$askedPort = null;
foreach (array_slice(is_array($argv ?? null) ? $argv : [], 1) as $argument) {
    if (!is_string($argument) || !str_starts_with($argument, '--port=')) {
        continue;
    }
    $digits = substr($argument, strlen('--port='));
    if (!ctype_digit($digits) || (int) $digits < 1 || (int) $digits > 65535) {
        fwrite(STDERR, '--port takes a port from 1 to 65535, and "' . $digits . "\" is not one, so config.json was not changed.\n");
        exit(2);
    }
    $askedPort = (int) $digits;
}

$configPath = AppDataRoot::configJsonPath();
$templatePath = AppDataRoot::seedTemplatePath() ?? __DIR__ . '/../src/Config/.config.json.template';

// DATA_DIR is not read. An install it named would start empty at another root without a word.
$unreadRoot = rtrim(trim((string) getenv('DATA_DIR')), '/\\');
if ($unreadRoot !== '' && is_file($unreadRoot . '/config.json') && realpath($unreadRoot) !== realpath(AppDataRoot::resolve())) {
    fwrite(STDERR, 'DATA_DIR names ' . PathNormalizer::forDisplay($unreadRoot) . ', and Tabularr reads ' . AppDataRoot::ENV_VAR
        . ' instead. Its data folder is ' . PathNormalizer::forDisplay(AppDataRoot::resolve()) . ".\n");
}

// The hub's update history lasts one server run, and this script runs before every start. A
// large history stalls the hub at its first trim. See MercureHistoryReset.
// The fixed topics every running app publishes mark an earlier history as this app's own.
$appTopics = [MercureTopics::tasks(), MercureTopics::mem(), MercureTopics::events(), MercureTopics::mediaRows(), MercureTopics::libraryStats()];
foreach (MercureHistoryReset::forThisInstall($appTopics)->run() as $line) {
    fwrite(STDOUT, $line . "\n");
}

// A new install waits for a claim code before it serves anyone only when someone turned the
// claim code on before its first start, which ClaimCodeSwitch reads. The code is minted only
// when there is no config.json yet, so an upgrade keeps serving as it did. It is minted
// before config.json exists, so a run that fails after this still leaves the install unclaimed.
$claimCode = ClaimCodeFile::atDataRoot();
$configExisted = is_file($configPath);
// An install that has never served anyone. Its Desktop Server starts on this computer alone
// with no notice, and an upgraded one is decided by its sign-in settings below.
$fresh = !is_file($configPath) || $claimCode->isPending();
if (!is_file($configPath) && !$claimCode->isPending() && ClaimCodeSwitch::decide(null)) {
    $minted = $claimCode->mint();
    if ($minted->isFailure()) {
        fwrite(STDERR, $minted->getMessage() . "\n");
        exit(1);
    }
}

// Creates config.json from the template when absent, exactly as Config does at boot, with
// the same BOM handling, the same directory-key unpinning and the same 0600/0700 modes.
// Reimplementing the seed here would be a second bootstrap path to keep in step with the
// first.
$couldNotSave = 'Tabularr could not save its settings file in ' . PathNormalizer::forDisplay(dirname($configPath))
    . '. Check that the disk is not full and that '
    . (dirname(__DIR__) === '/opt/tabularr' ? 'the tabularr account' : 'the account Tabularr runs as')
    . " may write that folder.\n";
$documentResult = (new ConfigDocumentLoader())->load($configPath, $templatePath);
if ($documentResult->isFailure()) {
    // Only creating the file is left to fail once it was not there and the template can be read.
    $created = !$configExisted && is_readable($templatePath) && !$documentResult->isInvalidJsonFailure();
    fwrite(STDERR, $created ? $couldNotSave : $documentResult->getMessage() . "\n");
    exit(1);
}

// The database directory must not be on a network filesystem.
//
// The check runs here rather than at boot, and before the "nothing to do" exit below,
// because this is the first thing a container runs and therefore the last place a refusal
// still reaches `docker logs`. The failure it prevents is the hang docs/PACKAGING.md "Keep the
// databases on local storage" describes: by the time the server would notice, there
// is nowhere left to write the reason. The boot-time gate in DirectoryValidator repeats
// the check for every other shape, and this one is what makes it visible in a container.
$preflight = (new DatabaseDirectoryPreflight())->inspectDocument($documentResult->getValue());
if ($preflight !== null) {
    fwrite(STDERR, $preflight->message . "\n");
    if ($preflight->refuses) {
        // 78 rather than 1, which is what puts this message on an operator's screen. 78
        // is sysexits.h's EX_CONFIG, meaning the configuration is wrong, which is a
        // refusal that retrying can never resolve. The systemd unit names it in
        // RestartPreventExitStatus=, so the service fails on the first attempt instead of
        // restart-looping. `systemctl status` prints the journal of the current
        // invocation, and a restart loop puts these words in `journalctl` every ten
        // seconds and never in `systemctl status`. An ordinary provisioning failure still
        // exits 1 and is still worth retrying.
        //
        // Every other caller tests for non-zero: the Debian postinst, the rpm scriptlet,
        // the Docker entrypoint and deploy run-app.ps1.
        exit(78);
    }
}

// The database under its old file name alone is refused here too, with the same exit code,
// because a service that started would open a new, empty database beside it.
$renamedDatabase = (new DatabaseDirectoryPreflight())->renamedDatabaseForConfigFile($configPath);
if ($renamedDatabase !== null) {
    fwrite(STDERR, 'provision: FATAL: ' . $renamedDatabase . "\n");
    exit(78);
}

$loadedGlobal = $documentResult->getValue()['global_config'] ?? null;
$claimCodeOn = ClaimCodeSwitch::decide(is_array($loadedGlobal) ? ($loadedGlobal[ClaimCodeSwitch::SETTING] ?? null) : null);

// A value that is none of the words turns the claim code on, and this line tells the person who
// set it what Tabularr made of it, because a mistyped off would otherwise ask for a code unexplained.
$unlistedSwitch = ClaimCodeSwitch::unlistedVariable();
if ($unlistedSwitch !== null) {
    fwrite(STDERR, ClaimCodeSwitch::ENV_VAR . ' holds "' . $unlistedSwitch . '", which is not one of the four words that turn the claim code off, '
        . 'so Tabularr turns the claim code on. The claim code is off only when the variable holds 0, false, no, or off.' . "\n");
}

// A code nobody entered while the claim code is off is removed, so the install opens like a new
// one. That is every install made before the claim code was turned off by default and not yet
// claimed. The first web worker writes the removal on the Events page from the notice.
if (!$claimCodeOn && $claimCode->isPending()) {
    $retired = $claimCode->complete();
    if ($retired->isFailure()) {
        fwrite(STDERR, $retired->getMessage() . "\n");
        exit(1);
    }
    $noticed = RetiredClaimCodeNotice::atDataRoot()->record(new DateTimeImmutable());
    if ($noticed->isFailure()) {
        fwrite(STDERR, $noticed->getMessage() . "\n");
    }
}

// The code goes to the install output and the service log on every run until it is entered,
// because an administrator of the machine reads it there. The second line is the command the
// claim page names, so a person finds the same one wherever they look.
if ($claimCodeOn && $claimCode->isPending()) {
    $pendingCode = $claimCode->read();
    if ($pendingCode->isFailure()) {
        fwrite(STDERR, $pendingCode->getMessage() . "\n");
        exit(1);
    }
    fwrite(STDOUT, 'Tabularr asks for claim code ' . $pendingCode->getValue() . " when it is first opened.\n"
        . 'This command prints it again: '
        . ClaimCodeCommand::forFile(AppDataRoot::claimCodePath(), HostPlatform::current(), (string) getenv('HOME')) . "\n");
}

$provisioned = (new SecretProvisioner())->provision($documentResult->getValue());
$document = $provisioned->document;

// The port Setup asked for, written as an integer, as Settings Transfer writes it.
$portSet = false;
if ($askedPort !== null) {
    $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
    $portSet = ($global['server.port'] ?? null) !== $askedPort;
    $global['server.port'] = $askedPort;
    $document['global_config'] = $global;
}

// A code that waits while the claim code is on keeps the switch in config.json, so a later start
// that has no variable, such as a package's service after its install, still waits for the code.
// That holds for a code minted now and for one an earlier run left, which the variable alone kept.
$keepsClaimSwitch = false;
if ($claimCodeOn && $claimCode->isPending() && is_array($document['global_config'] ?? null) && ($document['global_config'][ClaimCodeSwitch::SETTING] ?? null) !== true) {
    $document['global_config'][ClaimCodeSwitch::SETTING] = true;
    $keepsClaimSwitch = true;
}

// A Desktop Server's reach is a Caddyfile input, so it is decided here, once, before the
// first render. See App\Config\Deployment\ListenScopeProvisioner.
$storedGlobal = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
$storedMethod = $storedGlobal['security_authentication_method'] ?? '';
$storedRequirement = $storedGlobal['security_authentication_required'] ?? '';
$storedPolicy = new AuthPolicy(
    AuthMethod::fromSetting(is_string($storedMethod) ? $storedMethod : ''),
    AuthRequirement::fromSetting(is_string($storedRequirement) ? $storedRequirement : ''),
    [],
    0,
);
$listen = (new ListenScopeProvisioner())->provision(
    $document,
    $fresh,
    DesktopServer::runsHere(),
    $storedPolicy->networkVisitorsSignIn(),
);
$document = $listen->document;

// A person who set server.port to a free port starts Tabularr with that one edit, so an address of
// this server on the port the last render served moves with it before this start renders the new
// one. See App\Config\Deployment\OwnAddressPortProvisioner.
$lastRender = @file_get_contents(AppDataRoot::caddyfilePath());
$servedPort = is_string($lastRender) ? CaddyfileRenderer::servedPort($lastRender) : null;
$machineNames = null;
$addresses = (new OwnAddressPortProvisioner())->provision(
    $document,
    $servedPort,
    ContainerData::current() !== null,
    static function (string $host) use (&$machineNames): bool {
        $host = ThisMachineNames::canonical($host);
        if (ThisMachineNames::isLoopbackName($host)) {
            return true;
        }
        // Read only for an address that is not a loopback one, because it may ask DNS, which a start
        // may wait for, as no request does.
        $machineNames ??= [...ThisMachineNames::readLocal(), ...(ThisMachineNames::readResolved() ?? [])];

        return in_array($host, $machineNames, true);
    },
);
$document = $addresses->document;

// The webhooks that Setup's Automation step added in other apps still call the port the last render
// served, so the change is recorded, and Settings, Status offers to move them. See
// App\Web\Setup\SetupWebhookPortMove.
$changedPort = OwnAddressPortProvisioner::changedPort($document, $servedPort, ContainerData::current() !== null);
if ($changedPort !== null && $servedPort !== null) {
    $recorded = PortChangeNotice::atDataRoot()->record($servedPort, $changedPort, new DateTimeImmutable());
    if ($recorded->isFailure()) {
        fwrite(STDERR, $recorded->getMessage() . "\n");
    }
}

if (!$provisioned->changed() && !$listen->changed && !$keepsClaimSwitch && !$addresses->changed() && !$portSet) {
    fwrite(STDOUT, "The settings file already has its security keys.\n");
    exit(0);
}

$encoded = json_encode(
    $document,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
);
if (!is_string($encoded)) {
    fwrite(STDERR, 'Tabularr could not write its settings as JSON: ' . json_last_error_msg() . "\n");
    exit(1);
}
// The trailing newline matches ConfigJsonStore's writes, so a file that has been through
// both does not flip back and forth on its last byte.
$encoded .= "\n";

// Written to a temporary file in the same directory and renamed over the target.
// rename() is atomic within a filesystem, so a crash or a full disk mid-write leaves the
// original config.json intact rather than truncated. It has to be the same directory or
// the rename degrades to a cross-device copy, which is not atomic. It is rename() rather
// than copy(), because a copy over a live file is what leaves a stale -wal replaying over
// a swapped database.
$temporaryPath = $configPath . '.provision-' . bin2hex(random_bytes(6)) . '.tmp';
if (@file_put_contents($temporaryPath, $encoded) === false) {
    fwrite(STDERR, $couldNotSave);
    exit(1);
}

// Carry the existing file's permissions onto the replacement. The seed path already
// created it 0600 and an installer may have tightened ownership further; a rename would
// otherwise install the temp file's default mode over that.
$existingMode = @fileperms($configPath);
if (is_int($existingMode)) {
    @chmod($temporaryPath, $existingMode & 0777);
}

if (!@rename($temporaryPath, $configPath)) {
    // The mode carried over above may be read-only, which on Windows refuses the delete too.
    @chmod($temporaryPath, 0o600);
    @unlink($temporaryPath);
    fwrite(STDERR, $couldNotSave);
    exit(1);
}

if ($listen->movedToThisComputer) {
    $noticed = ListenScopeNotice::atDataRoot()->record(new DateTimeImmutable());
    if ($noticed->isFailure()) {
        fwrite(STDERR, $noticed->getMessage() . "\n");
    }
    fwrite(STDOUT, 'provision: other devices no longer reach Tabularr, because a device on the network could use it '
        . 'without signing in. To serve them again, set a password with Authentication Required at Enabled, then set '
        . "Reachable From to Any Device on the Network under Settings → Security.\n");
} elseif ($listen->changed) {
    fwrite(STDOUT, $fresh
        ? "Tabularr answers this computer only. To use it from another device, set a password, then set Reachable From under Settings → Security.\n"
        : "Tabularr answers other devices on your network, which have to sign in.\n");
}
foreach ($addresses->moved as $key => [, $address]) {
    fwrite(STDOUT, OwnAddressPortProvisioner::KEYS[$key] . ' is now ' . $address . ', because server.port changed from '
        . $addresses->from . ' to ' . $addresses->to . ".\n");
}
// The file and never what is in it. A signing key printed here would reach an installer's
// transcript and the journal.
fwrite(STDOUT, ($configExisted ? 'Updated' : 'Created') . ' the settings file, ' . PathNormalizer::forDisplay($configPath) . ".\n");

exit(0);

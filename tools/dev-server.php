<?php

declare(strict_types=1);

/**
 * Runs this checkout under FrankenPHP worker mode, the way production serves it.
 *
 *     php tools/dev-server.php [--frankenphp=<frankenphp.exe>] --port=8351 [--watch]
 *
 * Without `--frankenphp` it runs `%USERPROFILE%\.frankenphp\frankenphp.exe`, the bundle folder
 * `deploy/build.ps1` defaults to.
 *
 * The built-in server opens a new connection for every request and boots the app on each one.
 * This serves keep-alive connections from a worker that boots once, runs its own Mercure hub,
 * and with `--watch` reloads the workers when a PHP file changes. docs/RUNNING_LOCALLY.md has
 * the measurements.
 *
 * The Caddyfile is rendered from `Caddyfile.template` with the data root's `server.*` and
 * Mercure keys, so this is the production configuration except where it listens and how it
 * stops. It takes the port given and answers loopback alone, with Caddy's admin endpoint off,
 * because a stop here ends the process. It runs worker mode even where the config turns it
 * off, and a stop waits one second for open connections. The hub shares
 * the port, and the app publishes to it alone, through the `MERCURE_*` variables this sets for
 * the server it starts. The php.ini comes from `deploy/render-php-ini.ps1`. Both files, and
 * Caddy's state with the hub's history, land in `tabularr-dev-server/<tree>-<hash>` under the
 * system temp directory, `PreviewServer::treeTempFolder()`, because the data root is shared by
 * every worktree and its rendered files belong to whichever install wrote them last, and a start
 * renders them again, so they have no place in the checkout.
 *
 * `TABULARR_DATA_DIR` must name a data root that already has a config.json, so a worktree cannot create
 * a stray one. A server left running by an earlier start of the same checkout is stopped first,
 * and `tools/dev-server-watch.ps1` ends the server with every process it started once this
 * process or the program that started it ends.
 */

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Deployment\CaddyfileRenderer;
use App\Config\Deployment\CaddyfileSettings;
use App\Config\Deployment\CaddyfileSettingsFactory;
use App\Config\Deployment\FfiSupply;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/preview-server-core.php';

/** @return never */
function devServerFail(string $message): void
{
    fwrite(STDERR, "dev-server: {$message}\n");
    exit(1);
}

/** @param list<string> $args */
function devServerOption(array $args, string $name): ?string
{
    foreach ($args as $arg) {
        if (str_starts_with($arg, "--{$name}=")) {
            return substr($arg, strlen("--{$name}="));
        }
    }
    return null;
}

function devServerPort(?string $raw, string $name): int
{
    if ($raw === null || !ctype_digit($raw) || (int) $raw < 1 || (int) $raw > 65535) {
        devServerFail("--{$name} needs a port from 1 to 65535.");
    }
    return (int) $raw;
}

/**
 * A PowerShell command line that runs the script from a file beside the rendered ones. The
 * script is not passed inline, because escapeshellarg() on Windows turns every double quote
 * into a space, and an encoded command writes its host output as CLIXML.
 */
function devServerPowerShell(string $outDir, string $name, string $script): string
{
    $path = "{$outDir}/{$name}.ps1";
    if (file_put_contents($path, $script) === false) {
        devServerFail("cannot write {$path}.");
    }
    return 'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File ' . escapeshellarg($path);
}

/** The value as a PowerShell single-quoted literal. */
function devServerQuote(string $value): string
{
    return \App\Core\Process\PowerShellLiteral::quote($value);
}

/** Stops every FrankenPHP whose command line names this Caddyfile. */
function devServerStopEarlierRun(string $outDir, string $caddyfile): void
{
    $script = sprintf(
        "Get-CimInstance Win32_Process -Filter \"Name='frankenphp.exe'\" | "
        . "Where-Object { \$_.CommandLine -and \$_.CommandLine.Replace('/', '\\').Contains(%s) } | "
        . 'ForEach-Object { Stop-Process -Id $_.ProcessId -Force; $_.ProcessId }',
        devServerQuote(str_replace('/', '\\', $caddyfile)),
    );
    $output = [];
    exec(devServerPowerShell($outDir, 'stop-earlier-run', $script), $output);
    foreach ($output as $pid) {
        if (trim($pid) !== '') {
            fwrite(STDOUT, 'dev-server: stopped the server an earlier start left running (pid ' . trim($pid) . ")\n");
        }
    }
    if ($output !== []) {
        usleep(1_500_000);
    }
}

$argv = $GLOBALS['argv'] ?? [];
$args = is_array($argv) ? array_values(array_filter(array_slice($argv, 1), 'is_string')) : [];
$frankenPhp = devServerOption($args, 'frankenphp')
    ?? rtrim((string) getenv('USERPROFILE'), '\\/') . '/.frankenphp/frankenphp.exe';
if (!is_file($frankenPhp)) {
    devServerFail("there is no frankenphp.exe at {$frankenPhp}. Pass --frankenphp to name it.");
}
$port = devServerPort(devServerOption($args, 'port'), 'port');
$watch = in_array('--watch', $args, true);

if (!HostPlatform::current()->isWindows()) {
    devServerFail('this runs the Windows FrankenPHP bundle. On Linux, run deploy/run-app.sh.');
}
if (getenv('TABULARR_DATA_DIR') === false || getenv('TABULARR_DATA_DIR') === '') {
    devServerFail('TABULARR_DATA_DIR is not set. Point it at a data root that holds a config.json.');
}
if (!is_file(AppDataRoot::configJsonPath())) {
    devServerFail('there is no config.json at ' . AppDataRoot::configJsonPath() . '.');
}

$appRoot = dirname(__DIR__);
$outDir = PreviewServer::treeTempFolder(sys_get_temp_dir(), 'dev-server', $appRoot);
if (!is_dir($outDir) && !mkdir($outDir, 0o750, true) && !is_dir($outDir)) {
    devServerFail("cannot create {$outDir}.");
}

$hubUrl = "http://127.0.0.1:{$port}/.well-known/mercure";
$production = (new CaddyfileSettingsFactory())->fromConfig(new Config([], AppDataRoot::configJsonPath()));
$settings = new CaddyfileSettings(
    workerMode: true,
    workerCount: $production->workerCount,
    phpThreads: $production->phpThreads,
    memoryLimitMb: $production->memoryLimitMb,
    maxExecutionTime: $production->maxExecutionTime,
    port: $port,
    adminSocket: null,
    appRoot: $production->appRoot,
    workerWatch: $watch,
    mercurePublisherJwt: $production->mercurePublisherJwt,
    mercureSubscriberJwt: $production->mercureSubscriberJwt,
    shutdownGraceSeconds: 1,
    // This checkout's own, because worktree previews share one data root and two hubs cannot
    // hold one history file.
    mercureHistoryPath: PathNormalizer::normalize($outDir . '/caddy-data/mercure-history.db'),
);
$template = file_get_contents($appRoot . '/Caddyfile.template');
if ($template === false) {
    devServerFail('cannot read Caddyfile.template.');
}
// The server's php.ini is deploy/php.windows.ini, which loads php_ffi.dll.
$rendered = (new CaddyfileRenderer())->render($template, $settings, FfiSupply::builtIn());
if ($rendered->isFailure()) {
    devServerFail($rendered->getMessage());
}
// The production site listens on every interface. This one answers loopback alone, over both
// IPv4 and IPv6, so `localhost` connects at once and the LAN cannot reach a dev data root.
$body = preg_replace('/^:' . $port . ' \{$/m', ":{$port} {\n\tbind 127.0.0.1 [::1]", $rendered->getValue(), 1, $binds);
if (!is_string($body) || $binds !== 1) {
    devServerFail("the rendered Caddyfile has no `:{$port} {` site line to bind to loopback.");
}
$caddyfile = $outDir . '/Caddyfile';
if (file_put_contents($caddyfile, $body) === false) {
    devServerFail("cannot write {$caddyfile}.");
}

$renderIni = sprintf(
    '. %s; Initialize-TabularrPhpIni -FrankenPhpExe %s -DataDir %s -AppRoot %s | Out-Null',
    devServerQuote($appRoot . '/deploy/render-php-ini.ps1'),
    devServerQuote($frankenPhp),
    devServerQuote($outDir),
    devServerQuote($appRoot),
);
passthru(devServerPowerShell($outDir, 'render-php-ini', $renderIni), $iniExit);
if ($iniExit !== 0) {
    devServerFail("rendering php.ini failed with exit {$iniExit}.");
}

devServerStopEarlierRun($outDir, $caddyfile);

$env = getenv();
$env['PHPRC'] = $outDir . '/runtime/php';
$env['MERCURE_HUB_URL'] = $hubUrl;
$env['MERCURE_PUBLISH_ENABLED'] = '1';
$env['MERCURE_SUBSCRIBE_URL'] = '/.well-known/mercure';
// Without it Caddy opens the account's own `mercure.db`, which another install may hold open.
$env['XDG_DATA_HOME'] = $outDir . '/caddy-data';
fwrite(STDOUT, "dev-server: http://127.0.0.1:{$port}/ in worker mode" . ($watch ? ', reloading on PHP changes' : '') . "\n");
$process = proc_open(
    [$frankenPhp, 'run', '--config', $caddyfile, '--adapter', 'caddyfile'],
    [0 => STDIN, 1 => STDOUT, 2 => STDERR],
    $pipes,
    $appRoot,
    $env,
);
if (!is_resource($process)) {
    devServerFail("cannot start {$frankenPhp}.");
}
// The server outlives this process when its parent ends it alone, as a preview stop may, and it
// then answers the next preview on this port from its old worker. The watcher ends the server's
// whole tree once this process or its parent ends. The background runner is in that tree, and it
// ends itself anyway once its server is gone.
$watcher = proc_open(
    [
        'powershell', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden',
        '-File', $appRoot . '/tools/dev-server-watch.ps1',
        '-DevServer', (string) getmypid(), '-Server', (string) proc_get_status($process)['pid'],
    ],
    [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
    $watcherPipes,
);
if (!is_resource($watcher)) {
    fwrite(STDERR, "dev-server: the watcher did not start, so the server outlives this process if its parent ends it alone.\n");
}
exit(proc_close($process));

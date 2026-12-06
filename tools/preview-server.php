<?php

declare(strict_types=1);

/**
 * Runs a preview server against the main checkout's data root, for `.claude/launch.json`.
 *
 *     php tools/preview-server.php [option ...] -- <command> [argument ...]
 *
 * The server sends no request to a connection and runs no job. `--with-services` lets its pages
 * send requests, and `--with-jobs` also lets it run jobs and the background runner.
 * `--stand-in=<address:port>` holds its requests to that address, and may be repeated.
 *
 * It sets `TABULARR_DATA_DIR` to the main checkout's data root unless `--data-root` or the environment
 * names one, gives a new `--data-root` a config.json with this server's port, replaces `{main}` in the command with the main checkout, turns FFI on for a
 * command that starts PHP, runs the command with this console, and exits with its code. `tools/preview-server-core.php` holds the rules.
 */

use App\Core\Lifecycle\ServerProcessMemo;
use App\Core\Platform\HostPlatform;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/preview-server-core.php';

/** @return never */
function previewServerFail(string $message): void
{
    fwrite(STDERR, "preview-server: {$message}\n");
    exit(1);
}

$argv = $GLOBALS['argv'] ?? [];
$args = is_array($argv) ? array_values(array_filter(array_slice($argv, 1), 'is_string')) : [];
$separator = array_search('--', $args, true);
$command = $separator === false ? [] : array_slice($args, $separator + 1);
if ($command === []) {
    previewServerFail('usage: php tools/preview-server.php [option ...] -- <command> [argument ...]');
}

$appRoot = dirname(__DIR__);
$asked = PreviewServer::options(array_slice($args, 0, (int) $separator), $appRoot);
if (is_string($asked)) {
    previewServerFail($asked);
}
$dataDir = $asked['dataRoot'] !== '' ? $asked['dataRoot'] : (string) getenv('TABULARR_DATA_DIR');
$git = proc_open(
    ['git', '-C', $appRoot, 'rev-parse', '--path-format=absolute', '--git-common-dir'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
);
if (!is_resource($git)) {
    previewServerFail('cannot run git.');
}
$commonDir = (string) stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
$mainCheckout = proc_close($git) === 0 ? PreviewServer::mainCheckout($commonDir) : null;
if ($mainCheckout === null) {
    previewServerFail("{$appRoot} is not inside a git checkout.");
}

$dataRoot = PreviewServer::dataRoot(
    $dataDir,
    $mainCheckout,
    HostPlatform::current(),
    (string) getenv('HOME'),
);
$caseInsensitive = HostPlatform::current()->isWindows();
if (PreviewServer::needsExistingRoot($dataDir, $appRoot, $mainCheckout, $caseInsensitive)
    && !is_file($dataRoot . '/config.json')) {
    previewServerFail("there is no config.json at {$dataRoot}. Start the main checkout once, or set TABULARR_DATA_DIR.");
}

$privateConfig = $asked['dataRoot'] === '' || is_file($dataRoot . '/config.json') ? null : PreviewServer::privateConfig($command);
if ($privateConfig !== null) {
    if (!is_dir($dataRoot) && !mkdir($dataRoot, 0o750, true) && !is_dir($dataRoot)) {
        previewServerFail("cannot create {$dataRoot}.");
    }
    file_put_contents($dataRoot . '/config.json', json_encode($privateConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

// The server's start names its memo file, so a later server given the same process ID reads none of its answers.
$env = [
    ...getenv(),
    ...PreviewServer::environment($asked),
    'TABULARR_DATA_DIR' => $dataRoot,
    ServerProcessMemo::STARTED_ENV => ServerProcessMemo::startStamp(microtime(true)),
];
fwrite(STDERR, "preview-server: TABULARR_DATA_DIR={$dataRoot}\n");
fwrite(STDERR, 'preview-server: ' . PreviewServer::summary($asked) . "\n");

// A command that starts with `php` runs under this PHP, so PATH order cannot swap the binary.
if ($command[0] === 'php' && PHP_BINARY !== '') {
    $command[0] = PHP_BINARY;
}
$child = proc_open(PreviewServer::withFfi(PreviewServer::expand($command, $mainCheckout)), [STDIN, STDOUT, STDERR], $unused, $appRoot, $env);
if (!is_resource($child)) {
    previewServerFail('cannot start ' . $command[0] . '.');
}
exit(proc_close($child));

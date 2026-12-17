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
 *
 * On the main checkout's data root it writes `shared-copy.json`, which names the main checkout as
 * the checkout whose code owns the root's database copy, into the data root and into the folder of
 * that copy, so a data root that names the copy's folder in `db_dir` is held as the main one is. A
 * worktree's preview on either refuses to start when the copy is newer than the worktree's code, or
 * when the worktree holds a schema step that develop does not have, because only develop's steps
 * may update that copy, and `App\Core\Database\Migration\SharedCopyGuard` holds every later start
 * on such a root to the same rule.
 */

use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SharedCopyGuard;
use App\Core\Database\Migration\TrunkSchemaSteps;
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

// The main checkout's data root and the folder of its database copy name the checkout whose code
// owns the copy, so every start on that root, or on another root that names the copy's folder, a
// preview's or a script's, holds a worktree's code to the schema steps the trunk has. A preview of
// any checkout on that root writes both markers, the folder's once the folder exists. See SharedCopyGuard.
$configJson = (string) @file_get_contents($dataRoot . '/config.json');
if (PreviewServer::isMainRoot($dataRoot, $mainCheckout, HostPlatform::current(), (string) getenv('HOME'), $caseInsensitive)
    && is_file($dataRoot . '/config.json')) {
    foreach (PreviewServer::markedFolders($dataRoot, $configJson) as $markedFolder) {
        $reference = SharedCopyGuard::markerIn($markedFolder);
        if (($reference === null || !PreviewServer::samePath($reference, $mainCheckout, $caseInsensitive))
            && !SharedCopyGuard::writeMarker($markedFolder, $mainCheckout)) {
            previewServerFail('cannot write ' . SharedCopyGuard::MARKER_FILE_NAME . " in {$markedFolder}, which names the checkout whose code owns the main checkout's database copy.");
        }
    }
}

// A worktree held on that root, or on a root that names the copy's folder, fails here, before
// anything starts, for the reasons the app holds it for at every start.
$codeRoot = PreviewServer::codeRoot($command, $appRoot, $mainCheckout);
$mainPath = PreviewServer::databasePath($dataRoot, $configJson, (string) getenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE));
if (SharedCopyGuard::holds($dataRoot, $codeRoot, $mainPath)) {
    $guard = new SharedCopyGuard(new DatabaseFileInspector(null), new TrunkSchemaSteps());
    $versions = $guard->versions($mainPath);
    $refusal = $guard->refusalFor($dataRoot, $codeRoot, $mainPath, PreviewServer::databasePath($dataRoot, $configJson, ''), $versions);
    if ($refusal !== null) {
        previewServerFail($refusal);
    }
    if (!SharedCopyGuard::matches($versions)) {
        fwrite(STDERR, "preview-server: every schema step of this worktree is the trunk's, so it may bring the shared database copy up to its schema.\n");
    }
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

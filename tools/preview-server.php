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
 * A worktree's preview on the main checkout's data root refuses to start when the database copy
 * there is newer than the worktree's code, or when the worktree holds a schema step that develop
 * does not have, because only develop's steps may update that copy. Otherwise it names the steps
 * it compared in `TABULARR_SHARED_COPY_STEPS`, which `App\Core\Database\Migration\SharedCopyGuard`
 * holds the app to while it runs.
 */

use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SharedCopyGuard;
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

/**
 * What git printed for the arguments in `$checkout`, given `$input` on its standard input, or
 * null when git could not run or failed.
 *
 * The input goes through a file, because git answers each line it reads as it reads it, and a
 * pipe that this process is still writing while git's answers fill the other pipe holds both
 * processes waiting on each other.
 *
 * @param list<string> $arguments
 */
function previewServerGit(string $checkout, array $arguments, string $input = ''): ?string
{
    $inputFile = tempnam(sys_get_temp_dir(), 'preview-git-');
    if ($inputFile === false || file_put_contents($inputFile, $input) === false) {
        return null;
    }
    try {
        $git = proc_open(['git', '-C', $checkout, ...$arguments], [0 => ['file', $inputFile, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($git)) {
            return null;
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($git) === 0 ? $output : null;
    } finally {
        @unlink($inputFile);
    }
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

// A worktree's preview on the main checkout's data root may update the shared database copy only
// with the schema steps the trunk has, and never opens a copy newer than its code. The app holds
// to the steps compared here while it runs. See SharedCopyGuard.
$copyGuard = [];
$codeRoot = PreviewServer::codeRoot($command, $appRoot, $mainCheckout);
if (PreviewServer::borrowsMainRoot($dataRoot, $codeRoot, $mainCheckout, HostPlatform::current(), (string) getenv('HOME'), $caseInsensitive)) {
    $mainPath = PreviewServer::databasePath($dataRoot, (string) @file_get_contents($dataRoot . '/config.json'), (string) getenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE));
    $versions = (new SharedCopyGuard(new DatabaseFileInspector(null)))->versions($mainPath);
    if (SharedCopyGuard::isNewer($versions)) {
        previewServerFail(SharedCopyGuard::newerCopyRefusal($mainPath, $versions));
    }
    $rootDatabase = PreviewServer::databasePath($dataRoot, (string) @file_get_contents($dataRoot . '/config.json'), '');
    $ownCopy = PreviewServer::samePath($mainPath, $rootDatabase, $caseInsensitive);
    if (!$ownCopy && !SharedCopyGuard::matches($versions)) {
        previewServerFail(PreviewServer::otherDatabaseRefusal($mainPath, $dataRoot));
    }

    $trunk = null;
    foreach (PreviewServer::TRUNKS as $candidate) {
        if (previewServerGit($appRoot, ['rev-parse', '--verify', '--quiet', 'refs/heads/' . $candidate]) !== null) {
            $trunk = $candidate;
            break;
        }
    }
    if ($trunk === null) {
        previewServerFail('this repository has no ' . implode(' or ', PreviewServer::TRUNKS) . ' branch to compare the schema steps with, so a worktree preview does not start on the main checkout\'s data root.');
    }

    $stepFiles = array_map(
        static fn(string $file): ?string => PreviewServer::relativeTo($appRoot, $file, $caseInsensitive),
        SharedCopyGuard::stepFiles(),
    );
    $paths = array_values(array_filter($stepFiles, 'is_string'));
    $folders = array_values(array_unique(array_map('dirname', $paths)));
    $trunkTree = previewServerGit($appRoot, ['ls-tree', '-r', $trunk, '--', ...$folders]);
    $hashes = previewServerGit($appRoot, ['hash-object', '--stdin-paths'], implode("\n", $paths) . "\n");
    $hashLines = preg_split('/\R/', trim((string) $hashes)) ?: [];
    if ($trunkTree === null || count($hashLines) !== count($paths)) {
        previewServerFail("git could not compare this worktree's schema steps with {$trunk}'s, so a worktree preview does not start on the main checkout's data root.");
    }
    $treeBlobs = array_combine($paths, $hashLines);
    $lacking = PreviewServer::stepsTrunkLacks($stepFiles, PreviewServer::treeBlobs($trunkTree), $treeBlobs);
    if ($lacking !== []) {
        previewServerFail(SharedCopyGuard::unlandedStepsRefusal($mainPath, $versions, $lacking, $trunk));
    }

    // Another database at this code's schema is served, and the app holds it if that changes.
    $copyGuard = [SharedCopyGuard::ENV_VAR => $ownCopy ? SharedCopyGuard::fingerprint() : PreviewServer::NO_STEPS];
    if ($ownCopy) {
        fwrite(STDERR, "preview-server: every schema step of this worktree is {$trunk}'s, so it may bring the shared database copy up to its schema.\n");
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
    ...$copyGuard,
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

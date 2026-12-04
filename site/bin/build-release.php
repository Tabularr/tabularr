<?php

declare(strict_types=1);

/**
 * Builds a release tree of the site that serves on its own.
 *
 * Usage:
 *   php site/bin/build-release.php --out=DIR [--preview] [--composer=PATH] [--web-root=public_html]
 *
 * A release is cut from a clean `master` with every shot present, and `--preview` builds one
 * anyway with its reasons in `data/release.json`. A failing page check or tree check refuses
 * both. `--composer` names `composer.phar` when the PATH holds none. `--web-root` gives the web
 * root the name the host's folder has.
 */

use Site\Brand\BrandKit;
use Site\Content\ContentChecker;
use Site\Content\LinkChecker;
use Site\Content\ShotChecker;
use Site\Data\SiteData;
use Site\Release\ReleasePlan;
use Site\Release\ReleaseState;
use Site\Release\ReleaseTree;
use Site\SiteApp;

$siteRoot   = dirname(__DIR__);
$repository = dirname($siteRoot);
require $repository . '/vendor/autoload.php';

/**
 * Prints a line to standard error and stops with exit code 1.
 */
function refuse(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/**
 * Runs a command with its output on this script's own, and returns its exit code.
 *
 * @param list<string> $command
 */
function run(array $command, ?string $cwd = null): int
{
    $process = proc_open($command, [0 => ['file', 'php://stdin', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $cwd);

    return is_resource($process) ? proc_close($process) : 1;
}

/**
 * Runs git in the repository and returns its output lines, or stops when git fails.
 *
 * @param list<string> $arguments
 * @return list<string>
 */
function git(string $repository, array $arguments): array
{
    $process = proc_open(['git', '-C', $repository, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        refuse('git could not be started.');
    }
    $output = (string) stream_get_contents($pipes[1]);
    $error  = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        refuse('git ' . implode(' ', $arguments) . ' failed: ' . trim($error));
    }

    return array_values(array_filter(explode("\n", str_replace("\r", '', $output)), static fn(string $line): bool => $line !== ''));
}

/**
 * The `composer.phar` on the PATH, or a `composer` there that is a PHP script.
 */
function findComposer(): ?string
{
    $folders = explode(PATH_SEPARATOR, (string) getenv('PATH'));
    foreach (['composer.phar', 'composer'] as $name) {
        foreach ($folders as $folder) {
            $file = rtrim($folder, '/\\') . DIRECTORY_SEPARATOR . $name;
            if ($folder === '' || !is_file($file)) {
                continue;
            }
            $head = (string) file_get_contents($file, false, null, 0, 64);
            if ($name === 'composer.phar' || str_contains($head, 'php')) {
                return $file;
            }
        }
    }

    return null;
}

$options = getopt('', ['out:', 'preview', 'composer:', 'web-root:']);
$out     = is_string($options['out'] ?? null) ? rtrim($options['out'], '/\\') : '';
$webRoot = is_string($options['web-root'] ?? null) ? $options['web-root'] : 'public';
if ($out === '' || preg_match('/^[a-z_]+$/D', $webRoot) !== 1) {
    refuse('Usage: php site/bin/build-release.php --out=DIR [--preview] [--composer=PATH] [--web-root=public_html]');
}
if (file_exists($out) && (!is_dir($out) || (scandir($out) ?: []) !== ['.', '..'])) {
    refuse("{$out} already holds files. Name a new or empty folder.");
}
$composer = is_string($options['composer'] ?? null) ? $options['composer'] : findComposer();
if ($composer === null || !is_file($composer)) {
    refuse('No composer.phar was found. Name it with --composer=PATH.');
}

// The checkout: a release is cut from a clean master, and the copied folders hold no ignored file.
$changed = [
    ...git($repository, ['status', '--porcelain']),
    ...git($repository, ['status', '--porcelain', '--ignored=matching', '--', ...array_map(static fn(string $f): string => 'site/' . $f, ReleasePlan::FOLDERS), BrandKit::KIT_DIR]),
];
$state = new ReleaseState(
    git($repository, ['rev-parse', 'HEAD'])[0] ?? '',
    git($repository, ['rev-parse', '--abbrev-ref', 'HEAD'])[0] ?? '',
    array_values(array_unique($changed)),
    (new ShotChecker($siteRoot))->missing(),
);
$reasons = $state->reasons();
if ($reasons !== [] && !isset($options['preview'])) {
    refuse("This checkout cannot be released:\n  " . implode("\n  ", $reasons) . "\nPass --preview to build a tree that records these reasons.");
}

$problems = [
    ...ContentChecker::forSite($siteRoot)->check(),
    ...(new ShotChecker($siteRoot))->check(),
];
if ($problems !== []) {
    refuse("The pages have problems:\n  " . implode("\n  ", $problems));
}

// The files, then the packages, then the prepared data built from the repository's sources.
fwrite(STDERR, "Copying the site into {$out}\n");
foreach ((new ReleasePlan($siteRoot))->files() as $path => $source) {
    $target = $out . '/' . $path;
    if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0o755, true)) {
        refuse("Could not create the folder of {$target}.");
    }
    if (!copy($source, $target)) {
        refuse("Could not copy {$source} to {$target}.");
    }
}

// The logo kit's zip, built from the tracked kit and guide, so the release needs neither the
// kit's Python build nor a browser. Its entries carry the time of the commit and not the clock's,
// so two builds of one commit give the same bytes.
$committed = (int) (git($repository, ['log', '-1', '--format=%ct', 'HEAD'])[0] ?? 0);
if ($committed <= 0) {
    refuse('git did not name the time of the commit.');
}
$zip = $out . '/' . BrandKit::TREE_DIR . '/' . BrandKit::ZIP;
if (file_put_contents($zip, BrandKit::forSite($siteRoot)->zip($committed)) === false) {
    refuse("Could not write {$zip}.");
}

fwrite(STDERR, "Installing the site's packages into {$out}/vendor\n");
if (run([PHP_BINARY, $composer, 'install', '--no-dev', '--no-interaction', '--no-progress', '--working-dir=' . $out]) !== 0) {
    refuse('composer install failed in the tree.');
}

fwrite(STDERR, "Writing " . SiteData::DATA_FILE . "\n");
$dataFile = $out . '/' . SiteData::DATA_FILE;
if (!mkdir(dirname($dataFile), 0o755, true) || file_put_contents($dataFile, "<?php\n\nreturn " . var_export(SiteData::build($siteRoot), true) . ";\n") === false) {
    refuse("Could not write {$dataFile}.");
}

// The tree as built: every link lands, every file a page loads is in the web root, and no file
// names the repository.
$tree    = new ReleaseTree($out);
$data    = SiteData::load($out);
$links   = new LinkChecker(new SiteApp($out, $data), $data);
$broken  = $links->check();
$missing = $tree->missingFromWebRoot([...$links->files, ...$tree->stylesheetFiles()]);
$naming  = $tree->filesNaming($repository);
if (!is_file($out . '/vendor/autoload.php')) {
    $broken[] = 'The tree has no vendor/autoload.php.';
}
foreach ($missing as $path) {
    $broken[] = "A page loads {$path}, which the tree's public folder does not hold.";
}
foreach ($naming as $path) {
    $broken[] = "{$path} names the repository's folder.";
}
if ($broken !== []) {
    refuse("The tree at {$out} failed its checks and carries no stamp:\n  " . implode("\n  ", $broken));
}

$stamp = $state->stamp(gmdate('Y-m-d\TH:i:s\Z'));
if (file_put_contents($out . '/' . ReleaseState::STAMP_FILE, json_encode($stamp, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
    refuse('Could not write ' . ReleaseState::STAMP_FILE . '.');
}
if ($webRoot !== 'public' && !rename($out . '/public', $out . '/' . $webRoot)) {
    refuse("The web root could not be named {$webRoot}.");
}

printf(
    "%s tree of %s built at %s: %d files, %s bytes, %d links followed.\n",
    $stamp['preview'] ? 'A preview' : 'A release',
    substr($state->commit, 0, 9),
    $out,
    count($tree->files()),
    number_format($tree->bytes()),
    $links->followed,
);
foreach ($stamp['reasons'] as $reason) {
    printf("  Not a release: %s\n", $reason);
}

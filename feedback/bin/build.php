<?php

declare(strict_types=1);

/**
 * Builds the feedback website's tree, which serves on its own from its web root.
 *
 * Usage:
 *   php feedback/bin/build.php --out=DIR [--preview] [--web-root=public_html]
 *
 * A release is cut from a clean `master`, and `--preview` builds a tree anyway with its reasons in
 * `data/release.json`. `--web-root` gives the web root the name the host's folder has.
 */

use FeedbackSite\Dev\FolderMessageStore;
use FeedbackSite\FeedbackApp;
use FeedbackSite\Http\FormRequest;
use FeedbackSite\Limits\Ledger;
use FeedbackSite\Release\FeedbackTree;
use FeedbackSite\Shell;
use Site\Data\SiteData;
use Site\Release\ReleaseState;
use Site\Release\ReleaseTree;
use Site\View\SiteUrls;

$repository = dirname(__DIR__, 2);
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
 * Git's output lines.
 *
 * @param list<string> $arguments
 * @return list<string>
 */
function git(string $repository, array $arguments): array
{
    $process = proc_open(['git', '-C', $repository, ...$arguments], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        refuse('git could not be started.');
    }
    $output = (string) stream_get_contents($pipes[1]);
    if (proc_close($process) !== 0) {
        refuse('git could not read the checkout.');
    }

    return array_values(array_filter(explode("\n", str_replace("\r", '', $output)), static fn(string $line): bool => $line !== ''));
}

/**
 * Writes a file of the tree with the folders it needs.
 */
function put(string $file, string $bytes): void
{
    if ((!is_dir(dirname($file)) && !mkdir(dirname($file), 0o755, true)) || file_put_contents($file, $bytes) !== strlen($bytes)) {
        refuse("Could not write {$file}.");
    }
}

$options = getopt('', ['out:', 'preview', 'web-root:']);
$out     = is_string($options['out'] ?? null) ? rtrim($options['out'], '/\\') : '';
$webRoot = is_string($options['web-root'] ?? null) ? $options['web-root'] : 'public';
if ($out === '' || preg_match('/^[a-z_]+$/D', $webRoot) !== 1) {
    refuse('Usage: php feedback/bin/build.php --out=DIR [--preview] [--web-root=public_html]');
}
if (file_exists($out) && (!is_dir($out) || (scandir($out) ?: []) !== ['.', '..'])) {
    refuse("{$out} already holds files. Name a new or empty folder.");
}

$state = new ReleaseState(
    git($repository, ['rev-parse', 'HEAD'])[0] ?? '',
    git($repository, ['rev-parse', '--abbrev-ref', 'HEAD'])[0] ?? '',
    git($repository, ['status', '--porcelain']),
    [],
);
if ($state->reasons() !== [] && !isset($options['preview'])) {
    refuse("This checkout cannot be released:\n  " . implode("\n  ", $state->reasons()) . "\nPass --preview to build a tree that records these reasons.");
}

foreach ((new FeedbackTree($repository))->files() as $path => $source) {
    $bytes = is_file($source) ? file_get_contents($source) : false;
    put($out . '/' . $path, $bytes === false ? refuse("{$source} is missing.") : $bytes);
}
$site = SiteData::load($repository . '/site');
$data = ['sections' => $site->menu()->openSections(), 'presets' => $site->presetsAreLive()];
put($out . '/' . Shell::DATA_FILE, "<?php\n\nreturn " . var_export($data, true) . ";\n");

// The tree as built: each page renders, every file a page loads is in the web root, and no file
// names the repository.
$problems = [];
$loaded   = [];
$ledger   = $out . '/state';
$app      = new FeedbackApp(new Shell($out . '/site/templates', $out . '/templates', Shell::load($out), new SiteUrls(SiteUrls::FEEDBACK)), new Ledger($ledger), new FolderMessageStore($out . '/messages'), time());
foreach (['/' => 200, '/sent' => 200, '/nothing-here' => 404] as $path => $status) {
    $answer = $app->handle(new FormRequest('GET', $path));
    if ($answer->status !== $status) {
        $problems[] = "{$path} answers {$answer->status}.";
    }
    preg_match_all('~\s(?:href|src)="(/(?:assets/|favicon)[^"#?]*)"~', $answer->body, $found);
    array_push($loaded, ...$found[1]);
}
array_map(unlink(...), glob($ledger . '/*') ?: []);
rmdir($ledger);

$tree = new ReleaseTree($out);
foreach ($tree->missingFromWebRoot([...$loaded, ...$tree->stylesheetFiles()]) as $path) {
    $problems[] = "A page loads {$path}, which the tree's web root does not hold.";
}
foreach ($tree->filesNaming($repository) as $path) {
    $problems[] = "{$path} names the repository's folder.";
}
if ($problems !== []) {
    refuse("The tree at {$out} failed its checks and carries no stamp:\n  " . implode("\n  ", $problems));
}
put($out . '/' . ReleaseState::STAMP_FILE, json_encode($state->stamp(gmdate('Y-m-d\TH:i:s\Z')), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
if ($webRoot !== 'public' && !rename($out . '/public', $out . '/' . $webRoot)) {
    refuse("The web root could not be named {$webRoot}.");
}

printf("%s tree of %s built at %s: %d files.\n", $state->reasons() !== [] ? 'A preview' : 'A release', substr($state->commit, 0, 9), $out, count($tree->files()));
foreach ($state->reasons() as $reason) {
    printf("  Not a release: %s\n", $reason);
}

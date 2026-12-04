<?php

declare(strict_types=1);

/**
 * Lists every website page and topic doc whose `covers` a branch's change matches.
 *
 * Usage:
 *   php tools/docs-affected.php <base> [<head>] [--repo=DIR] [--json]
 *
 * The change runs from the merge base of `<base>` and `<head>` to `<head>`, which defaults to
 * `HEAD`. A changed path matches a covered path, and a changed entry of
 * `site/data/app-names.json`, a changed task of `site/data/tasks.json`, a changed task class
 * or a changed path of `api/openapi.json` matches a covered id. A base with no `tasks.json`
 * lists no task, because adding the file changes no task.
 * `tools/gate.php land` runs it before it waits for its turn. `--repo` reads another repository,
 * which the tool's own test uses.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Site\Content\AffectedDocs;
use Site\Content\AppNames;
use Site\Content\TaskCatalog;

/**
 * Runs git in the repository and returns its output, or null when its exit code is not one
 * of `$success`.
 *
 * @param list<string> $arguments
 * @param list<int> $success
 */
function docs_affected_git(string $repository, array $arguments, array $success = [0]): ?string
{
    $process = proc_open(['git', '-C', $repository, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return null;
    }
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return in_array(proc_close($process), $success, true) ? $out : null;
}

/**
 * Reads files of a commit with one git, where one for each would take fifteen seconds.
 *
 * @param list<string> $paths
 * @return array<string, string>
 */
function docs_affected_read(string $repository, string $commit, array $paths): array
{
    $names = tmpfile();
    $out = tmpfile();
    if ($paths === [] || $names === false || $out === false) {
        return [];
    }
    fwrite($names, implode("\n", array_map(static fn(string $path): string => $commit . ':' . $path, $paths)) . "\n");
    rewind($names);
    $process = proc_open(['git', '-C', $repository, 'cat-file', '--batch'], [0 => $names, 1 => $out, 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return [];
    }
    stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    proc_close($process);
    rewind($out);
    $texts = [];
    foreach ($paths as $path) {
        $header = explode(' ', trim((string) fgets($out)));
        if (($header[1] ?? '') !== 'blob') {
            continue;
        }
        $length = (int) ($header[2] ?? 0);
        $texts[$path] = $length === 0 ? '' : (string) stream_get_contents($out, $length);
        fgets($out);
    }

    return $texts;
}

/**
 * Stops with a message on standard error.
 */
function docs_affected_fail(string $message, int $exit): never
{
    fwrite(STDERR, 'docs-affected: ' . $message . "\n");
    exit($exit);
}

$arguments  = array_slice($argv, 1);
$repository = dirname(__DIR__);
$json       = false;
$refs       = [];
foreach ($arguments as $argument) {
    if ($argument === '--json') {
        $json = true;
    } elseif (str_starts_with($argument, '--repo=')) {
        $repository = substr($argument, strlen('--repo='));
    } elseif ($argument === '--help' || $argument === '-h' || str_starts_with($argument, '-')) {
        docs_affected_fail('usage: php tools/docs-affected.php <base> [<head>] [--repo=DIR] [--json]', 2);
    } else {
        $refs[] = $argument;
    }
}
if ($refs === [] || count($refs) > 2) {
    docs_affected_fail('usage: php tools/docs-affected.php <base> [<head>] [--repo=DIR] [--json]', 2);
}

$head = trim((string) docs_affected_git($repository, ['rev-parse', '--verify', ($refs[1] ?? 'HEAD') . '^{commit}']));
$base = $head === '' ? '' : trim((string) docs_affected_git($repository, ['merge-base', $refs[0], $head]));
if ($head === '' || $base === '') {
    docs_affected_fail('git could not resolve ' . implode(' and ', $refs) . ' in ' . $repository, 1);
}

$diff = docs_affected_git($repository, ['diff', '--name-only', '--no-renames', $base, $head]);
// git grep exits 1 when no document matches, which is an empty list rather than a failure.
$list = docs_affected_git($repository, ['grep', '-l', '-E', '^covers:|\{(setting|task|page):', $head, '--', ...AffectedDocs::SOURCES], [0, 1]);
if ($diff === null || $list === null) {
    docs_affected_fail('git could not list the change from ' . $base . ' to ' . $head, 1);
}
$changedPaths = array_values(array_filter(explode("\n", str_replace("\r", '', $diff))));

$docs  = [];
$paths = array_map(static fn(string $match): string => substr($match, strlen($head) + 1), array_filter(explode("\n", str_replace("\r", '', $list))));
$paths = array_values(array_filter($paths, static fn(string $path): bool => str_ends_with($path, '.md')));
foreach (docs_affected_read($repository, $head, $paths) as $path => $text) {
    $covers = AffectedDocs::coversOf($text);
    if ($covers !== []) {
        $docs[$path] = $covers;
    }
}

$show       = static fn(string $commit, string $path): string => (string) docs_affected_git($repository, ['show', $commit . ':' . $path]);
$names      = AppNames::fromJson($show($head, 'site/' . AppNames::FILE));
$tasks      = TaskCatalog::fromJson($show($head, 'site/' . TaskCatalog::FILE));
$tasksThen  = $show($base, 'site/' . TaskCatalog::FILE);
$changedIds = array_values(array_unique([
    ...$names->changedIds(AppNames::fromJson($show($base, 'site/' . AppNames::FILE))),
    ...($tasksThen === '' ? [] : $tasks->changedIds(TaskCatalog::fromJson($tasksThen))),
    ...$tasks->idsOfClassFiles($changedPaths),
    ...AffectedDocs::changedRoutes($show($base, 'api/openapi.json'), $show($head, 'api/openapi.json')),
]));

$affected = AffectedDocs::find($docs, $changedPaths, $changedIds);
if ($json) {
    echo json_encode(['base' => $base, 'head' => $head, 'affected' => $affected], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    exit(0);
}

if ($affected === []) {
    echo 'No page or topic doc covers the change from ', substr($base, 0, 9), ' to ', substr($head, 0, 9), ".\n";
    exit(0);
}

echo 'Pages and topic docs the change from ', substr($base, 0, 9), ' to ', substr($head, 0, 9), " covers:\n";
foreach ($affected as $doc) {
    echo '  ', $doc['doc'], $doc['edited'] ? '  (edited)' : '', "\n";
    echo '      ', implode(', ', $doc['because']), "\n";
}

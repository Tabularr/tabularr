<?php

declare(strict_types=1);

/**
 * Adds the headings of the website's pages to `tools/published-headings.json`.
 *
 * Usage:
 *   php tools/published-headings.php              add those of the pages here, which are about to be published
 *   php tools/published-headings.php <commit>...  add those of the pages as each commit holds them
 *
 * It takes no heading out, because a link to a published one can be anywhere. docs/VERSIONING.md
 * "Publishing a version" says when it runs.
 */

require_once __DIR__ . '/published-headings-core.php';

$root = dirname(__DIR__);
$record = is_file(PublishedHeadings::PATH) ? PublishedHeadings::read() : [];
$before = array_sum(array_map(count(...), $record));
$commits = array_slice($argv, 1);
$git = static function (string ...$command) use ($root): string {
    $process = proc_open(['git', '-C', $root, ...array_values($command)], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    $output = is_resource($process) ? (string) stream_get_contents($pipes[1]) : '';
    if (!is_resource($process) || proc_close($process) !== 0) {
        fwrite(STDERR, 'git ' . implode(' ', $command) . " failed, so nothing was written.\n");
        exit(1);
    }

    return $output;
};

if ($commits === []) {
    $record = PublishedHeadings::with($record, PublishedHeadings::pagesOf(str_replace('\\', '/', $root) . '/site/content'));
}
$read = [];
foreach ($commits as $commit) {
    $folders = array_map(static fn(string $section): string => 'site/content/' . $section, PublishedHeadings::SECTIONS);
    foreach (explode("\0", rtrim($git('ls-tree', '-r', '-z', $commit, '--', ...$folders), "\0")) as $entry) {
        // A page that several commits hold alike is read once.
        if (preg_match('~^\d+ blob ([0-9a-f]+)\tsite/content/(.+\.md)$~', $entry, $m) === 1 && !isset($read[$m[1] . $m[2]])) {
            $read[$m[1] . $m[2]] = true;
            $record = PublishedHeadings::with($record, [$m[2] => $git('cat-file', 'blob', $m[1])]);
        }
    }
}

PublishedHeadings::write($record);
$after = array_sum(array_map(count(...), $record));
echo 'The record holds ', $after, ' headings of ', count($record), ' pages, ', $after - $before, " more than before.\n";

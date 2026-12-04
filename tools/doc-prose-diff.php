<?php

declare(strict_types=1);

/**
 * The guard on a document sweep: the rewrite changed nothing a tool reads.
 *
 *     php tools/doc-prose-diff.php <base-ref> [path ...]
 *
 * For every `.md` file that differs between the base ref and the working tree it requires
 * the headings, the fenced code blocks, the tables, the HTML marker regions, the link
 * targets and the status line to be identical in order. Those are what code, tests and
 * other documents cite by their exact text: `PhpstanRuleInventoryTest` reads a rules index
 * by heading and `ChangelogFormatTest` reads `COMMIT_GUIDELINES.md` by its markers.
 *
 * An inline code span that the rewrite dropped is listed rather than failed, so the report
 * shows that no cited identifier vanished by accident.
 *
 * A prose sweep rewrites a document whole, so a changed heading or a changed table cell
 * riding along inside one is the failure a reviewer cannot see. This is the check that
 * makes the diff reviewable for prose alone. A rewrite that deletes an invariant is the
 * failure it cannot catch.
 *
 * Exit codes: 0 the change is prose only, 1 something a tool reads moved, 2 the tool could
 * not do its job.
 *
 * The paths narrow the comparison to one directory or one document, which is how a sweep
 * session works. The tool resolves the repository from its own location, so a worktree
 * always measures itself. A document added or deleted since the base ref is reported
 * rather than compared, because a prose sweep does neither.
 *
 * The comparison lives in tools/doc-prose.php so `DocProseDiffTest` reads the code this
 * script runs.
 */

require_once __DIR__ . '/doc-prose.php';

exit(doc_prose_diff_main(array_slice($argv, 1)));

/**
 * Runs the check and prints the report.
 *
 * @param list<string> $args
 */
function doc_prose_diff_main(array $args): int
{
    $root = dirname(__DIR__);

    if ($args === [] || in_array($args[0], ['-h', '--help', 'help'], true)) {
        fwrite(STDOUT, "usage: php tools/doc-prose-diff.php <base-ref> [path ...]\n");

        return $args === [] ? 2 : 0;
    }

    $ref = $args[0];
    $paths = array_slice($args, 1);

    if (doc_prose_diff_git($root, ['rev-parse', '--verify', '--quiet', $ref . '^{commit}'], $out) !== 0) {
        fwrite(STDERR, sprintf("doc-prose-diff: \"%s\" is not a commit in this tree.\n", $ref));

        return 2;
    }

    $entries = doc_prose_diff_changed_files($root, $ref, $paths);

    if ($entries === null) {
        fwrite(STDERR, "doc-prose-diff: git could not list the changed documents.\n");

        return 2;
    }

    $checked = 0;
    $failed = 0;
    $report = '';
    $notes = '';

    foreach ($entries as $path => $status) {
        if ($status !== 'M') {
            $report .= sprintf("%s\n  %s\n", $path, $status === 'A'
                ? 'added since the base ref, and a prose sweep adds no document'
                : 'deleted since the base ref, and a prose sweep deletes no document');
            continue;
        }

        $before = doc_prose_diff_blob($root, $ref, $path);
        $after = @file_get_contents($root . '/' . $path);

        if ($before === null || $after === false) {
            fwrite(STDERR, sprintf("doc-prose-diff: could not read both versions of %s.\n", $path));

            return 2;
        }

        $before = str_replace("\r\n", "\n", $before);
        $after = str_replace("\r\n", "\n", $after);

        try {
            $problems = DocProse::compare($before, $after);
            $removed = DocProse::removedCodeSpans($before, $after);
        } catch (DocProseParseError $error) {
            fwrite(STDERR, sprintf("doc-prose-diff: %s does not parse: %s\n", $path, $error->getMessage()));

            return 2;
        }

        $checked++;

        if ($removed !== []) {
            $notes .= sprintf("%s\n  code spans no longer present: %s\n", $path, implode(', ', $removed));
        }

        if ($problems === []) {
            continue;
        }

        $failed++;
        $report .= $path . "\n";

        foreach ($problems as $problem) {
            $report .= '  ' . $problem . "\n";
        }
    }

    if ($notes !== '') {
        fwrite(STDOUT, $notes . "\n");
    }

    if ($report !== '') {
        fwrite(STDOUT, $report . "\n");
    }

    fwrite(STDOUT, sprintf(
        "%d document(s) compared against %s, %d with changes outside the prose.\n",
        $checked,
        $ref,
        $failed,
    ));

    return $failed === 0 ? 0 : 1;
}

/**
 * Lists the changed documents with their status letter.
 *
 * Untracked files count as added, because a sweep that writes a new document must say so
 * rather than have it pass unseen. A file added or deleted is reported by the caller and
 * never compared, so neither counts as a failure.
 *
 * @param list<string> $paths
 * @return array<string, string>|null the paths, or null when git failed
 */
function doc_prose_diff_changed_files(string $root, string $ref, array $paths): ?array
{
    $argv = array_merge(['diff', '--name-status', '--no-renames', $ref, '--'], $paths);

    if (doc_prose_diff_git($root, $argv, $lines) !== 0) {
        return null;
    }

    $entries = [];

    foreach ($lines as $line) {
        $parts = preg_split('~\t~', trim($line));

        if ($parts === false || count($parts) < 2) {
            continue;
        }

        $path = $parts[count($parts) - 1];

        if (doc_prose_diff_is_document($path)) {
            $entries[$path] = strtoupper(substr($parts[0], 0, 1));
        }
    }

    $argv = array_merge(['ls-files', '--others', '--exclude-standard', '--'], $paths);

    if (doc_prose_diff_git($root, $argv, $untracked) !== 0) {
        return null;
    }

    foreach ($untracked as $path) {
        $path = trim($path);

        if ($path !== '' && doc_prose_diff_is_document($path)) {
            $entries[$path] = 'A';
        }
    }

    ksort($entries);

    return $entries;
}

/**
 * Says whether one path is a document this guard reads.
 */
function doc_prose_diff_is_document(string $path): bool
{
    return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'md';
}

/**
 * Reads one document as it stands at the base ref, byte for byte.
 *
 * Not through {@see doc_prose_diff_git()}: `exec()` hands back lines with their trailing
 * whitespace trimmed, and a table cell or a fenced line that ends in a space would then
 * differ from a working tree that only had its prose rewritten.
 */
function doc_prose_diff_blob(string $root, string $ref, string $path): ?string
{
    if (doc_prose_diff_git_raw($root, ['show', $ref . ':' . $path], $bytes) !== 0) {
        return null;
    }

    return $bytes;
}

/**
 * Runs git inside the tree this script belongs to.
 *
 * @param list<string> $argv
 * @param list<string>|null $output
 */
function doc_prose_diff_git(string $root, array $argv, ?array &$output): int
{
    $command = 'git -C ' . escapeshellarg($root);

    foreach ($argv as $argument) {
        $command .= ' ' . escapeshellarg($argument);
    }

    $lines = [];
    $status = 0;
    exec($command . ' 2>' . (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null'), $lines, $status);
    $output = $lines;

    return $status;
}

/**
 * Runs git inside the tree this script belongs to and hands back stdout unchanged.
 *
 * An argument vector rather than a command string, so no shell reads a path. Stderr goes
 * to the null device, which also keeps a long message on that channel from filling its
 * pipe while stdout is still being read.
 *
 * @param list<string> $argv
 */
function doc_prose_diff_git_raw(string $root, array $argv, ?string &$output): int
{
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $descriptors = [1 => ['pipe', 'w'], 2 => ['file', $null, 'w']];
    $pipes = [];
    $process = proc_open(array_merge(['git', '-C', $root], $argv), $descriptors, $pipes);

    if (!is_resource($process)) {
        $output = null;

        return 2;
    }

    $bytes = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    $output = $bytes === false ? null : $bytes;

    return $output === null ? 2 : $status;
}

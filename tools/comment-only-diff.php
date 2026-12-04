<?php

declare(strict_types=1);

/**
 * The guard on a comment sweep: the rewrite changed no code.
 *
 *     php tools/comment-only-diff.php <base-ref> [path ...]
 *
 * For every `.php`, `.js` and `.mjs` file that differs between the base ref and the
 * working tree it tokenizes both versions, drops comments and whitespace, and requires the
 * remaining token streams to be identical. It also requires the multiset of docblock tag
 * lines and of tool-read markers to be identical, since those are read by PHPStan and by
 * the repository's own guard tests rather than by a person.
 *
 * A `.css` file is compared with its comments stripped and the rest byte for byte. A
 * script, packaging or Rust file is compared one whole line at a time: comment lines are
 * dropped and every other line, trailing comments included, must be identical in order.
 *
 * JavaScript is tokenized by tools/js-tokens.mjs, so a `.js` file and a `.php` file that
 * holds a script block both need Node. Node absent is exit 2 and never a pass. A `.js` and
 * a `.mjs` file also have the multiset of their JSDoc tag lines compared, because
 * TypeScript checks the modules from those tags and a deleted tag moves no token.
 *
 * A sweep touches over a thousand files, so a code change riding along inside one is the
 * one failure a reviewer cannot see. This is the check that makes the diff reviewable for
 * prose alone. A rewrite that deletes an invariant is the failure it cannot catch.
 *
 * Exit codes: 0 the change is comments only, 1 something outside the comments moved,
 * 2 the tool could not do its job.
 *
 * The paths narrow the comparison to one directory, which is how a sweep session works.
 * The tool resolves the repository from its own location, so a worktree always measures
 * itself. A source file added or deleted since the base ref is reported rather than
 * compared, because a comment sweep does neither.
 *
 * The comparison lives in tools/comment-diff.php so `CommentOnlyDiffTest` reads the code
 * this script runs.
 */

require_once __DIR__ . '/comment-diff.php';

exit(comment_only_diff_main(array_slice($argv, 1)));

/**
 * Runs the check and prints the report.
 *
 * @param list<string> $args
 */
function comment_only_diff_main(array $args): int
{
    $root = dirname(__DIR__);

    if ($args === [] || in_array($args[0], ['-h', '--help', 'help'], true)) {
        fwrite(STDOUT, "usage: php tools/comment-only-diff.php <base-ref> [path ...]\n");

        return $args === [] ? 2 : 0;
    }

    $ref = $args[0];
    $paths = array_slice($args, 1);

    if (comment_only_diff_git($root, ['rev-parse', '--verify', '--quiet', $ref . '^{commit}'], $out) !== 0) {
        fwrite(STDERR, sprintf("comment-only-diff: \"%s\" is not a commit in this tree.\n", $ref));

        return 2;
    }

    $entries = comment_only_diff_changed_files($root, $ref, $paths);

    if ($entries === null) {
        fwrite(STDERR, "comment-only-diff: git could not list the changed files.\n");

        return 2;
    }

    $checked = 0;
    $failed = 0;
    $report = '';

    foreach ($entries as $path => [$status, $comparator]) {
        if ($status !== 'M') {
            $failed++;
            $report .= sprintf("%s\n  %s\n", $path, $status === 'A'
                ? 'added since the base ref, and a comment sweep adds no source file'
                : 'deleted since the base ref, and a comment sweep deletes no source file');
            continue;
        }

        $before = comment_only_diff_blob($root, $ref, $path);
        $after = @file_get_contents($root . '/' . $path);

        if ($before === null || $after === false) {
            fwrite(STDERR, sprintf("comment-only-diff: could not read both versions of %s.\n", $path));

            return 2;
        }

        try {
            $problems = comment_only_diff_compare(
                $comparator,
                str_replace("\r\n", "\n", $before),
                str_replace("\r\n", "\n", $after),
            );
        } catch (CommentDiffParseError $error) {
            fwrite(STDERR, sprintf("comment-only-diff: %s does not parse: %s\n", $path, $error->getMessage()));

            return 2;
        } catch (CommentDiffToolError $error) {
            fwrite(STDERR, sprintf("comment-only-diff: %s could not be compared: %s\n", $path, $error->getMessage()));

            return 2;
        }

        $checked++;

        if ($problems === []) {
            continue;
        }

        $failed++;
        $report .= $path . "\n";

        foreach ($problems as $problem) {
            $report .= '  ' . $problem . "\n";
        }
    }

    if ($report !== '') {
        fwrite(STDOUT, $report . "\n");
    }

    fwrite(STDOUT, sprintf(
        "%d file(s) compared against %s, %d with changes outside the comments.\n",
        $checked,
        $ref,
        $failed,
    ));

    return $failed === 0 ? 0 : 1;
}

/**
 * Compares one file's two versions the way the comparator names.
 *
 * @return list<string>
 * @throws CommentDiffParseError
 * @throws CommentDiffToolError
 */
function comment_only_diff_compare(string $comparator, string $before, string $after): array
{
    if (str_starts_with($comparator, 'lines:')) {
        return CommentDiff::compareLines($before, $after, substr($comparator, strlen('lines:')));
    }

    return match ($comparator) {
        'php' => CommentDiff::compare($before, $after),
        'stylesheet' => CommentDiff::compareStyleSheet($before, $after),
        default => CommentDiff::compareJavaScript($before, $after),
    };
}

/**
 * Returns a path's lowercased extension.
 */
function comment_only_diff_extension(string $path): string
{
    return strtolower(pathinfo($path, PATHINFO_EXTENSION));
}

/**
 * Names the comparison one path takes, or null when the guard does not read the file.
 *
 * An extension-less file under `deploy/` is read as a shell script when its first line is
 * a shebang, which is the only way a packaging script without a suffix says what it is.
 */
function comment_only_diff_comparator(string $root, string $ref, string $path): ?string
{
    $extension = comment_only_diff_extension($path);

    if ($extension === 'php') {
        return 'php';
    }

    if ($extension === 'js' || $extension === 'mjs') {
        return 'javascript';
    }

    if ($extension === 'css') {
        return 'stylesheet';
    }

    $language = CommentDiff::lineLanguage($path);

    if ($language !== null) {
        return 'lines:' . $language;
    }

    if ($extension === '' && str_starts_with($path, 'deploy/') && comment_only_diff_has_shebang($root, $ref, $path)) {
        return 'lines:sh';
    }

    return null;
}

/**
 * Says whether a file's first line is a shebang, in the working tree or at the base ref.
 *
 * A file deleted since the base ref has no working-tree copy, and it is still one the
 * guard has to report rather than pass over unseen.
 */
function comment_only_diff_has_shebang(string $root, string $ref, string $path): bool
{
    $bytes = @file_get_contents($root . '/' . $path, false, null, 0, 2);

    if ($bytes === false || $bytes === '') {
        $bytes = substr((string) comment_only_diff_blob($root, $ref, $path), 0, 2);
    }

    return $bytes === '#!';
}

/**
 * Lists the changed source files with their status letter and their comparison.
 *
 * Untracked files count as added, because a sweep that writes a new file must say so
 * rather than have it pass unseen.
 *
 * @param list<string> $paths
 * @return array<string, array{0: string, 1: string}>|null the paths, or null when git failed
 */
function comment_only_diff_changed_files(string $root, string $ref, array $paths): ?array
{
    $argv = array_merge(['diff', '--name-status', '--no-renames', $ref, '--'], $paths);

    if (comment_only_diff_git($root, $argv, $lines) !== 0) {
        return null;
    }

    $entries = [];

    foreach ($lines as $line) {
        $parts = preg_split('~\t~', trim($line));

        if ($parts === false || count($parts) < 2) {
            continue;
        }

        $path = $parts[count($parts) - 1];
        $comparator = comment_only_diff_comparator($root, $ref, $path);

        if ($comparator !== null) {
            $entries[$path] = [strtoupper(substr($parts[0], 0, 1)), $comparator];
        }
    }

    $argv = array_merge(['ls-files', '--others', '--exclude-standard', '--'], $paths);

    if (comment_only_diff_git($root, $argv, $untracked) !== 0) {
        return null;
    }

    foreach ($untracked as $path) {
        $path = trim($path);
        $comparator = $path === '' ? null : comment_only_diff_comparator($root, $ref, $path);

        if ($comparator !== null) {
            $entries[$path] = ['A', $comparator];
        }
    }

    ksort($entries);

    return $entries;
}

/**
 * Reads one file as it stands at the base ref, byte for byte.
 *
 * Not through {@see comment_only_diff_git()}: `exec()` hands back lines with their
 * trailing whitespace trimmed. A trailing space inside a double-quoted string that
 * carries an interpolation belongs to a `T_ENCAPSED_AND_WHITESPACE` token, so losing it
 * makes the base version differ from a working tree that only had its comments rewritten,
 * and the guard reports a code change that is not there.
 */
function comment_only_diff_blob(string $root, string $ref, string $path): ?string
{
    if (comment_only_diff_git_raw($root, ['show', $ref . ':' . $path], $bytes) !== 0) {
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
function comment_only_diff_git(string $root, array $argv, ?array &$output): int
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
 * to the null device, as it does for {@see comment_only_diff_git()}, which also keeps a
 * long message on that channel from filling its pipe while stdout is still being read.
 *
 * @param list<string> $argv
 */
function comment_only_diff_git_raw(string $root, array $argv, ?string &$output): int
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

<?php

declare(strict_types=1);

/**
 * Removes from a staged payload every path `.gitattributes` marks `export-ignore`.
 *
 * Usage: prune-export-ignore.php --source=<repository root> --stage=<staged app root> [--check]
 *
 * `.gitattributes` is the one list of what never leaves the repository, and `git archive`
 * honors it. A package stage copies the working tree rather than archiving it, so this applies
 * the same list to the stage. `--check` removes nothing and fails when the stage carries a
 * marked path. Without it the script removes each one and then runs the same check.
 *
 * Patterns follow `.gitattributes`. A pattern with a slash is anchored at the root, and one
 * without matches a name at any depth. A marked folder leaves with everything inside it. A
 * pattern this script cannot read the way git does, such as `**`, a trailing slash or an
 * unset `-export-ignore`, stops it with exit 2, because guessing would ship what git leaves
 * out. Options are named because FrankenPHP 1.13.0's `php-cli` shifts `$argv` by one.
 *
 * Exit codes: 0 clean, 1 the stage carries a marked path, 2 a usage or pattern error. Every
 * line goes to stderr, because stage-payload.sh keeps stdout for its `key=value` output.
 */

/** @param list<string> $arguments */
function exportIgnoreOption(array $arguments, string $name): ?string
{
    foreach ($arguments as $argument) {
        if (str_starts_with($argument, '--' . $name . '=')) {
            return substr($argument, strlen($name) + 3);
        }
    }

    return null;
}

function exportIgnoreSay(string $line): void
{
    fwrite(STDERR, '[prune-export-ignore] ' . $line . "\n");
}

function exportIgnoreFail(string $message): never
{
    exportIgnoreSay('error: ' . $message);
    exit(2);
}

/**
 * The `export-ignore` patterns of a `.gitattributes` file, with a leading slash removed.
 *
 * @return list<array{pattern: string, anchored: bool}>
 */
function exportIgnorePatterns(string $attributesPath): array
{
    $lines = file($attributesPath, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        exportIgnoreFail('cannot read ' . $attributesPath);
    }

    $patterns = [];
    foreach ($lines as $number => $line) {
        $fields = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY);
        if ($fields === false || $fields === [] || str_starts_with($fields[0], '#')) {
            continue;
        }

        $pattern = array_shift($fields);
        $where = sprintf('%s line %d', basename($attributesPath), $number + 1);
        foreach ($fields as $attribute) {
            if (in_array($attribute, ['-export-ignore', '!export-ignore'], true) || str_starts_with($attribute, 'export-ignore=')) {
                exportIgnoreFail($where . ' sets ' . $attribute . ', which this script does not apply');
            }
        }
        if (!in_array('export-ignore', $fields, true)) {
            continue;
        }

        if (str_starts_with($pattern, '"') || str_contains($pattern, '**') || str_ends_with($pattern, '/')) {
            exportIgnoreFail($where . ' has the pattern ' . $pattern . ', which this script does not match the way git does');
        }

        $anchored = str_contains($pattern, '/');
        $patterns[] = ['pattern' => ltrim($pattern, '/'), 'anchored' => $anchored];
    }

    return $patterns;
}

/** @param list<array{pattern: string, anchored: bool}> $patterns */
function exportIgnoreMatches(array $patterns, string $relativePath): bool
{
    foreach ($patterns as $rule) {
        $subject = $rule['anchored'] ? $relativePath : basename($relativePath);
        if (fnmatch($rule['pattern'], $subject, FNM_PATHNAME)) {
            return true;
        }
    }

    return false;
}

/**
 * The marked paths under $root, relative to it. A marked folder is listed and not entered.
 *
 * @param list<array{pattern: string, anchored: bool}> $patterns
 * @return list<string>
 */
function exportIgnoreCarried(array $patterns, string $root, string $relativeDirectory = ''): array
{
    $directory = $relativeDirectory === '' ? $root : $root . '/' . $relativeDirectory;
    $entries = scandir($directory);
    if ($entries === false) {
        exportIgnoreFail('cannot list ' . $directory);
    }

    $carried = [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $relativePath = $relativeDirectory === '' ? $entry : $relativeDirectory . '/' . $entry;
        if (exportIgnoreMatches($patterns, $relativePath)) {
            $carried[] = $relativePath;
            continue;
        }

        $absolutePath = $root . '/' . $relativePath;
        if (is_dir($absolutePath) && !is_link($absolutePath)) {
            array_push($carried, ...exportIgnoreCarried($patterns, $root, $relativePath));
        }
    }

    return $carried;
}

function exportIgnoreRemove(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                exportIgnoreRemove($path . '/' . $entry);
            }
        }
        if (!rmdir($path)) {
            exportIgnoreFail('cannot remove ' . $path);
        }

        return;
    }

    if (!unlink($path)) {
        exportIgnoreFail('cannot remove ' . $path);
    }
}

$arguments = array_values(array_map('strval', $argv));
$source = exportIgnoreOption($arguments, 'source');
$stage = exportIgnoreOption($arguments, 'stage');
$checkOnly = in_array('--check', $arguments, true);
if ($source === null || $stage === null) {
    exportIgnoreFail('usage: prune-export-ignore.php --source=<repository root> --stage=<staged app root> [--check]');
}

$stage = rtrim(str_replace('\\', '/', $stage), '/');
if (!is_dir($stage)) {
    exportIgnoreFail('no staged tree at ' . $stage);
}

$patterns = exportIgnorePatterns(rtrim($source, '/\\') . '/.gitattributes');
if ($patterns === []) {
    exportIgnoreFail('.gitattributes marks nothing export-ignore, so this check would inspect nothing');
}

if (!$checkOnly) {
    foreach (exportIgnoreCarried($patterns, $stage) as $relativePath) {
        exportIgnoreRemove($stage . '/' . $relativePath);
        exportIgnoreSay('removed ' . $relativePath);
    }
}

$carried = exportIgnoreCarried($patterns, $stage);
if ($carried !== []) {
    foreach ($carried as $relativePath) {
        exportIgnoreSay('the stage carries ' . $relativePath . ', which .gitattributes marks export-ignore');
    }
    exit(1);
}

exportIgnoreSay(sprintf('no export-ignore path in the stage, %d patterns checked', count($patterns)));
exit(0);

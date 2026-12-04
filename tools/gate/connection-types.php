<?php

declare(strict_types=1);

/**
 * Prints, as a JSON list, the connection types that the modules in `ConnectionsDefinitions::MODULES` declare.
 *
 * `php tools/gate/connection-types.php <tree>` reads the tree's own files, and
 * `php tools/gate/connection-types.php <tree> <commit> <folder>` reads the files the commit holds,
 * which it copies into the folder as it loads each class. The tree's `vendor/` serves both, because
 * a module's descriptors use only Tabularr's own classes and PHP's.
 *
 * The check runs this in a process of its own for the tree and for the merge base, because one PHP
 * process cannot load two versions of a class. docs/MERGE_GATES.md "A session's check" says why
 * the check wants the types.
 */

[, $tree, $commit, $folder] = $argv + [null, null, null, null];
if (!is_string($tree) || !is_file($tree . '/vendor/autoload.php')) {
    fwrite(STDERR, "The tree has no vendor/autoload.php, so its classes cannot be loaded. Run composer install in it.\n");
    exit(2);
}
require $tree . '/vendor/autoload.php';

if (is_string($commit)) {
    if (!is_string($folder)) {
        fwrite(STDERR, "A commit needs a folder to copy its files into.\n");
        exit(2);
    }
    $git = proc_open(['git', 'cat-file', '--batch'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $tree);
    if (!is_resource($git)) {
        fwrite(STDERR, "git cat-file could not be started.\n");
        exit(2);
    }
    [$ask, $answer] = $pipes;
    // Prepended, so a class the commit holds is loaded from the commit before Composer loads the tree's.
    spl_autoload_register(static function (string $class) use ($commit, $folder, $ask, $answer): void {
        if (!str_starts_with($class, 'App\\')) {
            return;
        }
        $path = 'src/' . strtr(substr($class, 4), '\\', '/') . '.php';
        fwrite($ask, $commit . ':' . $path . "\n");
        $header = (string) fgets($answer);
        if (preg_match('/^\S+ blob (\d+)$/', rtrim($header), $match) !== 1) {
            // The commit has no such file, so Composer looks for it in the tree.
            return;
        }
        $text = '';
        $left = (int) $match[1];
        while ($left > 0 && !feof($answer)) {
            $part = (string) fread($answer, $left);
            $text .= $part;
            $left -= strlen($part);
        }
        fgets($answer);
        $copy = $folder . '/' . $path;
        if (!is_dir(dirname($copy))) {
            mkdir(dirname($copy), 0o777, true);
        }
        file_put_contents($copy, $text);
        require $copy;
    }, true, true);
}

$types = [];
foreach (App\Kernel\Definitions\ConnectionsDefinitions::MODULES as $module) {
    foreach ($module::descriptors() as $descriptor) {
        $types[] = $descriptor->type;
    }
}
echo json_encode($types, JSON_THROW_ON_ERROR), "\n";

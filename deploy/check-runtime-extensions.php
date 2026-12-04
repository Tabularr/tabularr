<?php

declare(strict_types=1);

/**
 * Build-time gate that says whether this runtime carries the extensions the app declares.
 *
 *   frankenphp php-cli deploy/check-runtime-extensions.php [--with-suggested=all|<ext>,<ext>]
 *
 * It exits 0 when every expected extension is loaded, and 1 naming the missing ones.
 *
 * Every package bundles its PHP runtime, and a package built on a runtime missing an
 * extension installs cleanly and then fails at run time somewhere that points nowhere near
 * the build. composer.json is the one list of what the app uses: `require` holds what every
 * platform needs, and `suggest` holds what the app uses where it exists, with every use
 * guarded. This always checks `require`. `--with-suggested=all` adds every `suggest` entry,
 * which the Linux runtime carries because it is built from this same list.
 * `--with-suggested=ffi,gd` adds the named ones, which is how the Windows build checks what its
 * php.ini loads. Naming one composer.json does not suggest is an error.
 *
 * It runs on a bare bundle before the app is installed and before any vendor/ exists, so it
 * uses core functions only. Options are named because FrankenPHP's `php-cli` shifts `$argv`,
 * and it is a file because `php-cli` accepts neither `-r` nor `-m`.
 */

$composerJsonPath = dirname(__DIR__) . '/composer.json';

$withSuggested = '';
$received = $_SERVER['argv'] ?? [];
foreach (is_array($received) ? array_slice($received, 1) : [] as $argument) {
    if (is_string($argument) && str_starts_with($argument, '--with-suggested=')) {
        $withSuggested = substr($argument, strlen('--with-suggested='));
    }
}

$raw = @file_get_contents($composerJsonPath);
$composer = $raw === false ? null : json_decode($raw, true);
if (!is_array($composer)) {
    fwrite(STDERR, "check-runtime-extensions: cannot read {$composerJsonPath} as JSON\n");
    exit(1);
}

/** @return list<string> the extension names a composer.json section declares */
$declared = static function (mixed $section): array {
    $names = [];
    foreach (is_array($section) ? array_keys($section) : [] as $package) {
        if (is_string($package) && str_starts_with($package, 'ext-')) {
            $names[] = substr($package, 4);
        }
    }
    return $names;
};

$required = $declared($composer['require'] ?? []);
$suggested = $declared($composer['suggest'] ?? []);

// A gate that scans nothing reports clean, so a composer.json that stops declaring its
// extensions fails here rather than passing every runtime. Ten is below today's thirteen.
$floor = 10;
if (count($required) < $floor) {
    fwrite(STDERR, sprintf(
        "check-runtime-extensions: only %d ext-* requirement(s) found in %s, expected at least %d.\n"
        . "Either composer.json's require block changed shape, or this parser is looking in the wrong place.\n",
        count($required),
        $composerJsonPath,
        $floor,
    ));
    exit(1);
}

$expected = $required;
if ($withSuggested === 'all') {
    $expected = [...$expected, ...$suggested];
} elseif ($withSuggested !== '') {
    foreach (explode(',', $withSuggested) as $name) {
        if (!in_array($name, $suggested, true)) {
            fwrite(STDERR, "check-runtime-extensions: --with-suggested names {$name}, which composer.json does not suggest\n");
            exit(1);
        }
        $expected[] = $name;
    }
}

$loaded = array_map('strtolower', get_loaded_extensions());
$missing = array_values(array_filter(
    $expected,
    static fn(string $extension): bool => !in_array(strtolower($extension), $loaded, true),
));

if ($missing !== []) {
    fwrite(STDERR, sprintf(
        "check-runtime-extensions: this runtime is MISSING extension(s): %s\n"
        . "  runtime: PHP %s (%s)\n"
        . "  expected from composer.json: %s\n"
        . "A package built on it would install cleanly and fail at run time. Build the runtime from\n"
        . "composer.json's list, which docs/PACKAGING.md \"The runtime\" describes.\n",
        implode(', ', $missing),
        PHP_VERSION,
        PHP_BINARY,
        implode(', ', $expected),
    ));
    exit(1);
}

fwrite(STDOUT, sprintf(
    "check-runtime-extensions: OK, PHP %s carries all %d expected extension(s): %s\n",
    PHP_VERSION,
    count($expected),
    implode(', ', $expected),
));
exit(0);

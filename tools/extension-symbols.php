<?php

declare(strict_types=1);

/**
 * Writes the map of every loaded extension's functions, classes and constants.
 *
 *   frankenphp php-cli tools/extension-symbols.php --out=tests/Fixtures/ExtensionSymbols/linux-upstream.json
 *
 * DeclaredExtensionsTest reads the map to name the extension behind each symbol the code uses,
 * including extensions the test's own PHP does not load. Run it on the widest runtime at hand,
 * upstream's static FrankenPHP with the bundled ffi.so, and commit what it writes.
 *
 * Options are named because FrankenPHP's `php-cli` shifts `$argv`.
 */

$out = '';
foreach (array_slice($_SERVER['argv'] ?? [], 1) as $argument) {
    if (is_string($argument) && str_starts_with($argument, '--out=')) {
        $out = substr($argument, 6);
    }
}
if ($out === '') {
    fwrite(STDERR, "extension-symbols: usage: extension-symbols.php --out=<file>\n");
    exit(1);
}

$classesByExtension = [];
foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $class) {
    $reflection = new ReflectionClass($class);
    $extension = $reflection->getExtensionName();
    if (is_string($extension) && $extension !== '') {
        $classesByExtension[strtolower($extension)][] = $class;
    }
}
$constantsByExtension = [];
foreach (get_defined_constants(true) as $extension => $constants) {
    if ($extension === 'user') {
        continue;
    }
    $constantsByExtension[strtolower((string) $extension)] = array_keys($constants);
}

$map = [];
foreach (get_loaded_extensions() as $name) {
    $key = strtolower($name);
    $functions = get_extension_funcs($name);
    $classes = $classesByExtension[$key] ?? [];
    $constants = $constantsByExtension[$key] ?? [];
    sort($classes);
    sort($constants);
    $functions = $functions === false ? [] : $functions;
    sort($functions);
    $map[$key] = [
        'name' => $name,
        'functions' => array_values($functions),
        'classes' => array_values($classes),
        'constants' => array_values($constants),
    ];
}
ksort($map);

$document = [
    'php' => PHP_VERSION,
    'runtime' => PHP_OS_FAMILY . ' ' . php_uname('m'),
    'extensions' => $map,
];
$json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
if (file_put_contents($out, $json) === false) {
    fwrite(STDERR, "extension-symbols: cannot write {$out}\n");
    exit(1);
}
fwrite(STDOUT, sprintf("extension-symbols: %d extensions written to %s\n", count($map), $out));
exit(0);

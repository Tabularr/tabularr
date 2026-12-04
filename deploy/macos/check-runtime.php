<?php

declare(strict_types=1);

/**
 * Refuses a macOS runtime this project did not mean to build, by reading the file. It needs no Mac.
 *
 *   php deploy/macos/check-runtime.php --binary=FILE
 *   php deploy/macos/check-runtime.php --binary=FILE --compare=OTHER
 *
 * The first exits 1 and names every reason: a GPL library or an LGPL one the recipe does not name, an
 * extension composer.json asks for that is missing or one it does not name, another macOS than the
 * stated minimum, a library outside macOS's own, a function newer than that macOS, another FrankenPHP
 * or PHP or build tag, or a Go module the notices do not list. deploy/macos/frankenphp-build.json holds
 * the lists.
 *
 * The second compares two builds of one recipe. It exits 0 when they are the same bytes, 3 when they
 * differ only in their UUID and signature, and 1 otherwise, naming each section that differs.
 *
 * It uses core functions only, because deploy/macos/stage-payload.sh runs it before vendor/ exists.
 */

ini_set('memory_limit', '-1');

/** What macOS's newer SDKs link and the stated minimum lacks, without a weak reference to show it. */
const NEWER_FUNCTIONS = ['_strchrnul', '_secure_getenv', '_memset_explicit', '_posix_spawn_file_actions_addchdir'];

/** Module entries every PHP carries, which composer.json never names. */
const ALWAYS_ON = ['date', 'hash', 'json', 'lexbor', 'opcache', 'pcre', 'random', 'reflection', 'spl', 'uri'];

/** The build tags Mercure's and Caddy's modules need, in the order static-php-cli writes them. */
const BUILD_TAGS = 'nobadger,nomysql,nopgx,deprecated_topic,deprecated_claim';

function refuse(string $message): never
{
    fwrite(STDERR, "check-runtime: {$message}\n");
    exit(1);
}

/** @return array<string, mixed> */
function json(string $path): array
{
    $data = json_decode((string) @file_get_contents($path), true);

    return is_array($data) ? $data : refuse("cannot read {$path}");
}

/**
 * What a thin 64-bit Mach-O file says about itself.
 *
 * @return array{cpu: int, type: int, platform: int, minimum: string, sdk: string, dylibs: list<string>, defined: array<string, true>, external: array<string, true>, imports: array<string, bool>, sections: array<string, array{int, int}>, uuid: int, signature: array{int, int}}|string
 */
function readMachO(string $bytes): array|string
{
    $header = strlen($bytes) >= 32 ? unpack('Vmagic/Vcpu/Vsub/Vtype/Vcommands/Vsize/Vflags/Vreserved', $bytes) : false;
    if ($header === false || $header['magic'] !== 0xfeedfacf) {
        return 'it is not a thin 64-bit Mach-O file';
    }

    $file = ['cpu' => $header['cpu'], 'type' => $header['type'], 'platform' => 0, 'minimum' => '', 'sdk' => '', 'dylibs' => [], 'defined' => [], 'external' => [], 'imports' => [], 'sections' => [], 'uuid' => 0, 'signature' => [0, 0]];
    $version = static fn(int $packed): string => ($packed >> 16) . '.' . (($packed >> 8) & 0xff);
    $text = static fn(int $offset, int $length): string => rtrim(substr($bytes, $offset, $length), "\0");
    $at = 32;
    $symbols = null;
    for ($i = 0; $i < $header['commands']; $i++) {
        $command = unpack('Vtype/Vsize', $bytes, $at);
        if ($command === false || $command['size'] < 8) {
            return 'its load commands are damaged';
        }
        switch ($command['type'] & 0x7fffffff) {
            case 0x32: // LC_BUILD_VERSION
                $build = unpack('Vplatform/Vminimum/Vsdk', $bytes, $at + 8) ?: [];
                $file['platform'] = $build['platform'] ?? 0;
                $file['minimum'] = $version($build['minimum'] ?? 0);
                $file['sdk'] = $version($build['sdk'] ?? 0);
                break;
            case 0x0c: // LC_LOAD_DYLIB
            case 0x18: // LC_LOAD_WEAK_DYLIB
            case 0x1f: // LC_REEXPORT_DYLIB
                $offset = unpack('V', $bytes, $at + 8)[1] ?? 0;
                $file['dylibs'][] = $text($at + $offset, $command['size'] - $offset);
                break;
            case 0x19: // LC_SEGMENT_64
                $count = unpack('V', $bytes, $at + 64)[1] ?? 0;
                for ($j = 0; $j < $count; $j++) {
                    $base = $at + 72 + $j * 80;
                    $section = unpack('Psize/Voffset', $bytes, $base + 40);
                    $type = (unpack('V', $bytes, $base + 64)[1] ?? 0) & 0xff;
                    // A zero-filled section has no bytes in the file.
                    if ($section !== false && !in_array($type, [1, 12, 18], true)) {
                        $file['sections'][$text($base + 16, 16) . ',' . $text($base, 16)] = [$section['offset'], $section['size']];
                    }
                }
                break;
            case 0x02: // LC_SYMTAB
                $symbols = unpack('Voffset/Vcount/Vstrings/Vsize', $bytes, $at + 8);
                break;
            case 0x1b: // LC_UUID
                $file['uuid'] = $at + 8;
                break;
            case 0x1d: // LC_CODE_SIGNATURE
                $signature = unpack('Voffset/Vsize', $bytes, $at + 8);
                $file['signature'] = [$signature['offset'] ?? 0, $signature['size'] ?? 0];
                break;
        }
        $at += $command['size'];
    }
    for ($i = 0; is_array($symbols) && $i < $symbols['count']; $i++) {
        $entry = unpack('Vname/Ctype/Csection/vdescription', $bytes, $symbols['offset'] + $i * 16);
        if ($entry === false || ($entry['type'] & 0xe0) !== 0) {
            continue;
        }
        $start = $symbols['strings'] + $entry['name'];
        $end = strpos($bytes, "\0", $start);
        $name = $end === false ? '' : substr($bytes, $start, $end - $start);
        if (($entry['type'] & 0x0e) === 0) {
            $file['imports'][$name] = ($entry['description'] & 0x40) !== 0;
        } else {
            $file['defined'][$name] = true;
            // N_EXT or N_PEXT. The build links every extension's module entry as a private
            // extern, which keeps N_PEXT and loses N_EXT, while a symbol with neither is static
            // to its own file, such as the CLI server's module entry in PHP 8.6, and no static
            // entry is an extension PHP loads.
            if (($entry['type'] & 0x11) !== 0) {
                $file['external'][$name] = true;
            }
        }
    }

    return $file;
}

/**
 * Every reason the file is not the runtime the recipe builds, empty when there is none.
 *
 * @return list<string>
 */
function reasons(string $bytes, string $root): array
{
    $recipe = json("{$root}/deploy/macos/frankenphp-build.json");
    $linux = json("{$root}/{$recipe['base']}");
    $composer = json("{$root}/composer.json");
    $file = readMachO($bytes);
    if (is_string($file)) {
        return [$file];
    }

    $reasons = [];
    if ($file['cpu'] !== 0x0100000c || $file['type'] !== 2) {
        $reasons[] = 'it is not a program for Apple silicon';
    }
    if ($file['platform'] !== 1 || $file['minimum'] !== $recipe['minimum_macos']) {
        $reasons[] = "it is built for macOS {$file['minimum']}, and the recipe states {$recipe['minimum_macos']}";
    }
    foreach (array_diff($file['dylibs'], $recipe['dylibs']) as $dylib) {
        $reasons[] = "it loads {$dylib}, which the recipe does not name";
    }
    // strip -S keeps the names. A file without them cannot be read for what it links.
    if (count($file['defined']) < 10_000) {
        return [...$reasons, 'its symbol table holds ' . count($file['defined']) . ' names, too few to say what it links'];
    }
    foreach ($recipe['refused_symbols'] as $symbol => $library) {
        if (isset($file['defined'][$symbol])) {
            $reasons[] = "it links {$library}, by {$symbol}";
        }
    }
    foreach (array_keys(array_filter($file['imports'])) as $symbol) {
        if (!in_array($symbol, $recipe['weak_imports'], true)) {
            $reasons[] = "it asks for {$symbol} only where macOS has it, and the recipe does not name that";
        }
    }
    foreach (NEWER_FUNCTIONS as $symbol) {
        if (isset($file['imports'][$symbol])) {
            $reasons[] = "it asks for {$symbol}, which macOS {$recipe['minimum_macos']} lacks";
        }
    }

    $wanted = array_keys($linux['build_only_extensions']);
    foreach ([...array_keys($composer['require']), ...array_keys($composer['suggest'] ?? [])] as $package) {
        if (str_starts_with($package, 'ext-')) {
            $wanted[] = substr($package, 4);
        }
    }
    foreach (array_unique($wanted) as $extension) {
        if (!isset($file['defined'][$recipe['module_entries'][$extension] ?? "_{$extension}_module_entry"])) {
            $reasons[] = "it lacks the extension {$extension}, which composer.json asks for";
        }
    }
    foreach (array_keys($file['external']) as $symbol) {
        if (preg_match('/^_(?:php_)?([a-z0-9_]+)_module_entry$/D', $symbol, $match) === 1 && !in_array($match[1], [...$wanted, ...ALWAYS_ON], true)) {
            $reasons[] = "it carries the extension {$match[1]}, which composer.json does not name";
        }
    }

    $version = "FrankenPHP v{$linux['frankenphp']['version']} PHP {$linux['php']} Caddy";
    if (!str_contains($bytes, $version)) {
        $reasons[] = "it is not {$version}";
    }
    if (preg_match('/build\t-tags=([^\n]*)\n/', $bytes, $tags) !== 1 || $tags[1] !== BUILD_TAGS) {
        $reasons[] = 'its build tags are ' . ($tags[1] ?? 'not recorded') . ', and the recipe needs ' . BUILD_TAGS;
    }
    $listed = file("{$root}/deploy/notices/frankenphp-go-modules.txt", FILE_IGNORE_NEW_LINES) ?: [];
    preg_match_all('/dep\t([a-z0-9][^\t\n]*)\t(v[^\t\n]+)\t/', $bytes, $modules, PREG_SET_ORDER);
    $modules = array_values(array_unique(array_map(static fn(array $module): string => "{$module[1]}@{$module[2]}", $modules)));
    if (count($modules) < 50) {
        $reasons[] = 'it records ' . count($modules) . ' Go modules, too few for a FrankenPHP';
    }
    foreach ($linux['caddy_modules'] as $module) {
        if (!in_array($module, $modules, true)) {
            $reasons[] = "it does not carry {$module}";
        }
    }
    foreach (array_diff($modules, $listed) as $module) {
        $reasons[] = "it links the Go module {$module}, which deploy/notices/frankenphp-go-modules.txt does not list";
    }

    return $reasons;
}

/** Compares two builds and answers the exit code. */
function compareBuilds(string $first, string $second): int
{
    if ($first === $second) {
        echo 'check-runtime: the two builds are the same ' . strlen($first) . " bytes.\n";

        return 0;
    }
    $one = readMachO($first);
    $two = readMachO($second);
    if (is_string($one) || is_string($two)) {
        refuse('one of the two is not a Mach-O file');
    }
    $differ = [];
    foreach (array_unique([...array_keys($one['sections']), ...array_keys($two['sections'])]) as $name) {
        [$offset, $size] = $one['sections'][$name] ?? [0, 0];
        [$otherOffset, $otherSize] = $two['sections'][$name] ?? [0, 0];
        if (substr($first, $offset, $size) !== substr($second, $otherOffset, $otherSize)) {
            $differ[] = "{$name} ({$size} and {$otherSize} bytes)";
        }
    }
    foreach ($differ as $section) {
        echo "check-runtime: differs in {$section}\n";
    }

    // The UUID and the signature blanked, so a byte anywhere else still counts.
    $blank = static function (string $bytes, array $file): string {
        $bytes = $file['uuid'] > 0 ? substr_replace($bytes, str_repeat("\0", 16), $file['uuid'], 16) : $bytes;

        return substr($bytes, 0, $file['signature'][0] > 0 ? $file['signature'][0] : strlen($bytes));
    };
    if ($differ === [] && $blank($first, $one) === $blank($second, $two)) {
        echo "check-runtime: the two builds differ in their UUID and signature alone.\n";

        return 3;
    }
    $differ === [] && print("check-runtime: the sections are the same, and the load commands or the symbol tables differ.\n");

    return 1;
}

$options = [];
$received = $_SERVER['argv'] ?? [];
foreach (is_array($received) ? array_slice($received, 1) : [] as $argument) {
    if (is_string($argument) && preg_match('/^--(binary|compare|root)=(.+)$/s', $argument, $match) === 1) {
        $options[$match[1]] = $match[2];
    }
}
if (!isset($options['binary'])) {
    refuse('usage: check-runtime.php --binary=FILE [--compare=OTHER]');
}
$bytes = is_file($options['binary']) ? (string) file_get_contents($options['binary']) : refuse("cannot read {$options['binary']}");
if (isset($options['compare'])) {
    exit(compareBuilds($bytes, is_file($options['compare']) ? (string) file_get_contents($options['compare']) : refuse("cannot read {$options['compare']}")));
}

$reasons = reasons($bytes, $options['root'] ?? dirname(__DIR__, 2));
if ($reasons !== []) {
    refuse("{$options['binary']} is not the macOS runtime the recipe builds:\n  " . implode("\n  ", $reasons));
}
echo "check-runtime: OK, {$options['binary']} is the macOS runtime the recipe builds.\n";

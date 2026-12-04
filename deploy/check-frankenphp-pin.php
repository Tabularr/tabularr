<?php

declare(strict_types=1);

/**
 * Build-time gate that says whether a FrankenPHP binary is the one deploy/frankenphp.json pins.
 *
 *   frankenphp php-cli deploy/check-frankenphp-pin.php --platform=linux-x86_64 --binary=/path/to/frankenphp
 *   frankenphp php-cli deploy/check-frankenphp-pin.php --platform=linux-aarch64 --binary=/path/to/frankenphp
 *   frankenphp php-cli deploy/check-frankenphp-pin.php --platform=windows --binary=C:\bundle\frankenphp.exe
 *   frankenphp php-cli deploy/check-frankenphp-pin.php --platform=macos --binary=/opt/build/frankenphp-mac-arm64
 *
 * It exits 0 when the binary's SHA-256 is the pinned one, and 1 naming both values otherwise.
 * A platform whose entry carries `pending` in place of a checksum has no runtime built for the
 * pinned release yet, so every binary is refused with that reason.
 *
 * Every package bundles its FrankenPHP, so a security release reaches installs only through a
 * new package. The pin makes that a reviewed change. A build host's binary is one name for
 * whatever was last downloaded there, and the GitHub asset of one FrankenPHP version has carried
 * two Mercure versions, so a version string alone does not name a binary.
 *
 * Options are named because FrankenPHP 1.13.0's `php-cli` shifts `$argv`. It runs before
 * vendor/ exists, so it uses core functions only.
 */

$pinPath = __DIR__ . '/frankenphp.json';

$options = [];
$received = $_SERVER['argv'] ?? [];
foreach (is_array($received) ? array_slice($received, 1) : [] as $argument) {
    if (is_string($argument) && preg_match('/^--(platform|binary)=(.*)$/s', $argument, $matches) === 1) {
        $options[$matches[1]] = $matches[2];
    }
}

$platform = $options['platform'] ?? '';
$binary = $options['binary'] ?? '';
if (!in_array($platform, ['linux-x86_64', 'linux-aarch64', 'macos', 'windows'], true) || $binary === '') {
    fwrite(STDERR, "check-frankenphp-pin: usage: check-frankenphp-pin.php --platform=linux-x86_64|linux-aarch64|macos|windows --binary=<path>\n");
    exit(1);
}

$raw = @file_get_contents($pinPath);
$pin = $raw === false ? null : json_decode($raw, true);
if (!is_array($pin) || !is_string($pin['version'] ?? null) || !is_array($pin[$platform] ?? null)) {
    fwrite(STDERR, "check-frankenphp-pin: {$pinPath} is unreadable or has no {$platform} entry\n");
    exit(1);
}

// The Windows bundle is pinned by its zip and by the frankenphp.exe inside it, because the
// build receives the extracted folder.
$hashKey = $platform === 'windows' ? 'frankenphp_exe_sha256' : 'sha256';
$expected = $pin[$platform][$hashKey] ?? null;
$pending = $pin[$platform]['pending'] ?? null;
if ($expected === null && is_string($pending) && $pending !== '') {
    fwrite(STDERR, "check-frankenphp-pin: no {$platform} runtime is pinned for FrankenPHP {$pin['version']}. {$pending}
");
    exit(1);
}
if (!is_string($expected) || preg_match('/^[0-9a-f]{64}$/', $expected) !== 1) {
    fwrite(STDERR, "check-frankenphp-pin: {$pinPath} has no {$platform}.{$hashKey}\n");
    exit(1);
}

$actual = is_file($binary) ? hash_file('sha256', $binary) : false;
if ($actual === false) {
    fwrite(STDERR, "check-frankenphp-pin: cannot read {$binary}\n");
    exit(1);
}

$asset = is_string($pin[$platform]['asset'] ?? null) ? $pin[$platform]['asset'] : '';
$release = is_string($pin['release'] ?? null) ? $pin['release'] : 'the pinned release';
$recipe = is_string($pin[$platform]['build'] ?? null) ? $pin[$platform]['build'] : null;
if (!hash_equals($expected, $actual)) {
    $remedy = $recipe === null
        ? "Build without naming a runtime, and the build downloads the pinned {$asset} of {$release}. Or move the pin in {$pinPath} after reading the new release's build-info.\n"
        : 'Build it with ' . ($platform === 'macos' ? 'deploy/macos/build-frankenphp.sh on a Mac' : 'deploy/linux/build-frankenphp.sh') . " from {$recipe}, or move the pin in {$pinPath} with a reviewed recipe change.\n";
    fwrite(STDERR, "check-frankenphp-pin: {$binary} is not the pinned FrankenPHP {$pin['version']} ({$asset}).\n"
        . "  expected sha256 {$expected}\n"
        . "  actual   sha256 {$actual}\n"
        . $remedy);
    exit(1);
}

fwrite(STDOUT, "check-frankenphp-pin: OK, {$binary} is the pinned FrankenPHP {$pin['version']} ({$asset}).\n");
exit(0);

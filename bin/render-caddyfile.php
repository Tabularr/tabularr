<?php

declare(strict_types=1);

/**
 * Renders the Caddyfile from Caddyfile.template plus the `server.*` keys in the active
 * config.json in the data root.
 *
 *   php bin/render-caddyfile.php            # print the rendered file without its hub keys, change nothing
 *   php bin/render-caddyfile.php --check    # exit 1 if the Caddyfile is out of date
 *   php bin/render-caddyfile.php --write    # write it
 *   php bin/render-caddyfile.php --write --frankenphp=/usr/bin/frankenphp
 *
 * The hub block needs the FrankenPHP that loads the file to carry Mercure 1.x. `--frankenphp`
 * names that binary, and run through `frankenphp php-cli`, as every launcher and installer
 * runs it, it is the one running this script. With neither, the file is rendered unchecked.
 * A Mercure the app cannot serve exits 78, sysexits.h EX_CONFIG, with a message naming the
 * version and what to install, and `deploy/run-app.sh` stops on it.
 *
 * Nothing here restarts or reloads anything. Writing the file is not the same as applying
 * it, and pretending otherwise is how a saved setting ends up doing nothing. Reload Caddy
 * afterwards with `systemctl reload caddy`, or restart the service.
 *
 * `--check` is the deploy guard. It fails when config.json and the Caddyfile on disk
 * disagree, which is the drift this mechanism exists to prevent. The Caddyfile is not
 * committed, because it inlines both Mercure JWT keys. `Caddyfile.template` is the tracked
 * source and a deployment renders its own.
 *
 * It does not use `cli_boot()`, like several other bin/ entry points.
 * `Bootstrap::initialize()` hard-exits with status 1 when a configured media directory is
 * missing, on the rule that a missing required directory is a hard stop on a real CLI
 * invocation. That is sound for a task runner and wrong here: rendering the web server's
 * config is something done while setting the box up, before the media mounts exist, and
 * the tool that writes the Caddyfile must not be the one thing that cannot run until
 * everything else works.
 *
 * Every key this reads is `store => file`, so config.json answers them, and the environment
 * variables of WebServerSize win over two of them. Config is constructed directly, with no container, no database, no directory validation and no
 * schema migration, which also makes the command near-instant and safe in a deploy check.
 *
 * It must also stay extension-free, with no sqlite3, mbstring or intl. The Windows
 * installer runs it through `frankenphp php-cli` on a bare bundle before any php.ini
 * exists, so an extension call added anywhere in its dependency chain, Config construction
 * included, makes every fresh install die at "Rendering the Caddyfile failed" with nothing
 * pointing here.
 */

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Deployment\CaddyfileRenderer;
use App\Config\Deployment\CaddyfileSettingsFactory;
use App\Config\Deployment\FfiSupply;
use App\Config\Deployment\MercureModuleProbe;
use App\Config\Deployment\WebServerSize;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\PathNormalizer;

require_once __DIR__ . '/../vendor/autoload.php';

$repoRoot = dirname(__DIR__);
$templatePath = $repoRoot . '/Caddyfile.template';
// The template is read from the program directory and the rendered file is written to
// the data root. They are not siblings, because the program directory is read-only at
// runtime on every shape, which is what lets the container run as any uid rather than
// only as the one that owns /app. AppDataRoot::caddyfilePath() is the single authority
// for where it lands.
$outputPath = AppDataRoot::caddyfilePath();

$argv = $GLOBALS['argv'] ?? [];
$args = is_array($argv) ? array_map(static fn(mixed $a): string => is_string($a) ? $a : '', $argv) : [];
$write = in_array('--write', $args, true);
$check = in_array('--check', $args, true);
// What the render decided, line by line, for the package builds that read its Mercure line.
$details = in_array('--details', $args, true);
$namedFrankenPhp = null;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--frankenphp=')) {
        $namedFrankenPhp = substr($arg, strlen('--frankenphp='));
    }
}

$template = @file_get_contents($templatePath);
if ($template === false) {
    fwrite(STDERR, "Cannot read template: {$templatePath}\n");
    exit(1);
}

try {
    $config = new Config([], AppDataRoot::configJsonPath());
} catch (Throwable $throwable) {
    fwrite(STDERR, 'Cannot read config.json: ' . $throwable->getMessage() . "\n");
    exit(1);
}

$settings = (new CaddyfileSettingsFactory())->fromConfig($config);
foreach (WebServerSize::of($config)->notes as $note) {
    fwrite(STDERR, $note . PHP_EOL);
}

// The build scripts stop on a summary starting "not read", so the prefix is part of the contract.
$mercureSummary = 'not read, so not checked. Pass --frankenphp=<binary> to read it';
$frankenPhp = MercureModuleProbe::binaryFor($namedFrankenPhp, MercureModuleProbe::runningBinary(PhpCliCommand::hostBinary()));
if ($frankenPhp !== null) {
    $probe = (new MercureModuleProbe(new CommandOutputReader()))->probe($frankenPhp);
    if ($probe->isFailure()) {
        fwrite(STDERR, $probe->getMessage() . " Rendering without checking its Mercure.\n");
    } else {
        $module = $probe->getValue();
        $mercureCheck = $module->check();
        if ($mercureCheck->isFailure()) {
            fwrite(STDERR, $mercureCheck->getMessage() . "\n");
            exit(78);
        }
        $mercureSummary = sprintf('%s from %s', (string) $module->version, $frankenPhp);
    }
}

// The server loads FFI the way this run does.
$ffi = FfiSupply::detect(extension_loaded('ffi'));

$result = (new CaddyfileRenderer())->render($template, $settings, $ffi);
if ($result->isFailure()) {
    fwrite(STDERR, $result->getMessage() . "\n");
    exit(1);
}
$rendered = $result->getValue();

$current = is_file($outputPath) ? (string) @file_get_contents($outputPath) : null;
$upToDate = $current !== null && $current === $rendered;

if ($check) {
    if ($upToDate) {
        fwrite(STDOUT, "Caddyfile is up to date with config.json.\n");
        exit(0);
    }
    fwrite(
        STDERR,
        "Caddyfile does NOT match config.json + Caddyfile.template.\n"
        . "Run: php bin/render-caddyfile.php --write   (then reload Caddy)\n",
    );
    exit(1);
}

if (!$write) {
    // What this prints is read on a screen and pasted, so the two hub keys stay out of it.
    fwrite(STDOUT, strtr($rendered, array_fill_keys(
        array_filter([$settings->mercurePublisherJwt, $settings->mercureSubscriberJwt], static fn(string $key): bool => $key !== ''),
        '[redacted]',
    )));
    exit(0);
}

if ($upToDate) {
    fwrite(STDOUT, "The web server's settings are up to date.\n");
    exit(0);
}

// The data root exists on an installed machine, but this script also runs on a fresh
// tarball or a container whose /data was mounted empty a second ago, and `runtime/` is
// created by whatever gets there first. Not creating it here would make "render the
// Caddyfile" fail on the installs that have never rendered one.
$outputDir = dirname($outputPath);
if (!is_dir($outputDir) && !@mkdir($outputDir, 0o750, true) && !is_dir($outputDir)) {
    fwrite(STDERR, "Cannot create: {$outputDir}\n");
    exit(1);
}

// Written to a temporary file beside the target and renamed over it, as bin/provision.php
// writes config.json. A rename replaces a symbolic link or a hard link planted at the target
// rather than writing through it, so this writes nothing outside runtime/ whoever runs it.
// The file is 0640 before it holds anything, because it inlines both Mercure JWT keys, and
// that mode is set here rather than by each installer.
$temporaryPath = $outputPath . '.render-' . bin2hex(random_bytes(6)) . '.tmp';
if (@file_put_contents($temporaryPath, '') === false
    || !@chmod($temporaryPath, 0o640)
    || @file_put_contents($temporaryPath, $rendered) === false) {
    @unlink($temporaryPath);
    fwrite(STDERR, "Cannot write: {$outputPath}\n");
    exit(1);
}
if (!@rename($temporaryPath, $outputPath)) {
    @unlink($temporaryPath);
    fwrite(STDERR, "Cannot replace: {$outputPath}\n");
    exit(1);
}

fwrite(STDOUT, "Wrote the web server's settings to " . PathNormalizer::forDisplay($outputPath) . ".\n");
if ($details) {
    fwrite(
        STDOUT,
        '  worker mode: ' . ($settings->workerMode ? "on ({$settings->workerCount} workers)" : 'off') . "\n"
        . "  php threads: {$settings->phpThreads}\n"
        . "  memory limit: {$settings->memoryLimitMb}M\n"
        . "  port: {$settings->port}\n"
        . '  admin endpoint: ' . ($settings->adminSocket ?? 'off, because the data root path is too long for a socket') . "\n"
        . "  mercure: {$mercureSummary}\n"
        . '  ffi: ' . ($ffi->available ? 'built in' : 'none, so a memory release cannot trim') . "\n",
    );
}
exit(0);

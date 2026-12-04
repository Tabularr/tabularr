<?php

declare(strict_types=1);

/**
 * Checks the desktop window's crates against RustSec's advisories.
 *
 *   php tools/audit-desktop-crates.php
 *
 * `composer security` runs it. A vulnerable, unsound, or yanked crate fails it, and an unmaintained
 * one is printed. A machine without cargo-audit fails it too, so an unread lockfile never reads as
 * a clean one, and so does an advisory list that could not be fetched, a crate crates.io was not asked
 * about, or a cargo-audit configuration on this machine. A crate older than the fix of an advisory
 * RustSec does not carry, which `DesktopCrateAudit::FIXES_OUTSIDE_RUSTSEC` lists, fails it as well.
 */

require_once __DIR__ . '/audit-desktop-crates-core.php';

/** The advisories a reading found out of reach, each with its reason. */
const ADVISORIES_OUT_OF_REACH = [
    // glib's VariantStrIter, which no crate the window links uses. Its fix is in glib 0.20, and
    // the GTK 3 window needs the 0.18 series.
    'RUSTSEC-2024-0429',
];

$project = dirname(__DIR__) . '/desktop';
$lockfile = $project . '/Cargo.lock';

$home = getenv('CARGO_HOME') ?: getenv(PHP_OS_FAMILY === 'Windows' ? 'USERPROFILE' : 'HOME') . '/.cargo';
foreach (DesktopCrateAudit::configurations($project, $home) as $configuration) {
    fwrite(STDERR, "{$configuration} can turn off a check of cargo-audit, so desktop/Cargo.lock was not checked. Move it away first.\n");
    exit(1);
}

/** Runs a program in the window's project, and answers its exit code, or -1 when it did not start, and its output. */
$run = static function (array $command, bool $show) use ($project): array {
    $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $project);
    if (!is_resource($process)) {
        return [-1, ''];
    }
    $output = '';
    while (($line = fgets($pipes[1])) !== false) {
        $output .= $line;
        if ($show) {
            fwrite(STDOUT, $line);
        }
    }

    return [proc_close($process), $output];
};

if ($run(['cargo', 'audit', '--version'], false)[0] !== 0) {
    fwrite(STDERR, "cargo-audit is not installed, so desktop/Cargo.lock was not checked. Install it with: cargo install cargo-audit --locked\n");
    exit(1);
}

$command = ['cargo', 'audit', '--file', $lockfile, '--deny', 'unsound', '--deny', 'yanked', '--color', 'never'];
foreach (ADVISORIES_OUT_OF_REACH as $advisory) {
    array_push($command, '--ignore', $advisory);
}
[$status, $output] = $run($command, true);
$lock = (string) file_get_contents($lockfile);
$crates = preg_match_all('/^\[\[package\]\]\r?$/m', $lock);
$unchecked = DesktopCrateAudit::unchecked($output, (int) $crates);
// The advisories RustSec does not carry, which cargo-audit cannot report.
$below = DesktopCrateAudit::belowFixes($lock);
foreach ([...$unchecked, ...$below] as $sentence) {
    fwrite(STDERR, $sentence . "\n");
}
exit($status === 0 && $unchecked === [] && $below === [] ? 0 : 1);

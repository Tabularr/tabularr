<?php

declare(strict_types=1);

/**
 * Prints the media tools part of a Linux package's install report for this machine.
 *
 *   frankenphp php-cli bin/tool-report.php
 *
 * The `.deb`'s postinst trigger, the `.rpm`'s `%posttrans` and the Arch package's install
 * script run it. It asks PATH for each binary in {@see PackageToolReport::BINARIES}, and
 * prints {@see PackageToolReport::lines()} for the host
 * {@see HostPackageManager::forThisHost()} reads. It prints nothing when every tool is
 * present, and it always exits 0.
 *
 * It is boot-free and extension-free, like bin/install-summary.php, because the installer runs
 * it through `frankenphp php-cli` before any php.ini exists.
 */

use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\PackageToolReport;

require_once __DIR__ . '/../vendor/autoload.php';

/** Whether an executable file with this name is in one of PATH's directories. */
function tool_report_on_path(string $binary): bool
{
    $path = getenv('PATH');
    $directories = explode(':', is_string($path) ? $path : '');
    foreach ($directories as $directory) {
        if ($directory !== '' && is_file($directory . '/' . $binary) && is_executable($directory . '/' . $binary)) {
            return true;
        }
    }

    return false;
}

$missing = array_values(array_filter(
    PackageToolReport::BINARIES,
    static fn(string $binary): bool => !tool_report_on_path($binary),
));

$report = new PackageToolReport(HostPackageManager::forThisHost(), $missing);
$lines = $report->lines();
if ($lines !== []) {
    // The blank line sets it apart from what the package manager printed above.
    fwrite(STDOUT, "\n" . implode("\n", $lines) . "\n");
}
exit(0);

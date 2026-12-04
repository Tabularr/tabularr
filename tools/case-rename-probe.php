<?php

declare(strict_types=1);

/**
 * The case-only rename and the same-directory device answer, through the app's own engine.
 *
 * Cells 27, 28 and 30 exercise `FileTransfer::rename()` on a share. A case-only rename skips
 * the exists guard, and a completed rename is not read as a disagreement. A same-directory
 * rename on a UNC root is answered by rung 0. Both are engine calls with no task around
 * them, so this boots the container the way every CLI entry point does and calls them.
 *
 * Usage: php tools/case-rename-probe.php <directory>
 */

foreach ([dirname(__DIR__) . '/bin/_cli_bootstrap.php', __DIR__ . '/bin/_cli_bootstrap.php', '/opt/tabularr/bin/_cli_bootstrap.php',
    'C:/Program Files/Tabularr/bin/_cli_bootstrap.php'] as $candidate) {
    if (is_file($candidate)) {
        require_once $candidate;
        break;
    }
}

[$bootstrap, $container] = cli_boot();

/** @var \App\Core\Files\FileTransfer $transfer */
$transfer = $container->get(\App\Core\Files\FileTransfer::class);
/** @var \App\Core\Files\DeviceIdentity $devices */
$devices = $container->get(\App\Core\Files\DeviceIdentity::class);

$dir = rtrim((string) ($argv[1] ?? ''), '/\\');
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "usage: case-rename-probe.php <directory>\n");
    exit(2);
}

$mixed = $dir . '/CaseProbe.mkv';
$lower = $dir . '/caseprobe.mkv';
$sidecarMixed = $dir . '/CaseProbe.en.srt';
$sidecarLower = $dir . '/caseprobe.en.srt';

foreach ([$mixed, $lower, $sidecarMixed, $sidecarLower] as $stale) {
    @unlink($stale);
}
file_put_contents($mixed, str_repeat('m', 4096));
file_put_contents($sidecarMixed, "1\n00:00:01,000 --> 00:00:02,000\nprobe\n\n");

echo "--- before ---\n";
echo 'listing: ' . implode(' | ', array_values(array_diff(scandir($dir) ?: [], ['.', '..']))) . "\n";
echo 'file_exists(lower): ' . var_export(file_exists($lower), true) . "\n";
$a = @stat($mixed);
echo 'stat(mixed): ' . ($a === false ? 'FAILED' : "dev={$a['dev']} ino={$a['ino']}") . "\n";

echo "--- same-directory device answer (rung 0) ---\n";
$same = $devices->sameDevice($mixed, $dir);
echo 'sameDevice(file, its own dir): ' . var_export($same, true) . "\n";
echo 'sameDevice(dir, dir):     ' . var_export($devices->sameDevice($dir, $dir), true) . "\n";

echo "--- the case-only rename ---\n";
$result = $transfer->rename($mixed, $lower);
echo 'rename status:  ' . $result->getStatus()->value . "\n";
echo 'rename message: ' . $result->getMessage() . "\n";

clearstatcache(true);
echo "--- after ---\n";
$entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
echo 'listing: ' . implode(' | ', $entries) . "\n";
echo 'listing shows the NEW casing: '
    . var_export(in_array('caseprobe.mkv', $entries, true), true) . "\n";
echo 'listing still shows the OLD casing: '
    . var_export(in_array('CaseProbe.mkv', $entries, true), true) . "\n";
echo 'is_file(mixed) [true is normal on a case-insensitive fs]: '
    . var_export(is_file($mixed), true) . "\n";
$b = @stat($lower);
echo 'stat(lower): ' . ($b === false ? 'FAILED' : "dev={$b['dev']} ino={$b['ino']}") . "\n";

echo "--- the sidecar, the same way ---\n";
$sidecar = $transfer->rename($sidecarMixed, $sidecarLower);
echo 'sidecar status:  ' . $sidecar->getStatus()->value . "\n";
echo 'sidecar message: ' . $sidecar->getMessage() . "\n";
clearstatcache(true);
$entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
echo 'listing: ' . implode(' | ', $entries) . "\n";

foreach ([$mixed, $lower, $sidecarMixed, $sidecarLower] as $leftover) {
    @unlink($leftover);
}
echo "done\n";

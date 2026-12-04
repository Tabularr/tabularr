<?php

declare(strict_types=1);

use App\Library\Scanner\Parallel\EnrichmentLaneRunner;
use App\Library\Scanner\Parallel\LaneScope;
use App\Library\Scanner\Parallel\LaneSupervisor;

/**
 * One enrichment lane of a running library scan, as its own process.
 *
 * Spawned by {@see LaneSupervisor} while the parent works the media-info phase, so a
 * scan's Sonarr/Radarr and Plex/Jellyfin/Emby passes stop waiting their turn. It is
 * not a user-facing entry point. Its one argument is the lane's connection type, which
 * names the process in the process table and which it does not read. The scope arrives
 * as a JSON file named by SCRIPTS_SCAN_ENRICH_SCOPE, which keeps thousands of media paths
 * off a command line Windows would refuse.
 *
 * See docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel".
 */

require_once __DIR__ . '/_cli_bootstrap.php';

// Before anything allocates: a lane child starts on the CLI php.ini memory_limit, and the
// ceiling its parent runs under was applied with ini_set() and cannot cross a process
// boundary by itself. Without this the Servarr lane hits 128M mid-catalog and dies while
// the worker that spawned it has 2048M. The parent passes its limit in the env var
// {@see LaneSupervisor::memoryLimitEnvName()} names.
$laneMemoryLimit = trim((string) getenv(LaneSupervisor::memoryLimitEnvName()));
if ($laneMemoryLimit !== '' && ini_set('memory_limit', $laneMemoryLimit) === false) {
    fwrite(STDERR, 'scan-enrich: could not apply the inherited memory_limit (' . $laneMemoryLimit . ").\n");
}

[, $container] = cli_boot([
    'silent'        => false,
    'write-log-file' => true,
    'formatting'    => false,
    'show_progress' => false,
]);

$scopeFile = trim((string) getenv(LaneSupervisor::scopeEnvName()));
if ($scopeFile === '' || !is_file($scopeFile)) {
    fwrite(STDERR, 'scan-enrich: no lane scope file (' . LaneSupervisor::scopeEnvName() . ").\n");
    exit(1);
}

$raw = file_get_contents($scopeFile);
if ($raw === false) {
    fwrite(STDERR, 'scan-enrich: could not read the lane scope file: ' . $scopeFile . "\n");
    exit(1);
}

$scopeResult = LaneScope::decode($raw);
if ($scopeResult->isFailure()) {
    fwrite(STDERR, 'scan-enrich: ' . $scopeResult->getMessage() . "\n");
    exit(1);
}

/** @var EnrichmentLaneRunner $runner */
$runner = $container->get(EnrichmentLaneRunner::class);

// A metadata provider's lane that ended its process to wait is started again with a later pass.
$pass = max(1, (int) getenv(LaneSupervisor::passEnvName()));
exit($runner->run($scopeResult->getValue(), $pass));

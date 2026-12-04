<?php

declare(strict_types=1);

/**
 * Runs `playwright test` below normal CPU priority, passing on this script's arguments.
 *
 * A browser suite starts about eight Chrome processes per worker, and Chrome raises its own
 * priority, so a low priority inherited from a shell does not hold it. The job object that
 * `lower_cpu_priority()` sets up does, and every process Playwright starts joins it.
 *
 * Run: `npm run test:visual`, `npm run test:visual:update`, `npm run shots` or `npm run shots:gate`.
 */

require __DIR__ . '/cpu-priority.php';

$root = dirname(__DIR__);
echo 'Playwright runs at CPU priority: ' . lower_cpu_priority() . "\n";

$process = proc_open(
    ['node', $root . '/node_modules/@playwright/test/cli.js', 'test', ...array_slice($argv, 1)],
    [0 => STDIN, 1 => STDOUT, 2 => STDERR],
    $pipes,
    $root,
);
if (!is_resource($process)) {
    fwrite(STDERR, "Could not start Playwright. Is Node on the PATH?\n");
    exit(1);
}

exit(proc_close($process));

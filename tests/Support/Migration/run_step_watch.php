<?php

declare(strict_types=1);

/**
 * Runs {@see \Tests\Support\Migration\StepWatchRuns::run()} for a test of the update's step watch.
 *
 * Usage: php -d memory_limit=<limit> run_step_watch.php <half|out> <state file>
 */

use Tests\Support\Migration\StepWatchRuns;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

StepWatchRuns::run($argv[1] ?? 'half', $argv[2] ?? '');

<?php

declare(strict_types=1);

use App\Tasks\Cli\CliTaskRunner;

require_once __DIR__ . '/_cli_bootstrap.php';

[, $container] = cli_boot();

/** @var CliTaskRunner $runner */
$runner = $container->get(CliTaskRunner::class);

// run() handles --help, --list, --run, task routing and error logging.
/** @var array<string> $argv */
$argv = $GLOBALS['argv'] ?? [];
exit($runner->run($argv));

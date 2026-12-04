<?php

declare(strict_types=1);

use App\Tasks\Cli\LibraryScanCliRunner;

// Strip the internal --row-updates-job= before the CLI parser validates options. The
// argument is task-engine metadata that OptionSpecRegistry does not know, and
// CliArgsParser::parse() exits on an unknown option, so it must never reach
// Bootstrap::initialize().
//
// Both copies are rewritten. `$_SERVER['argv']` and `$GLOBALS['argv']` are independent
// arrays in PHP, and Bootstrap reads `$GLOBALS['argv']`, so stripping one leaves the
// parser reading the other.
$scanJobId = null;
/** @var string[] $originalArgv */
$originalArgv = isset($GLOBALS['argv']) && is_array($GLOBALS['argv'])
    ? $GLOBALS['argv']
    : (isset($_SERVER['argv']) && is_array($_SERVER['argv']) ? $_SERVER['argv'] : []);
$normalizedArgv = [];
foreach ($originalArgv as $arg) {
    if (is_string($arg) && str_starts_with($arg, '--row-updates-job=')) {
        $scanJobId = substr($arg, strlen('--row-updates-job='));
        continue;
    }
    $normalizedArgv[] = $arg;
}
$GLOBALS['argv'] = $normalizedArgv;
$GLOBALS['argc'] = count($normalizedArgv);
$_SERVER['argv'] = $normalizedArgv;
$_SERVER['argc'] = count($normalizedArgv);

require_once __DIR__ . '/_cli_bootstrap.php';

[, $container] = cli_boot();

/** @var LibraryScanCliRunner $runner */
$runner = $container->get(LibraryScanCliRunner::class);

exit($runner->run($scanJobId));

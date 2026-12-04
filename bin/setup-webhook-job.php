<?php

declare(strict_types=1);

/**
 * Writes one app's webhook for Setup's Automation step or for Update Webhooks on Settings, Status.
 *
 *     php bin/setup-webhook-job.php <save|move> <run id> <step>
 *
 * {@see \App\Web\Setup\SetupWebhookJobLauncher} starts one for each app of a run, detached, so the
 * request that asked answers at once. The job reads its app and address from the record of the run,
 * asks the app, records how the step ended, and tells the open pages through Mercure. See
 * {@see \App\Web\Setup\SetupWebhookJobRunner}.
 *
 * Exit codes: 0 = the step ended and is recorded, 1 = no such step is recorded, 2 = bad arguments.
 */

use App\Core\Utils\ResultHandler;
use App\Web\Setup\SetupWebhookJobKind;
use App\Web\Setup\SetupWebhookJobRunner;

require_once __DIR__ . '/_cli_bootstrap.php';

// FrankenPHP's php-cli puts its own name before the script in some versions, so the arguments
// are the ones after the script's own path.
$arguments = $GLOBALS['argv'] ?? [];
$arguments = is_array($arguments) ? array_values($arguments) : [];
$scriptAt = 0;
foreach ($arguments as $index => $argument) {
    if (is_string($argument) && basename($argument) === basename(__FILE__)) {
        $scriptAt = $index;
        break;
    }
}
$arguments = array_values(array_filter(array_slice($arguments, $scriptAt + 1), is_string(...)));

$kind = SetupWebhookJobKind::tryFrom($arguments[0] ?? '');
$runId = $arguments[1] ?? '';
$step = $arguments[2] ?? '';
if ($kind === null || preg_match('/^[0-9a-f]{16}$/', $runId) !== 1 || !ctype_digit($step)) {
    fwrite(STDERR, "Usage: php bin/setup-webhook-job.php <save|move> <run id> <step>\n");
    exit(2);
}

[, $container] = cli_boot();
/** @var ResultHandler $resultHandler */
$resultHandler = $container->get(ResultHandler::class);
/** @var SetupWebhookJobRunner $runner */
$runner = $container->get(SetupWebhookJobRunner::class);

$ended = $runner->runStep($kind, $runId, (int) $step)->log($resultHandler, 'setup-webhook-job');
fwrite(STDOUT, $ended->getMessage() . PHP_EOL);
exit($ended->isFailure() ? 1 : 0);

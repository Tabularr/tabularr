<?php

declare(strict_types=1);

use App\Notifications\NotificationWorker;

require_once __DIR__ . '/_cli_bootstrap.php';

/**
 * Sends every due notification and exits once nothing falls due soon.
 * A flush that wrote a delivery starts it, and the background runner starts it for a retry.
 */

[, $container] = cli_boot([
    'write-log-file' => true,
    'formatting' => false,
]);

/** @var NotificationWorker $worker */
$worker = $container->get(NotificationWorker::class);

exit($worker->run());

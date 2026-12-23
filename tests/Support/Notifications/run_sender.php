<?php

declare(strict_types=1);

/**
 * Runs the notification sender once with no lock, for
 * {@see \Tests\Integration\Notifications\NotificationSenderProcessTest}.
 *
 * `bin/notification-worker.php` takes the sender lock first, so two of them never send at
 * once on a data root where `flock()` locks. This script skips the lock, which is what two
 * senders on a data root where it does not lock amount to, so the test proves the claims
 * alone send each delivery once.
 *
 * Given a folder, it says there that it has started and waits for the test to let every sender
 * go, because a busy computer can start one sender only after another has sent everything.
 */

use App\Notifications\NotificationSender;

require_once dirname(__DIR__, 3) . '/bin/_cli_bootstrap.php';

[, $container] = cli_boot([
    'write-log-file' => true,
    'formatting' => false,
]);

/** @var NotificationSender $sender */
$sender = $container->get(NotificationSender::class);

$folder = (string) ($argv[1] ?? '');
if ($folder !== '') {
    touch($folder . '/started-' . getmypid());
    $until = time() + 90;
    while (!is_file($folder . '/go') && time() < $until) {
        usleep(10_000);
        clearstatcache();
    }
}

exit($sender->run(60, 0)->isSuccess() ? 0 : 1);

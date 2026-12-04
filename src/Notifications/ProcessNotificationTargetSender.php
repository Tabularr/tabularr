<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\Models\Result;

/**
 * A target type that receives each delivery by running a program on the server.
 *
 * The sender runs one such delivery at a time, after each round's HTTP requests, and holds
 * its claim for {@see timeLimitSeconds()} and the margin while the program runs.
 */
interface ProcessNotificationTargetSender extends NotificationTargetSender
{
    /**
     * Runs the program for this delivery to its end or its time limit.
     *
     * A failure is a run that never started because the target cannot be run as it stands,
     * such as a script that changed since it was switched on, and fails the delivery without
     * a retry. Its message names no secret.
     *
     * @return Result<NotificationProcessRun>
     */
    public function run(NotificationTarget $target, NotificationDelivery $delivery): Result;
}

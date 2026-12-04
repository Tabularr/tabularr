<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\Models\Result;

/**
 * A target type that receives each delivery as one HTTP POST.
 *
 * The sender sends the requests of several targets at once through
 * {@see \App\Core\Http\HttpClient::postEach()}, and reads each answer under the retry rules
 * every HTTP type shares.
 */
interface HttpNotificationTargetSender extends NotificationTargetSender
{
    /**
     * The request that carries this delivery, sent at `$timestamp`. A chat type finds the
     * message's poster only while `$outOfTime`, the round's poster budget, answers false.
     *
     * A failure is a target that cannot be sent to as it is stored, such as one with no
     * address, and fails the delivery without a retry. Its message names no secret.
     *
     * @param (\Closure(): bool)|null $outOfTime
     * @return Result<NotificationHttpRequest>
     */
    public function request(NotificationTarget $target, NotificationDelivery $delivery, int $timestamp, ?\Closure $outOfTime = null): Result;
}

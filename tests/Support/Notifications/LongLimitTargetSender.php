<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Core\Models\Result;
use App\Notifications\HttpNotificationTargetSender;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationHttpRequest;
use App\Notifications\NotificationTarget;

/** Posts the stored body to the target's `url` secret, and allows an attempt ten minutes. */
final class LongLimitTargetSender implements HttpNotificationTargetSender
{
    public const int TIME_LIMIT_SECONDS = 600;

    public function timeLimitSeconds(NotificationTarget $target): int
    {
        return self::TIME_LIMIT_SECONDS;
    }

    public function refusal(NotificationTarget $target): ?string
    {
        return null;
    }

    /** @return Result<NotificationHttpRequest> */
    public function request(NotificationTarget $target, NotificationDelivery $delivery, int $timestamp, ?\Closure $outOfTime = null): Result
    {
        $url = is_string($target->secrets['url'] ?? null) ? $target->secrets['url'] : '';

        return Result::successWithObject(new NotificationHttpRequest($url, [], $delivery->body));
    }
}

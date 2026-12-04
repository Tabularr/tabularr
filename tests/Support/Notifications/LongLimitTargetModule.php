<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetModule;

/**
 * A target type whose attempts may run for ten minutes, as a script's may, so a test can hold
 * a claim that a webhook would long since have abandoned.
 */
final class LongLimitTargetModule implements NotificationTargetModule
{
    public const string KIND = 'longlimit';

    public static function descriptors(): array
    {
        return [new NotificationTargetDescriptor(self::KIND, 'Long Limit', LongLimitTargetSender::class)];
    }

    public static function services(): array
    {
        return [LongLimitTargetSender::class];
    }
}

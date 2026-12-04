<?php

declare(strict_types=1);

namespace App\Notifications\Webhook;

use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetModule;

/** The Webhook target type, which posts the signed envelope to an address the user gives. */
final class WebhookTargetModule implements NotificationTargetModule
{
    public const string KIND = 'webhook';

    public static function descriptors(): array
    {
        return [new NotificationTargetDescriptor(self::KIND, 'Webhook', WebhookTargetSender::class)];
    }

    public static function services(): array
    {
        return [WebhookTargetSender::class];
    }
}

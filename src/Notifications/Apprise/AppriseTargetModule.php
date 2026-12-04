<?php

declare(strict_types=1);

namespace App\Notifications\Apprise;

use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetGroup;
use App\Notifications\NotificationTargetModule;

/** The Apprise target type, which hands each event to a configuration on an Apprise API server. */
final class AppriseTargetModule implements NotificationTargetModule
{
    public const string KIND = 'apprise';

    public static function descriptors(): array
    {
        return [new NotificationTargetDescriptor(self::KIND, 'Apprise', AppriseTargetSender::class, NotificationTargetGroup::Chat, logo: self::KIND)];
    }

    public static function services(): array
    {
        return [AppriseTargetSender::class];
    }
}

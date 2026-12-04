<?php

declare(strict_types=1);

namespace App\Notifications\Ntfy;

use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetGroup;
use App\Notifications\NotificationTargetModule;

/** The ntfy target type, which publishes each event to a topic on an ntfy server. */
final class NtfyTargetModule implements NotificationTargetModule
{
    public const string KIND = 'ntfy';

    public static function descriptors(): array
    {
        return [new NotificationTargetDescriptor(self::KIND, 'ntfy', NtfyTargetSender::class, NotificationTargetGroup::Chat, logo: self::KIND)];
    }

    public static function services(): array
    {
        return [NtfyTargetSender::class];
    }
}

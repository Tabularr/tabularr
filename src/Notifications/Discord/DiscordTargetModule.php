<?php

declare(strict_types=1);

namespace App\Notifications\Discord;

use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetGroup;
use App\Notifications\NotificationTargetModule;

/** The Discord target type, which posts each event's sentence to a channel webhook. */
final class DiscordTargetModule implements NotificationTargetModule
{
    public const string KIND = 'discord';

    public static function descriptors(): array
    {
        return [new NotificationTargetDescriptor(self::KIND, 'Discord', DiscordTargetSender::class, NotificationTargetGroup::Chat, logo: self::KIND)];
    }

    public static function services(): array
    {
        return [DiscordTargetSender::class];
    }
}

<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * The kinds Add Target offers first, each holding the target types that send that way. The
 * dialog lists a group only when a type in it is installed.
 */
enum NotificationTargetGroup: string
{
    case Webhook = 'webhook';
    case Chat = 'chat';
    case Script = 'script';

    /** The group's card name. */
    public function label(): string
    {
        return match ($this) {
            self::Webhook => 'Webhook',
            self::Chat => 'Chat and Push',
            self::Script => 'Script',
        };
    }

    /** The line under the card name, saying what a target of the group does. */
    public function line(): string
    {
        return match ($this) {
            self::Webhook => 'Post each event as signed JSON to an address you choose.',
            self::Chat => "Send each event's sentence to a chat channel or a phone.",
            self::Script => 'Run a script from the data folder for each event.',
        };
    }
}

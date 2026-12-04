<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * How an event reads to a person at a glance, which a chat or push type turns into its own
 * notification type or priority. The values are the Apprise API's notification types.
 */
enum NotificationTone: string
{
    case Info = 'info';
    case Success = 'success';
    case Warning = 'warning';
    case Failure = 'failure';
}

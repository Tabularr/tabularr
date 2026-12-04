<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * The one class of a target type that the composition root names, as a connection module is.
 *
 * `CoreDefinitions::NOTIFICATION_TARGET_MODULES` lists every module, and
 * {@see NotificationTargetTypes} validates their declarations when the container builds it.
 * Both methods are static and read no configuration, filesystem or request state.
 */
interface NotificationTargetModule
{
    /** @return list<NotificationTargetDescriptor> one per target type, in the order the page lists them */
    public static function descriptors(): array;

    /** @return list<class-string<NotificationTargetSender>> the services that send for these types */
    public static function services(): array;
}

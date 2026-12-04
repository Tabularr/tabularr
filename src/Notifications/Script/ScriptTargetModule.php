<?php

declare(strict_types=1);

namespace App\Notifications\Script;

use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetGroup;
use App\Notifications\NotificationTargetModule;

/** The Script target type, which runs a file from the data folder's scripts for each event. */
final class ScriptTargetModule implements NotificationTargetModule
{
    public const string KIND = NotificationTarget::SCRIPT_KIND;

    public static function descriptors(): array
    {
        return [new NotificationTargetDescriptor(self::KIND, 'Script', ScriptTargetSender::class, NotificationTargetGroup::Script)];
    }

    public static function services(): array
    {
        return [ScriptTargetSender::class];
    }
}

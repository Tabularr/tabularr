<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetGroup;
use App\Web\Config\Icon;

/**
 * A notification target type's mark: its service's {@see Logo}, else its group's icon, else
 * its initial. Add Target's tiles and the Targets list draw the same mark, so a type looks
 * alike in both. A Chat and Push type always names a logo, so its group has no icon.
 */
final class NotificationTargetMark
{
    /** The icon classes a type of the group shows when it has no logo of its own, or ''. */
    public static function groupIcon(NotificationTargetGroup $group): string
    {
        return match ($group) {
            NotificationTargetGroup::Webhook => Icon::CustomWebhookSource->classes(),
            NotificationTargetGroup::Script => Icon::CustomCommandSource->classes(),
            NotificationTargetGroup::Chat => '',
        };
    }

    /**
     * The 28px settings mark of a stored target's type.
     *
     * @param NotificationTargetDescriptor|null $type The type, or null for a kind no module declares.
     * @param string $kind The stored kind, whose initial stands in for an unknown type.
     */
    public static function html(?NotificationTargetDescriptor $type, string $kind): string
    {
        if ($type !== null && Logo::exists($type->logo)) {
            return '<span class="settings-mark" aria-hidden="true">' . Logo::html($type->logo, class: 'settings-mark__logo') . '</span>';
        }
        $icon = $type === null ? '' : self::groupIcon($type->group);
        $inner = $icon !== '' ? '<i class="' . ViewEscape::escape($icon) . '"></i>' : ViewEscape::escape(strtoupper(substr($kind, 0, 1)));

        return '<span class="settings-mark settings-mark--letter" aria-hidden="true">' . $inner . '</span>';
    }
}

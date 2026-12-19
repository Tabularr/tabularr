<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/** A {@see Callout} with its tone's icon and an escaped text message, which draws the names it marks. */
final class StatusCallout
{
    /**
     * Renders a compact callout with its tone's icon, using StatusError for danger.
     *
     * The `info` tone draws the accent callout, because the info blue marks help.
     *
     * @param 'success'|'warning'|'danger'|'info' $tone
     */
    public static function html(
        string $tone,
        string $message,
        bool $small = true,
        bool $alert = false,
    ): string {
        [$calloutTone, $icon] = match ($tone) {
            'success' => [CalloutTone::Success, Icon::StatusSuccess],
            'warning' => [CalloutTone::Warning, Icon::StatusWarning],
            'danger'  => [CalloutTone::Danger, Icon::StatusError],
            default   => [CalloutTone::Accent, Icon::StatusInfo],
        };

        return Callout::html(
            OptionName::marked($message),
            $calloutTone,
            $icon,
            small: $small,
            attributes: $alert ? ['role' => 'alert'] : [],
        );
    }

    /** Renders a page error with StatusError and announces its message as an alert. */
    public static function error(string $message): string
    {
        return self::html('danger', $message, small: false, alert: true);
    }
}

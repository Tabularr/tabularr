<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Library\Cleanup\HeldLibraries;
use App\Web\Config\SettingsDestination;

/**
 * A message with the page it names linked, when it is the refusal of a library change while a
 * removal of libraries is held.
 *
 * It is the server's twin of `app/held-libraries`.
 */
final class HeldLibrariesLink
{
    /** The message escaped, with its link. Every other message is escaped alone. */
    public static function html(string $message): string
    {
        $escaped = ViewEscape::escape($message);
        if (!str_contains($message, HeldLibraries::REASON)) {
            return $escaped;
        }

        return str_replace(AppLink::text(SettingsDestination::Status), AppLink::html(SettingsDestination::Status, section: 'health'), $escaped);
    }
}

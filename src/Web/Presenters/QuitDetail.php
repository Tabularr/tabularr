<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\AppVersion;
use App\Core\Platform\HostPlatform;

/** The second sentence of the Quit confirm: what stops, and where the app is opened again. */
final class QuitDetail
{
    /** Only Windows has a Start menu and the tray program that starts the app again. */
    public static function text(HostPlatform $platform): string
    {
        return 'Running tasks are interrupted. Open ' . AppVersion::NAME . ' again '
            . ($platform->isWindows() ? 'from the Start menu or the tray.' : 'to start it.');
    }
}

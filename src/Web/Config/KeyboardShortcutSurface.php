<?php

declare(strict_types=1);

namespace App\Web\Config;

/**
 * Where a keyboard shortcut runs: in a browser tab and the desktop app, or the desktop app alone.
 */
enum KeyboardShortcutSurface: string
{
    case Both = 'both';
    case Desktop = 'desktop';
}

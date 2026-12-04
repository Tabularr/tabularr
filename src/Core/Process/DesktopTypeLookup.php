<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * The desktop's own answer to what type a file is, the one `xdg-open` picks a program by.
 *
 * {@see DesktopOpener} asks it on Linux, where a file whose extension the desktop has no glob
 * for is typed by its content. It is an interface so a test can answer without a desktop.
 */
interface DesktopTypeLookup
{
    /** The type's name, such as `video/x-matroska`, or null when the desktop gives none. */
    public function typeOf(string $path): ?string;
}

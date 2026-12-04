<?php

declare(strict_types=1);

/**
 * Makes `unlink()` refuse a write probe's file inside `App\Core\Files`, as a share that grants
 * create and not delete does.
 *
 * A test requires it in a process of its own, because a function defined in a namespace stays
 * for the rest of the process.
 */

namespace Tests\Support\Files {
    final class ProbeDeleteRefused
    {
        /** Whether a probe file's delete is refused, or PHP's own delete runs. */
        public static bool $active = true;
    }
}

namespace App\Core\Files {
    function unlink(string $path): bool
    {
        if (\Tests\Support\Files\ProbeDeleteRefused::$active && str_contains($path, '.write-probe-')) {
            return false;
        }

        return \unlink($path);
    }
}

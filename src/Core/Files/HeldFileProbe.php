<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Answers whether another program holds a file open without sharing reads.
 *
 * It is a port so the handling of such a file can be tested on a host where no program can
 * hold one. Production binds {@see NativeHeldFileProbe}.
 */
interface HeldFileProbe
{
    /** Whether an open of `$path` for reading fails because another program holds it without read sharing. */
    public function isHeldWithoutReadSharing(string $path): bool;
}

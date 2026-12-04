<?php

declare(strict_types=1);

namespace App\Config\Writing;

/** Refuses config replacement in an isolated cleanup test. */
function rename(string $from, string $to): bool
{
    return false;
}

/** Refuses temporary config cleanup in an isolated cleanup test. */
function unlink(string $path): bool
{
    return false;
}

<?php

declare(strict_types=1);

namespace App\Core\Progress;

use Override;

/**
 * The no-op {@see WorkProgressListener}.
 *
 * It is the default for every service that accepts one, so a caller with no interest in
 * progress passes nothing and the service still has a real object to call. No loop carries a
 * null check.
 */
final class NullWorkProgress implements WorkProgressListener
{
    #[Override]
    public function advance(int $done, int $total, string $detail = ''): void
    {
        // Empty because progress is not being observed.
    }

    #[Override]
    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        // Empty because progress is not being observed.
    }
}

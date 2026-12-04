<?php

declare(strict_types=1);

namespace Tests\Support\MediaInfo;

use App\MediaInfo\Worker\WorkHold;
use Override;

/** A {@see WorkHold} a test grows by hand, holding every path that starts with a prefix. */
final class PrefixWorkHold implements WorkHold
{
    private ?string $prefix = null;

    private int $version = 0;

    /** Holds every path that starts with `$prefix` from now on. */
    public function holdUnder(string $prefix): void
    {
        $this->prefix = $prefix;
        $this->version++;
    }

    #[Override]
    public function version(): int
    {
        return $this->version;
    }

    #[Override]
    public function holds(string $filePath): bool
    {
        return $this->prefix !== null && str_starts_with($filePath, $this->prefix);
    }
}

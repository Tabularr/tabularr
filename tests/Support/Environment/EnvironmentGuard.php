<?php

declare(strict_types=1);

namespace Tests\Support\Environment;

/** The snapshots of the suites and the test that run now, the innermost last. */
final class EnvironmentGuard
{
    /** @var list<EnvironmentSnapshot> */
    private array $snapshots = [];

    public function begins(): void
    {
        $this->snapshots[] = EnvironmentSnapshot::take();
    }

    public function ends(): void
    {
        array_pop($this->snapshots)?->putBack();
    }
}

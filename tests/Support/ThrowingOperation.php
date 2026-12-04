<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * An operation whose only behavior is to fail.
 *
 * {@see \App\MediaServer\Notify\RequestPacer} records a request's finish instant in a `finally`,
 * so a request that died still starts the gap behind it. A server that has just failed is the
 * one least able to take the next request immediately. Pinning that needs an operation which
 * really throws, and the suite has to be able to call the hazard it fences.
 *
 * It is a named class rather than an inline closure for the reason
 * {@see \Tests\Unit\Core\Background\FakeDuty} is one. The throw is allowlisted by class name in
 * phpstan.neon, which keeps the exemption to this one double instead of spreading it over a
 * whole test class.
 */
final class ThrowingOperation
{
    public int $calls = 0;

    public function __invoke(): void
    {
        $this->calls++;

        throw new RuntimeException('offline');
    }
}

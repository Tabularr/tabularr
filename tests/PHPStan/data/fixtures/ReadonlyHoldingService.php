<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

/** A readonly class whose readonly parameter itself takes a service. */
final readonly class ReadonlyHoldingService
{
    public function __construct(
        private ReadonlyWithInterface $inner,
    ) {}
}

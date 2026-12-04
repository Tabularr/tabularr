<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

/** A readonly service: its dependency is an interface. */
final readonly class ReadonlyWithInterface
{
    public function __construct(
        private SomeServiceInterface $service,
    ) {}
}

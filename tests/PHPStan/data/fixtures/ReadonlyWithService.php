<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

/** A readonly service: its dependency is a class that is not readonly. */
final readonly class ReadonlyWithService
{
    public function __construct(
        private MutableService $service,
    ) {}
}

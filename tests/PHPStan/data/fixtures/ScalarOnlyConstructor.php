<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

final class ScalarOnlyConstructor
{
    public function __construct(
        public readonly int $start,
        public readonly int $end,
    ) {}
}

<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

final class HasClassDependency
{
    public function __construct(
        private readonly MutableService $dep,
    ) {}
}

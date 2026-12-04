<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

final class HasOptionalClassDep
{
    public function __construct(
        private readonly ?NoConstructor $dep = null,
    ) {}
}

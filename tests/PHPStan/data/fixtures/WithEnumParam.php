<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

final class WithEnumParam
{
    public function __construct(
        private readonly SomeEnum $mode,
    ) {}
}

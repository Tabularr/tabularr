<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

final class WithClosureParam
{
    /** @param \Closure(): bool $predicate */
    public function __construct(
        private readonly \Closure $predicate,
    ) {}
}

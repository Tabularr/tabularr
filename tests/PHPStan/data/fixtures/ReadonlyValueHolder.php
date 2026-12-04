<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

/** A value two levels deep: readonly, carrying a readonly value. */
final readonly class ReadonlyValueHolder
{
    public function __construct(
        public ReadonlyValue $value,
    ) {}
}

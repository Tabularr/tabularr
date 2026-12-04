<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

/** A service: it holds mutable state. */
final class MutableService
{
    private int $calls = 0;

    public function call(): int
    {
        return ++$this->calls;
    }
}

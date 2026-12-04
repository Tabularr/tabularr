<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\fixtures;

/** A value: readonly, carrying only another value, an enum and an engine object. */
final readonly class ReadonlyValue
{
    public function __construct(
        public ScalarOnlyConstructor $range,
        public SomeEnum $kind,
        public \DateTimeImmutable $at,
    ) {}
}

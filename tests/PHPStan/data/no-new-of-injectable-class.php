<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use Tests\PHPStan\data\fixtures\HasClassDependency;
use Tests\PHPStan\data\fixtures\HasOptionalClassDep;
use Tests\PHPStan\data\fixtures\MutableService;
use Tests\PHPStan\data\fixtures\NoConstructor;
use Tests\PHPStan\data\fixtures\ReadonlyHoldingService;
use Tests\PHPStan\data\fixtures\ReadonlyValue;
use Tests\PHPStan\data\fixtures\ReadonlyValueHolder;
use Tests\PHPStan\data\fixtures\ReadonlyWithInterface;
use Tests\PHPStan\data\fixtures\ReadonlyWithService;
use Tests\PHPStan\data\fixtures\ScalarOnlyConstructor;
use Tests\PHPStan\data\fixtures\SomeEnum;
use Tests\PHPStan\data\fixtures\WithClosureParam;
use Tests\PHPStan\data\fixtures\WithEnumParam;

/**
 * Regular service class. NOT allowlisted.  Every `new` that targets a class
 * with a class-typed constructor dependency must be flagged.
 */
final class RegularService
{
    /** Allowed: zero-arg constructor means no deps. */
    public function createNoConstructor(): void
    {
        $obj = new NoConstructor();
    }

    /** Allowed: all required params are scalars (value object). */
    public function createValueObject(): void
    {
        $range = new ScalarOnlyConstructor(1, 3);
    }

    /** Flagged: constructor requires a class-typed dependency. */
    public function createWithDependency(): void
    {
        $service = new HasClassDependency(new MutableService());
    }

    /** Allowed: the class-typed param has a default (optional. Not a hard dep). */
    public function createWithOptionalDep(): void
    {
        $obj = new HasOptionalClassDep();
    }

    /** Allowed: Closure params are callable factories, not service deps. */
    public function createWithClosure(): void
    {
        $obj = new WithClosureParam(fn() => true);
    }

    /** Allowed: enum params are value types. */
    public function createWithEnum(): void
    {
        $obj = new WithEnumParam(SomeEnum::A);
    }

    /** Allowed: a readonly value, and a readonly value carrying one. */
    public function createValues(ReadonlyValue $value): void
    {
        $holder = new ReadonlyValueHolder($value);
    }

    /** Flagged: each takes a service, directly or through a readonly holder. */
    public function createReadonlyServices(ReadonlyWithInterface $inner, MutableService $service): void
    {
        $a = new ReadonlyWithService($service);
        $b = new ReadonlyHoldingService($inner);
    }
}

/**
 * Allowlisted caller. All `new` expressions inside this class are permitted
 * regardless of the target's constructor signature (container build / factory).
 */
final class AllowedFactory
{
    /** Allowed: the caller is in the allowlist. */
    public function build(): HasClassDependency
    {
        return new HasClassDependency(new MutableService());
    }
}

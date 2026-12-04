<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Kernel\Bootstrap;

// ---------------------------------------------------------------------------
// Flagged: type-hint in constructor parameter
// ---------------------------------------------------------------------------

/** Flagged: constructor injects Bootstrap (type-hint). */
final class ServiceWithBootstrapInConstructor
{
    public function __construct(
        private readonly Bootstrap $bootstrap, // flagged
    ) {
    }
}

// ---------------------------------------------------------------------------
// Flagged: type-hint in method parameter
// ---------------------------------------------------------------------------

/** Flagged: method parameter type-hints Bootstrap. */
final class ServiceWithBootstrapInMethod
{
    public function doThing(Bootstrap $bootstrap): void // flagged
    {
    }
}

// ---------------------------------------------------------------------------
// Not flagged: file-scope usage (entry-point script)
// ---------------------------------------------------------------------------

// This lives at file scope. No enclosing class. So it is exempt.
$bootstrap = new Bootstrap();

// ---------------------------------------------------------------------------
// Not flagged: allowlisted class
// ---------------------------------------------------------------------------

/** Not flagged: WebKernel is allowlisted. */
final class WebKernel
{
    public function __construct(
        private readonly Bootstrap $bootstrap,
    ) {
    }

    public function boot(): object
    {
        Bootstrap::something();

        return new class {
            public function build(): object
            {
                return new Bootstrap();
            }
        };
    }
}

// ---------------------------------------------------------------------------
// Not flagged: uses a different, unrelated class
// ---------------------------------------------------------------------------

final class ServiceWithOtherBootstrap
{
    public function __construct(
        private readonly \Some\Other\Bootstrap $other, // not flagged. Different FQN
    ) {
    }
}

// ---------------------------------------------------------------------------
// Flagged: expressions that name Bootstrap inside a class
// ---------------------------------------------------------------------------

final class ServiceWithBootstrapStaticCall
{
    public function run(): void
    {
        Bootstrap::something(); // flagged
    }
}

final class ServiceWithNewBootstrap
{
    public function run(): object
    {
        return new Bootstrap(); // flagged
    }
}

final class ServiceWithBootstrapInstanceof
{
    public function run(object $candidate): bool
    {
        return $candidate instanceof Bootstrap; // flagged
    }
}

final class ServiceWithBootstrapClassConstant
{
    public function run(): string
    {
        return Bootstrap::class; // flagged
    }
}

final class ServiceWithBootstrapStaticProperty
{
    public function run(): mixed
    {
        return Bootstrap::$instance; // flagged
    }
}

final class ServiceWithBootstrapInAnonymousClass
{
    public function run(): object
    {
        return new class {
            public function run(): object
            {
                return new Bootstrap(); // flagged
            }
        };
    }
}

// ---------------------------------------------------------------------------
// Not flagged: expressions at file scope
// ---------------------------------------------------------------------------

$fileScopeCall = Bootstrap::something();
$fileScopeCheck = $bootstrap instanceof Bootstrap;

// ---------------------------------------------------------------------------
// Flagged: an anonymous class at file scope is still a class body
// ---------------------------------------------------------------------------

$fileScopeService = new class {
    public function run(): object
    {
        return new Bootstrap(); // flagged
    }
};

// ---------------------------------------------------------------------------
// Flagged once per line, in any letter case
// ---------------------------------------------------------------------------

final class ServiceWithBootstrapTwiceOnOneLine
{
    public function swap(Bootstrap $current): Bootstrap // flagged once
    {
        return new \app\kernel\bootstrap(); // flagged
    }
}

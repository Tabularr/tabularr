<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use RuntimeException;

/**
 * This class is NOT in the allowlist. Every throw inside it must be flagged.
 */
final class UnrelatedService
{
    /** Flagged: plain throw in a regular service method. */
    public function doWork(): void
    {
        throw new RuntimeException('something went wrong');
    }

    /** Flagged: throw inside an if-guard. */
    public function guardClause(?string $value): string
    {
        if ($value === null) {
            throw new RuntimeException('value is required');
        }
        return $value;
    }

    /** Flagged: throw via null-coalesce (Throw_ as an expression, not statement). */
    public function nullCoalesceThrow(?string $value): string
    {
        return $value ?? throw new RuntimeException('value is required');
    }
}

/**
 * This class is explicitly allowlisted via the rule's constructor argument.
 * All throws inside it must pass silently.
 */
final class AllowedBootstrapClass
{
    public function boot(): void
    {
        throw new RuntimeException('fatal bootstrap error');
    }

    public function getThing(): object
    {
        return $this->thing ?? throw new RuntimeException('not initialized');
    }
}

/**
 * Any class extending Throwable is automatically exempt. Its purpose is to
 * surface fatal conditions, so throws inside its own methods are legitimate.
 */
final class MyCustomException extends RuntimeException
{
    public function __construct(string $message = '')
    {
        parent::__construct($message);
        // throw is implied via the exception hierarchy. Allowed.
    }
}

/**
 * ENTRY POINT: file-scope code, no enclosing class. Not flagged. A bin/*.php or
 * web/index.php script has no Result chain to return into, so a fatal ends here.
 * src/ and tests/ are PSR-4, so nothing in them can reach this exemption.
 */
if (($GLOBALS['argv'] ?? null) === null) {
    throw new RuntimeException('entry point: nowhere left to return a failure to');
}

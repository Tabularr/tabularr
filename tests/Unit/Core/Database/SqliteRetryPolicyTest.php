<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteRetryPolicy;
use PHPUnit\Framework\TestCase;

final class SqliteRetryPolicyTest extends TestCase
{
    public function testDefaultConstruction(): void
    {
        $policy = new SqliteRetryPolicy(5, 100000);
        self::assertSame(5, $policy->attempts());
        self::assertSame(100000, $policy->baseDelayUs());
    }

    public function testClampsAttemptsToMinimumOne(): void
    {
        $policy = new SqliteRetryPolicy(0, 1000);
        self::assertSame(1, $policy->attempts());
    }

    public function testClampsAttemptsNegative(): void
    {
        $policy = new SqliteRetryPolicy(-5, 1000);
        self::assertSame(1, $policy->attempts());
    }

    public function testClampsBaseDelayToMinimumOne(): void
    {
        $policy = new SqliteRetryPolicy(3, 0);
        self::assertSame(1, $policy->baseDelayUs());
    }

    public function testDefaultWritePolicy(): void
    {
        $policy = SqliteRetryPolicy::defaultWrite();
        self::assertSame(5, $policy->attempts());
        self::assertSame(100000, $policy->baseDelayUs());
    }

    public function testDefaultReadPolicy(): void
    {
        $policy = SqliteRetryPolicy::defaultRead();
        self::assertSame(3, $policy->attempts());
        self::assertSame(50000, $policy->baseDelayUs());
    }

    public function testReadWritePoliciesAreDifferent(): void
    {
        $write = SqliteRetryPolicy::defaultWrite();
        $read = SqliteRetryPolicy::defaultRead();

        self::assertNotSame($write->attempts(), $read->attempts());
    }
}

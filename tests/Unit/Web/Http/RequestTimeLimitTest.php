<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\RequestTimeLimit;
use PHPUnit\Framework\TestCase;

/**
 * A step that waits on one outside app runs under the configured limit, or under as long as the
 * step's own waits can take when the limit is shorter, and the configured limit is put back after it.
 * TaskTimeLimitOwnershipTest reads that the limit is put back in a `finally`, whatever the step does.
 */
final class RequestTimeLimitTest extends TestCase
{
    private string $saved = '0';

    protected function setUp(): void
    {
        $this->saved = (string) ini_get('max_execution_time');
    }

    protected function tearDown(): void
    {
        set_time_limit((int) $this->saved);
    }

    public function testAStepGetsAsLongAsItsWaitsWhenTheLimitIsShorter(): void
    {
        set_time_limit(30);

        $during = (new RequestTimeLimit())->step(70, static fn(): string => (string) ini_get('max_execution_time'));

        self::assertSame('70', $during);
        self::assertSame('30', ini_get('max_execution_time'), 'the configured limit is back after the step');
    }

    public function testAStepKeepsALongerLimit(): void
    {
        set_time_limit(300);

        self::assertSame('300', (new RequestTimeLimit())->step(70, static fn(): string => (string) ini_get('max_execution_time')));
        self::assertSame('300', ini_get('max_execution_time'));
    }

    public function testNoLimitStaysNone(): void
    {
        set_time_limit(0);

        self::assertSame('0', (new RequestTimeLimit())->step(70, static fn(): string => (string) ini_get('max_execution_time')));
        self::assertSame('0', ini_get('max_execution_time'));
    }
}

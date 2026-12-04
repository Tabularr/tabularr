<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\NetworkAccessDecision;
use PHPUnit\Framework\TestCase;

/** The two refusal codes, which say which condition failed. */
final class NetworkAccessDecisionTest extends TestCase
{
    public function testAnAllowedDecisionCarriesNoCode(): void
    {
        $decision = NetworkAccessDecision::allow();

        self::assertTrue($decision->allowed);
        self::assertSame(['', ''], [$decision->code, $decision->reason]);
    }

    public function testEachRefusalNamesItsCondition(): void
    {
        $remote = NetworkAccessDecision::refuseRemote();
        $password = NetworkAccessDecision::refuseWithoutPassword();

        self::assertFalse($remote->allowed);
        self::assertFalse($password->allowed);
        self::assertSame('remote_access_refused', $remote->code);
        self::assertSame('remote_access_needs_password', $password->code);
        self::assertStringContainsString('local network only', $remote->reason);
        self::assertStringContainsString('password', $password->reason);
    }
}

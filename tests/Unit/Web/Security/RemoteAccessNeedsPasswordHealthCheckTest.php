<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\RemoteAccessNeedsPasswordHealthCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The health check for Network Access set to Anywhere while no password is set. */
final class RemoteAccessNeedsPasswordHealthCheckTest extends TestCase
{
    public function testRaisesTheRowForAnywhereWithoutAPassword(): void
    {
        $issues = $this->check('anywhere', 'none')->issues();

        self::assertCount(1, $issues);
        self::assertSame(RemoteAccessNeedsPasswordHealthCheck::KEY, $issues[0]->key);
        self::assertSame('Remote access needs a password', $issues[0]->title);
        self::assertStringStartsWith('Devices outside the local network are refused until a password is set', $issues[0]->message);
        self::assertSame('/settings/security', $issues[0]->actionUrl);
        self::assertFalse($issues[0]->dismissable);
    }

    /** @return array<string, array{string, string}> */
    public static function quietStates(): array
    {
        return [
            'local only without a password' => ['local_only', 'none'],
            'local only with a password'    => ['local_only', 'forms'],
            'anywhere with a password'      => ['anywhere', 'forms'],
            'anywhere with Basic'           => ['anywhere', 'basic'],
            'an unknown value reads local'  => ['everywhere', 'none'],
        ];
    }

    #[DataProvider('quietStates')]
    public function testSaysNothingOtherwise(string $access, string $method): void
    {
        self::assertSame([], $this->check($access, $method)->issues());
    }

    private function check(string $access, string $method): RemoteAccessNeedsPasswordHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityNetworkAccess')->willReturn($access);
        $config->method('getSecurityAuthenticationMethod')->willReturn($method);
        $config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $config->method('getSecurityTrustedProxies')->willReturn('');
        $config->method('settingInt')->willReturn(0);

        return new RemoteAccessNeedsPasswordHealthCheck(new AuthPolicyFactory($config), $config);
    }
}

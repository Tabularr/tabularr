<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Web\Security\AuthPolicyFactory;
use PHPUnit\Framework\TestCase;

final class AuthPolicyFactoryTest extends TestCase
{
    private ?string $savedRemoteAddr = null;

    protected function setUp(): void
    {
        $saved = $_SERVER['REMOTE_ADDR'] ?? null;
        $this->savedRemoteAddr = is_string($saved) ? $saved : null;
    }

    protected function tearDown(): void
    {
        if ($this->savedRemoteAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->savedRemoteAddr;
        }
    }

    /** The direct peer counts as a trusted proxy only while it is inside a saved, non-empty list. */
    public function testThePeerIsATrustedProxyOnlyWhenTheListNamesIt(): void
    {
        $answers = [];
        foreach ([['192.168.1.2', '192.168.1.2'], ['192.168.1.0/24', '192.168.1.9'], ['192.168.1.2', '192.168.1.20'], ['', '127.0.0.1']] as [$list, $peer]) {
            $_SERVER['REMOTE_ADDR'] = $peer;
            $answers[] = $this->factory($list)->peerIsTrustedProxy();
        }

        self::assertSame([true, true, false, false], $answers);
    }

    private function factory(string $trustedProxies): AuthPolicyFactory
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityTrustedProxies')->willReturn($trustedProxies);

        return new AuthPolicyFactory($config);
    }
}

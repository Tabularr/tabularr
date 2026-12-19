<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Core\Utils\NameMark;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\ClientAddress;
use App\Web\Security\UntrustedProxyHealthCheck;
use App\Web\Security\UntrustedProxySighting;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

/** The health check for a local peer that relays requests without being a trusted proxy. */
final class UntrustedProxyHealthCheckTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = UnusedTempPath::with('untrusted-proxy-', '.json');
    }

    protected function tearDown(): void
    {
        UnusedTempPath::sweep($this->path);
    }

    public function testSaysNothingWithoutASighting(): void
    {
        self::assertSame([], $this->check('')->issues());
    }

    public function testNamesTheUnlistedProxy(): void
    {
        $this->sighting()->record(new ClientAddress('172.18.0.5', '172.18.0.5', true));

        $issues = $this->check('')->issues();

        self::assertCount(1, $issues);
        self::assertSame(UntrustedProxyHealthCheck::KEY, $issues[0]->key);
        self::assertSame('A proxy is not in Trusted Proxies', $issues[0]->title);
        self::assertStringStartsWith('Requests from 172.18.0.5 carry a forwarded client address', $issues[0]->message);
        self::assertStringEndsWith(NameMark::fromStars('If a reverse proxy runs at 172.18.0.5, add it to *Trusted Proxies*.'), $issues[0]->message);
        self::assertSame('/settings/security#network', $issues[0]->actionUrl);
    }

    public function testGoesQuietOnceTheProxyIsListed(): void
    {
        $this->sighting()->record(new ClientAddress('172.18.0.5', '172.18.0.5', true));

        self::assertSame([], $this->check('172.16.0.0/12')->issues());
    }

    private function sighting(): UntrustedProxySighting
    {
        return new UntrustedProxySighting($this->path, '100');
    }

    private function check(string $trustedProxies): UntrustedProxyHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturn('none');
        $config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $config->method('getSecurityTrustedProxies')->willReturn($trustedProxies);
        $config->method('settingInt')->willReturn(0);

        return new UntrustedProxyHealthCheck($this->sighting(), new AuthPolicyFactory($config));
    }
}

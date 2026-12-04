<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\TriggerCallerReaderFactory;

/** Who a request to a trigger is from, which decides whether its refusal counts for the health list. */
final class TriggerCallerReaderTest extends TestCase
{
    /** @var array<mixed> */
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>, string, bool}> */
    public static function callers(): iterable
    {
        $sonarr = ['user-agent' => 'Sonarr/4.0.16.2944 (debian 13)', 'host' => 'nas:7676'];
        yield 'a Sonarr on the local network' => [['REMOTE_ADDR' => '192.168.1.20'], $sonarr, '192.168.1.20', true];
        yield 'a container' => [['REMOTE_ADDR' => '172.18.0.4'], $sonarr, '172.18.0.4', true];
        yield 'a Sonarr on this machine' => [['REMOTE_ADDR' => '127.0.0.1'], $sonarr, '127.0.0.1', true];
        yield "this machine's public address" => [['REMOTE_ADDR' => TriggerCallerReaderFactory::OWN_ADDRESS], $sonarr, TriggerCallerReaderFactory::OWN_ADDRESS, true];
        yield 'an allowed network' => [['REMOTE_ADDR' => '100.70.1.2'], $sonarr, '100.70.1.2', true];
        yield 'the internet' => [['REMOTE_ADDR' => '203.0.113.9'], $sonarr, '203.0.113.9', false];
        yield 'an IPv6 address by its /64' => [['REMOTE_ADDR' => '2001:db8:1:2:aaaa::5'], $sonarr, '2001:db8:1:2::/64', false];
        yield 'a trusted proxy naming a local caller' => [['REMOTE_ADDR' => '10.9.9.9', 'HTTP_X_FORWARDED_FOR' => '192.168.1.20'], $sonarr, '192.168.1.20', true];
        yield 'a trusted proxy naming a stranger' => [['REMOTE_ADDR' => '10.9.9.9', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'], $sonarr, '203.0.113.9', false];
        yield 'a trusted proxy naming nobody' => [['REMOTE_ADDR' => '10.9.9.9', 'HTTP_X_FORWARDED_FOR' => 'unknown'], $sonarr, '', false];
        yield 'an unlisted proxy' => [['REMOTE_ADDR' => '192.168.1.30', 'HTTP_X_FORWARDED_FOR' => '192.168.1.20'], $sonarr, '', false];
        yield 'a relay on this computer' => [['REMOTE_ADDR' => '127.0.0.1'], ['host' => 'tabularr.example.com'], '', false];
        yield 'no address' => [[], $sonarr, '', false];
        yield 'a browser' => [['REMOTE_ADDR' => '192.168.1.20'], ['user-agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/144.0'], '', false];
        yield "a page's request over HTTPS" => [['REMOTE_ADDR' => '192.168.1.20'], ['user-agent' => 'curl/8', 'sec-fetch-site' => 'cross-site'], '', false];
        yield "a page's post" => [['REMOTE_ADDR' => '192.168.1.20'], ['user-agent' => 'curl/8', 'origin' => 'https://example.com'], '', false];
        yield 'a PowerShell script' => [['REMOTE_ADDR' => '192.168.1.20'], ['user-agent' => 'Mozilla/5.0 (Windows NT; Windows NT 10.0; en-US) WindowsPowerShell/5.1.19041.1'], '192.168.1.20', true];
        yield 'a program that names itself nothing' => [['REMOTE_ADDR' => '192.168.1.20'], [], '192.168.1.20', true];
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $headers
     */
    #[DataProvider('callers')]
    public function testWhoTheCallerIs(array $server, array $headers, string $address, bool $isNear): void
    {
        $_SERVER = $server;

        $caller = TriggerCallerReaderFactory::create($this->config('100.64.0.0/10'))->read(new Request('POST', '/hooks/triggers/7', [], $headers));

        self::assertSame($address, $caller->address);
        self::assertSame($isNear, $caller->isNear);
    }

    /** A hand-edited network that covers every address allows nobody, as the network gate reads it. */
    public function testANetworkThatCoversEveryAddressIsNotNear(): void
    {
        $_SERVER = ['REMOTE_ADDR' => '203.0.113.9'];

        $caller = TriggerCallerReaderFactory::create($this->config('0.0.0.0/0'))->read(new Request('POST', '/hooks/triggers/7'));

        self::assertFalse($caller->isNear);
    }

    private function config(string $allowedNetworks): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityTrustedProxies')->willReturn('10.9.9.9');
        $config->method('getSecurityAllowedNetworks')->willReturn($allowedNetworks);
        $config->method('fileSettingInt')->willReturn(7676);

        return $config;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\EnvironmentProxy;
use App\Core\Http\OutboundDestinationPolicy;
use App\Core\Net\PortHolder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Net\FixedPortSocketTable;

/**
 * No request reaches a link-local, metadata, unspecified, multicast or broadcast address, and
 * none reaches this app's own port on this computer unless the app is calling itself.
 * Loopback and LAN addresses stay reachable on every other port.
 */
final class OutboundDestinationPolicyTest extends TestCase
{
    use BuildsDestinationPolicy;

    private const int APP_PORT = 7676;

    /** @return iterable<string, array{string, string}> */
    public static function alwaysRefused(): iterable
    {
        yield 'IPv4 metadata' => ['169.254.169.254', 'a cloud metadata address'];
        yield 'container metadata' => ['169.254.170.2', 'a cloud metadata address'];
        yield 'Alibaba metadata' => ['100.100.100.200', 'a cloud metadata address'];
        yield 'IPv6 metadata' => ['fd00:ec2::254', 'a cloud metadata address'];
        yield 'IPv4 link-local' => ['169.254.10.20', 'a link-local address'];
        yield 'IPv6 link-local' => ['fe80::1', 'a link-local address'];
        yield 'IPv6 link-local with a zone' => ['fe80::1%eth0', 'a link-local address'];
        yield 'IPv4 unspecified' => ['0.0.0.0', 'an unspecified address'];
        yield 'IPv6 unspecified' => ['::', 'an unspecified address'];
        yield 'IPv4 multicast' => ['239.255.255.250', 'a multicast address'];
        yield 'IPv6 multicast' => ['ff02::1', 'a multicast address'];
        yield 'broadcast' => ['255.255.255.255', 'a broadcast address'];
        yield 'IPv4-mapped metadata' => ['::ffff:169.254.169.254', 'a cloud metadata address'];
        yield 'IPv4-mapped metadata in hex' => ['::ffff:a9fe:a9fe', 'a cloud metadata address'];
        yield 'NAT64 metadata' => ['64:ff9b::a9fe:a9fe', 'a cloud metadata address'];
    }

    #[DataProvider('alwaysRefused')]
    public function testAnAddressNoRequestMayReachIsRefusedOnEveryPortEvenForTheAppItself(string $address, string $phrase): void
    {
        $policy = self::destinationPolicy(self::APP_PORT);

        foreach ([80, 443, self::APP_PORT] as $port) {
            $refusal = $policy->refusal($address, '192.0.2.50', $port, true);
            self::assertNotNull($refusal, $address . ' port ' . $port);
            self::assertStringContainsString($phrase, $refusal);
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function reachable(): iterable
    {
        yield 'Sonarr on loopback' => ['127.0.0.1', 8989];
        yield 'Plex on IPv6 loopback' => ['::1', 32400];
        yield 'Apprise on another loopback address' => ['127.0.0.53', 8000];
        yield 'Jellyfin on the LAN' => ['192.168.1.10', 8096];
        yield 'Radarr on a 10 network' => ['10.0.0.5', 7878];
        yield 'another computer on Tabularr\'s port' => ['192.168.1.99', self::APP_PORT];
        yield 'ntfy on unique-local IPv6' => ['fd12:3456::7', 80];
        yield 'a public host' => ['203.0.113.10', 443];
        yield 'a Tailscale peer' => ['100.101.102.103', 443];
    }

    #[DataProvider('reachable')]
    public function testLoopbackLanAndPublicAddressesStayReachable(string $address, int $port): void
    {
        self::assertNull(self::destinationPolicy(self::APP_PORT, ['192.168.1.56'])->refusal($address, '192.0.2.50', $port, false));
    }

    /** @return iterable<string, array{string, string}> */
    public static function thisComputer(): iterable
    {
        yield 'IPv4 loopback' => ['127.0.0.1', '127.0.0.1'];
        yield 'another loopback address' => ['127.0.0.2', '127.0.0.1'];
        yield 'IPv6 loopback' => ['::1', '::1'];
        yield 'this computer on the LAN' => ['192.168.1.56', '192.168.1.56'];
        yield 'an address the list has not caught up with' => ['10.9.8.7', '10.9.8.7'];
    }

    #[DataProvider('thisComputer')]
    public function testThisAppsOwnPortOnThisComputerIsRefused(string $address, string $localAddress): void
    {
        $refusal = self::destinationPolicy(self::APP_PORT, ['192.168.1.56'])->refusal($address, $localAddress, self::APP_PORT, false);

        self::assertSame('Tabularr sends no request to ' . $address . ' port 7676, which is its own port on this computer.', $refusal);
    }

    #[DataProvider('thisComputer')]
    public function testTheAppReachesItsOwnPortWhenItIsCallingItself(string $address, string $localAddress): void
    {
        self::assertNull(self::destinationPolicy(self::APP_PORT, ['192.168.1.56'])->refusal($address, $localAddress, self::APP_PORT, true));
    }

    public function testAnAddressLiteralIsJudgedBeforeAnythingConnects(): void
    {
        $policy = self::destinationPolicy(self::APP_PORT);

        self::assertNotNull($policy->refusalForUrl('http://169.254.169.254/latest/meta-data/', false));
        self::assertNotNull($policy->refusalForUrl('http://[fe80::1]:8080/', false));
        self::assertNotNull($policy->refusalForUrl('http://127.0.0.1:7676/ui/desktop/open', false));
        self::assertNull($policy->refusalForUrl('http://127.0.0.1:7676/ui/system/memory/idle-release', true));
        self::assertNull($policy->refusalForUrl('http://127.0.0.1:8989/api/v3/system/status', false));
    }

    public function testADefaultPortIsTheSchemesPort(): void
    {
        self::assertNotNull(self::destinationPolicy(443)->refusalForUrl('https://127.0.0.1/', false));
        self::assertNull(self::destinationPolicy(443)->refusalForUrl('http://127.0.0.1/', false));
        self::assertNotNull(self::destinationPolicy(80)->refusalForUrl('http://[::1]/', false));
    }

    public function testANameIsLeftToTheHookThatSeesTheAddressItResolvedTo(): void
    {
        self::assertNull(self::destinationPolicy(self::APP_PORT)->refusalForUrl('http://localhost:7676/', false));
        self::assertNull(self::destinationPolicy(self::APP_PORT)->refusalForUrl('http://metadata.example/', false));
    }

    public function testTheHookAbortsARefusedHopAndSaysWhy(): void
    {
        $refusal = null;
        $hook = self::destinationPolicy(self::APP_PORT)->hook(false, $refusal);

        self::assertSame(CURL_PREREQFUNC_OK, $hook(null, '192.168.1.10', '192.168.1.56', 8989, 40000));
        self::assertNull($refusal);
        self::assertSame(CURL_PREREQFUNC_ABORT, $hook(null, '169.254.169.254', '192.168.1.56', 80, 40001));
        self::assertSame('Tabularr sends no request to 169.254.169.254, which is a cloud metadata address.', $refusal);
    }

    /**
     * The app calling itself sends its own token, so its hook asks who holds the port, and a
     * connection another program holds is aborted before the request.
     */
    public function testTheAppCallingItselfSendsNothingToAnotherProgramOnItsPort(): void
    {
        $refusal = null;
        $hook = self::destinationPolicy(self::APP_PORT, [], new PortHolder(new FixedPortSocketTable(FixedPortSocketTable::OTHER_PROGRAM)))->hook(true, $refusal);

        self::assertSame(CURL_PREREQFUNC_ABORT, $hook(null, '127.0.0.1', '127.0.0.1', self::APP_PORT, 50000));
        self::assertSame('Another program holds port 7676 on this computer, so nothing was sent to it.', $refusal);
    }

    public function testTheAppCallingItselfReachesItsPortWhileTheServerHoldsIt(): void
    {
        $refusal = null;
        $hook = self::destinationPolicy(self::APP_PORT, [], new PortHolder(new FixedPortSocketTable(FixedPortSocketTable::SERVER)))->hook(true, $refusal);

        self::assertSame(CURL_PREREQFUNC_OK, $hook(null, '127.0.0.1', '127.0.0.1', self::APP_PORT, 50000));
        self::assertNull($refusal);
    }

    /** Another service on loopback is the user's own setup, and the port's holder is not asked about it. */
    public function testARequestThatIsNotTheAppCallingItselfDoesNotAskWhoHoldsThePort(): void
    {
        $refusal = null;
        $hook = self::destinationPolicy(self::APP_PORT, [], new PortHolder(new FixedPortSocketTable(FixedPortSocketTable::OTHER_PROGRAM)))->hook(false, $refusal);

        self::assertSame(CURL_PREREQFUNC_OK, $hook(null, '127.0.0.1', '127.0.0.1', 8989, 50000));
        self::assertNull($refusal);
    }

    public function testTheRawCurlHookRefusesOnlyTheAddressesNoRequestMayReach(): void
    {
        $refusal = null;
        $hook = OutboundDestinationPolicy::alwaysRefusedHook($refusal);

        self::assertSame(CURL_PREREQFUNC_OK, $hook(null, '127.0.0.1', '127.0.0.1', self::APP_PORT, 40000));
        self::assertNull($refusal);
        self::assertSame(CURL_PREREQFUNC_ABORT, $hook(null, 'fe80::1', 'fe80::2', 443, 40001));
        self::assertStringContainsString('a link-local address', (string) $refusal);
    }

    public function testThisRuntimesCurlHasTheHookTheCheckNeeds(): void
    {
        $version = curl_version();

        self::assertGreaterThanOrEqual(0x075000, is_array($version) ? $version['version_number'] : 0, 'The destination check needs libcurl 7.80 or later.');
    }
    public function testBehindAProxyEveryAddressTheHostResolvesToIsJudged(): void
    {
        $proxy = new EnvironmentProxy(['all_proxy' => 'http://192.168.1.2:3128'], static fn(string $host): array => match ($host) {
            'cdn.example' => ['203.0.113.7', '198.51.100.9'],
            'split.example' => ['203.0.113.7', '169.254.169.254'],
            default => [],
        });
        $policy = self::destinationPolicy(self::APP_PORT);

        self::assertNull($policy->refusalBehindProxy('https://cdn.example/a.jpg', $proxy, false));
        self::assertSame('Tabularr sends no request to 169.254.169.254, which is a cloud metadata address.', $policy->refusalBehindProxy('http://split.example/', $proxy, false));
        self::assertSame('Tabularr sends no request to 127.0.0.1 port 7676, which is its own port on this computer.', $policy->refusalBehindProxy('http://127.0.0.1:7676/', $proxy, false));
        self::assertNull($policy->refusalBehindProxy('http://127.0.0.1:7676/', $proxy, true));
        self::assertStringContainsString('cannot look up the name', (string) $policy->refusalBehindProxy('http://unknown.example/', $proxy, false));
    }

    public function testTheRawCurlHookJudgesTheHostAProxyCarriesTheRequestTo(): void
    {
        $proxy = new EnvironmentProxy(['https_proxy' => 'http://192.168.1.2:3128'], static fn(string $host): array => $host === 'imds.example' ? ['169.254.169.254'] : ['203.0.113.7']);
        $refusal = null;
        $hook = OutboundDestinationPolicy::alwaysRefusedHook($refusal, $proxy);

        $loopback = curl_init('https://localhost:3000/.well-known/mercure');
        self::assertInstanceOf(\CurlHandle::class, $loopback);
        self::assertSame(CURL_PREREQFUNC_OK, $hook($loopback, '127.0.0.1', '127.0.0.1', 3000, 40000));
        self::assertNull($refusal);

        $handle = curl_init('https://imds.example/latest/meta-data/');
        self::assertInstanceOf(\CurlHandle::class, $handle);
        self::assertSame(CURL_PREREQFUNC_ABORT, $hook($handle, '192.168.1.2', '192.168.1.56', 3128, 40001));
        self::assertSame('Tabularr sends no request to 169.254.169.254, which is a cloud metadata address.', $refusal);
    }
}

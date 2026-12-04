<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Core\AppAddress;
use App\Core\Net\ThisMachineNames;
use App\Web\Security\AppHostNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** Which `Host` values name the app, from each source of its names. */
final class AppHostNamesTest extends TestCase
{
    /** The names a Debian server answers to, as {@see ThisMachineNames::readLocal()} and the runner's {@see ThisMachineNames::readResolved()} would list them. */
    private const array MACHINE = ['debian13', 'debian13.lab.example', 'debian13.local', '192.168.1.56'];

    /** @return iterable<string, array{string}> */
    public static function addresses(): iterable
    {
        yield 'this computer\'s address' => ['192.168.1.56:7676'];
        yield 'another IPv4 address, such as a published container port' => ['10.0.0.5:7676'];
        yield 'an IPv4 address with no port' => ['10.0.0.5'];
        yield 'an IPv6 address' => ['[2001:db8::5]:7676'];
        yield 'the IPv6 loopback' => ['[::1]:7676'];
        yield 'a Tailscale address' => ['100.101.102.103:7676'];
        yield 'localhost' => ['localhost:7676'];
        yield 'a .localhost name' => ['tabularr.localhost:7676'];
    }

    /** A page served from an address cannot change it, so every IP literal names the app, as do the loopback names. */
    #[DataProvider('addresses')]
    public function testEveryAddressAndTheLoopbackNamesNameTheApp(string $host): void
    {
        self::assertTrue($this->names()->accepts($host, false));
        self::assertTrue($this->names(inContainer: true)->accepts($host, false), 'in a container too');
    }

    /** @return iterable<string, array{string}> */
    public static function machineNames(): iterable
    {
        yield 'host name' => ['debian13:7676'];
        yield 'host name in capitals' => ['DEBIAN13:7676'];
        yield 'fully qualified name with the root dot' => ['debian13.lab.example.:7676'];
        yield '.local name' => ['debian13.local'];
    }

    /** This computer's own names name the app outside a container. */
    #[DataProvider('machineNames')]
    public function testThisComputersNamesNameTheApp(string $host): void
    {
        self::assertTrue($this->names()->accepts($host, false));
    }

    /** Inside a container the host's names are unknown, so a name read inside it does not count. */
    #[DataProvider('machineNames')]
    public function testThisComputersNamesDoNotCountInAContainer(string $host): void
    {
        self::assertFalse($this->names(inContainer: true)->accepts($host, false));
    }

    /** @return iterable<string, array{string}> */
    public static function foreignNames(): iterable
    {
        yield 'a rebinding page\'s name' => ['app.sa.test:7676'];
        yield 'a public name' => ['evil.example'];
        yield 'a name that only starts like this computer\'s' => ['debian13.evil.example'];
        yield 'a name with a userinfo trick' => ['debian13@evil.example'];
        yield 'not a host at all' => ['<script>'];
        yield 'an unclosed IPv6 bracket' => ['[::1'];
    }

    /** Any other name is refused, from every source. */
    #[DataProvider('foreignNames')]
    public function testAnotherNameDoesNotNameTheApp(string $host): void
    {
        self::assertFalse($this->names(allowed: 'tabularr.example.com', appAddress: 'https://media.example.com')->accepts($host, false));
    }

    /** Tabularr Address names the app, by its host alone, inside a container too. */
    public function testTheAppAddressHostNamesTheApp(): void
    {
        $names = $this->names(appAddress: 'https://Media.Example.com:8443/', inContainer: true);

        self::assertTrue($names->accepts('media.example.com', false));
        self::assertTrue($names->accepts('media.example.com:443', false));
        self::assertFalse($names->accepts('example.com', false));
    }

    /** The allowed list names the app, in any spelling of a listed name, inside a container too. */
    public function testTheAllowedListNamesTheApp(): void
    {
        $names = $this->names(allowed: ' Tabularr.Example.com. , nas', inContainer: true);

        self::assertTrue($names->accepts('tabularr.example.com:7676', false));
        self::assertTrue($names->accepts('NAS', false));
        self::assertFalse($names->accepts('other.example.com', false));
    }

    /** A listed trusted proxy forwards the name it answers to, so whatever it sends is served. */
    public function testATrustedProxysRequestIsServedUnderAnyName(): void
    {
        self::assertTrue($this->names()->accepts('public.example.net', true));
    }

    /** A request with no Host names nothing a browser could borrow, as a browser always sends one. */
    public function testAMissingHostIsServed(): void
    {
        self::assertTrue($this->names()->accepts('', false));
    }

    /** A save asks about a list it has not written. */
    public function testAcceptsUnderUsesTheGivenList(): void
    {
        $names = $this->names(allowed: 'old.example.com');

        self::assertTrue($names->acceptsUnder('new.example.com', false, ['new.example.com']));
        self::assertFalse($names->acceptsUnder('old.example.com', false, ['new.example.com']));
    }

    /** A list keeps the host names, in one spelling, once each, and names the entries it cannot read. */
    public function testAListIsReadInOneSpelling(): void
    {
        self::assertSame(['a.example.com', 'nas'], AppHostNames::parseList('A.example.com., nas, , a.example.com, http://x/'));
        self::assertSame(['http://x/', 'b c'], AppHostNames::invalidEntries('a.example.com, http://x/, b c'));
        self::assertSame('nas, a.example.com', AppHostNames::withName('nas', 'a.example.com'));
        self::assertSame('nas', AppHostNames::withName('NAS', 'nas'));
    }

    /** A Host header's name is read without its port and refused as unreadable when it is not a host. */
    public function testTheHostIsReadWithoutItsPort(): void
    {
        self::assertSame('debian13', AppHostNames::hostOf('Debian13:7676'));
        self::assertSame('2001:db8::5', AppHostNames::hostOf('[2001:db8::5]:7676'));
        self::assertSame('', AppHostNames::hostOf('a b'));
        self::assertSame('', AppHostNames::hostOf(str_repeat('a', 254)));
    }

    /** @return iterable<string, array{string, string, ?int, string}> */
    public static function originsOnAnotherPort(): iterable
    {
        yield 'the same address on another port' => ['http', '192.168.1.56', 8090, '192.168.1.56:7676'];
        yield 'the same address with no port, so 80' => ['http', '192.168.1.56', null, '192.168.1.56:7676'];
        yield 'loopback on another port' => ['http', '127.0.0.1', 9000, '192.168.1.56:7676'];
        yield 'localhost on another port' => ['http', 'localhost', 3000, 'localhost:7676'];
        yield "this computer's name on another port" => ['http', 'debian13', 8080, '192.168.1.56:7676'];
        yield 'a listed name on another port' => ['http', 'tabularr.example.com', 8080, 'tabularr.example.com:7676'];
        yield 'https with no port, so 443' => ['https', 'tabularr.example.com', null, 'tabularr.example.com:7676'];
        yield 'the IPv6 loopback on another port' => ['http', '[::1]', 9000, '[::1]:7676'];
    }

    /** When Host carries a port, an origin on another port is another service on the same host, whatever its name. */
    #[DataProvider('originsOnAnotherPort')]
    public function testAnOriginOnAnotherPortIsNotTheApp(string $scheme, string $host, ?int $port, string $hostHeader): void
    {
        self::assertFalse($this->names(allowed: 'tabularr.example.com')->acceptsOrigin($scheme, $host, $port, $hostHeader));
    }

    /** @return iterable<string, array{string, string, ?int, string}> */
    public static function originsOnTheAppsPort(): iterable
    {
        yield 'the page itself' => ['http', '192.168.1.56', 7676, '192.168.1.56:7676'];
        yield 'loopback' => ['http', '127.0.0.1', 7676, '192.168.1.56:7676'];
        yield "this computer's name" => ['http', 'debian13', 7676, '192.168.1.56:7676'];
        yield 'a listed name' => ['http', 'tabularr.example.com', 7676, '192.168.1.56:7676'];
        yield 'https on 443 written out' => ['https', 'tabularr.example.com', null, 'tabularr.example.com:443'];
        yield 'http on 80 written out' => ['http', '192.168.1.56', null, '192.168.1.56:80'];
        yield 'the IPv6 loopback' => ['http', '[::1]', 7676, '[::1]:7676'];
    }

    /** An origin on the port Host names is the app's own page by the usual host rules. */
    #[DataProvider('originsOnTheAppsPort')]
    public function testAnOriginOnTheAppsPortIsTheApp(string $scheme, string $host, ?int $port, string $hostHeader): void
    {
        self::assertTrue($this->names(allowed: 'tabularr.example.com')->acceptsOrigin($scheme, $host, $port, $hostHeader));
    }

    /** A Host with no port, as a proxy that forwards only the name sends it, leaves any port to the host rules. */
    public function testAHostWithNoPortComparesNoPort(): void
    {
        $names = $this->names(allowed: 'tabularr.example.com');

        self::assertTrue($names->acceptsOrigin('https', 'media.example.net', 8443, 'media.example.net'));
        self::assertTrue($names->acceptsOrigin('http', 'tabularr.example.com', 8080, '192.168.1.56'));
        self::assertFalse($names->acceptsOrigin('http', 'evil.example', 7676, '192.168.1.56'));
    }

    /**
     * Behind a proxy that sends its own Host, Tabularr Address's own scheme, host and port name the
     * page, and nothing else about that name does.
     */
    public function testAppAddressNamesThePageBehindAProxyThatSendsItsOwnHost(): void
    {
        $names = $this->names(appAddress: 'https://Media.Example.com/');

        self::assertTrue($names->acceptsOrigin('https', 'media.example.com', null, '127.0.0.1:7676'));
        self::assertTrue($names->acceptsOrigin('https', 'media.example.com', 443, '127.0.0.1:7676'));
        self::assertFalse($names->acceptsOrigin('http', 'media.example.com', null, '127.0.0.1:7676'));
        self::assertFalse($names->acceptsOrigin('https', 'media.example.com', 8443, '127.0.0.1:7676'));
        self::assertTrue($this->names(appAddress: 'http://nas:8080')->acceptsOrigin('http', 'nas', 8080, '127.0.0.1:7676'));
    }

    /** A Host header's port is read in every spelling, and none is read from a bare IPv6 address or a bad port. */
    public function testThePortOfAHostHeader(): void
    {
        self::assertSame(7676, AppHostNames::portOf('debian13:7676'));
        self::assertSame(7676, AppHostNames::portOf('[2001:db8::5]:7676'));
        self::assertNull(AppHostNames::portOf('[2001:db8::5]'));
        self::assertNull(AppHostNames::portOf('2001:db8::5'));
        self::assertNull(AppHostNames::portOf('debian13'));
        self::assertNull(AppHostNames::portOf('debian13:x'));
        self::assertNull(AppHostNames::portOf('debian13:99999'));
        self::assertSame(443, AppHostNames::defaultPort('HTTPS'));
        self::assertSame(80, AppHostNames::defaultPort('http'));
    }

    private function names(string $allowed = '', string $appAddress = '', bool $inContainer = false): AppHostNames
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturnCallback(static fn(string $key): string => match ($key) {
            AppHostNames::SETTING => $allowed,
            AppAddress::KEY       => $appAddress,
            default               => '',
        });

        return new AppHostNames(
            new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => self::MACHINE),
            $config,
            new AppAddress($config),
            $inContainer,
        );
    }
}

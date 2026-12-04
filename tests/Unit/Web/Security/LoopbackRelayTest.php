<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Core\Net\ThisMachineNames;
use App\Web\Http\Request;
use App\Web\Security\ClientAddress;
use App\Web\Security\LoopbackRelay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** Which loopback visits name another machine or port, the mark a relay on this computer leaves. */
final class LoopbackRelayTest extends TestCase
{
    /** The names the lab's Debian target answers to, as {@see ThisMachineNames::readLocal()} and the runner's {@see ThisMachineNames::readResolved()} would list them. */
    private const array NAMES = ['debian13', 'debian13.lab.example', 'debian13.local', '192.168.1.56', '127.0.0.1', '::1', 'fe80::be24:11ff:fe2a:1b3c'];

    /** @return iterable<string, array{string}> */
    public static function ownHosts(): iterable
    {
        yield 'localhost' => ['localhost:7676'];
        yield 'loopback address' => ['127.0.0.1:7676'];
        yield 'another loopback address' => ['127.0.1.1:7676'];
        yield 'IPv6 loopback' => ['[::1]:7676'];
        yield 'a .localhost name' => ['tabularr.localhost:7676'];
        yield 'host name' => ['debian13:7676'];
        yield 'host name in capitals' => ['DEBIAN13:7676'];
        yield 'fully qualified name' => ['debian13.lab.example:7676'];
        yield 'fully qualified name with the root dot' => ['debian13.lab.example.:7676'];
        yield '.local name' => ['debian13.local:7676'];
    }

    /** A browser on this computer uses one of its names or a loopback address and the served port. */
    #[DataProvider('ownHosts')]
    public function testAnOwnNameAndTheServedPortIsNotARelay(string $host): void
    {
        self::assertNull($this->relay()->foreignHostOf($this->request($host), $this->loopback()));
    }

    /** @return iterable<string, array{string}> */
    public static function foreignHosts(): iterable
    {
        yield 'socat on another port' => ['192.168.1.56:8090'];
        yield 'ssh -R on a server elsewhere' => ['192.168.1.59:8091'];
        yield 'ssh -R on the same port number elsewhere' => ['vps.example.net:7676'];
        yield 'a public name through a header-stripping proxy' => ['tabularr.example.com'];
        yield 'another name with no port' => ['vps.example.net'];
        yield 'localhost on another port' => ['localhost:8090'];
        yield 'a port that is not a number' => ['debian13:http'];
        yield "this computer's LAN address, which a browser on it reaches from that address" => ['192.168.1.56:7676'];
        yield "this computer's LAN address with no port" => ['192.168.1.56'];
        yield "this computer's host name with no port, as a proxy on port 80 of this computer passes it" => ['debian13'];
        yield "this computer's fully qualified name with no port" => ['debian13.lab.example'];
        yield "this computer's .local name with no port" => ['debian13.local'];
        yield 'localhost with no port, as a proxy on port 80 of this computer may pass it' => ['localhost'];
        yield 'the loopback address with no port' => ['127.0.0.1'];
        yield 'IPv6 loopback with no port' => ['[::1]'];
        yield 'a .localhost name with no port' => ['tabularr.localhost'];
        yield "this computer's link-local IPv6 address" => ['[fe80::be24:11ff:fe2a:1b3c]:7676'];
    }

    /**
     * A loopback visit that asks for another name or port is named, host and port as asked. So
     * is one that asks for this computer's own network address, because only a relay listening
     * there hands it in from loopback.
     */
    #[DataProvider('foreignHosts')]
    public function testAnotherNameOrPortIsARelay(string $host): void
    {
        self::assertSame($host, $this->relay()->foreignHostOf($this->request($host), $this->loopback()));
    }

    /** A visit that is not from loopback is not this rule's, however it is addressed. */
    public function testAVisitFromAnotherAddressIsNotJudged(): void
    {
        $lan = ClientAddress::fromGlobals(['REMOTE_ADDR' => '192.168.1.59'], []);

        self::assertNull($this->relay()->foreignHostOf($this->request('192.168.1.56:8090'), $lan));
    }

    /** A proxy that names its visitor is judged by the proxy rules instead. */
    public function testAVisitThatNamesItsVisitorIsNotJudged(): void
    {
        foreach (['x-forwarded-for' => '203.0.113.9', 'forwarded' => 'for=203.0.113.9', 'x-real-ip' => '203.0.113.9'] as $header => $value) {
            $request = new Request('GET', '/', [], ['host' => 'tabularr.example.com', $header => $value]);
            $client = ClientAddress::fromGlobals(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_' . strtoupper(str_replace('-', '_', $header)) => $value], ['127.0.0.1/32']);

            self::assertNull($this->relay()->foreignHostOf($request, $client), $header);
        }
    }

    /** A loopback peer with no forwarded header that is a listed proxy is still judged, as a header-stripping proxy is a relay. */
    public function testAListedProxyThatNamesNoVisitorIsJudged(): void
    {
        $client = ClientAddress::fromGlobals(['REMOTE_ADDR' => '127.0.0.1'], ['127.0.0.1/32']);

        self::assertSame('tabularr.example.com', $this->relay()->foreignHostOf($this->request('tabularr.example.com'), $client));
    }

    /** Inside a container the host's names are unknown, so nothing is judged. */
    public function testNothingIsJudgedInsideAContainer(): void
    {
        self::assertNull($this->relay(inContainer: true)->foreignHostOf($this->request('192.168.1.56:8090'), $this->loopback()));
    }

    /** A request without a Host header asks for nothing. */
    public function testAMissingHostIsNotJudged(): void
    {
        self::assertNull($this->relay()->foreignHostOf(new Request('GET', '/'), $this->loopback()));
    }

    /** Under FrankenPHP the Host reaches the app only in the server parameters, and it is read there. */
    public function testTheHostIsReadAsFrankenPhpHandsItOver(): void
    {
        $request = Request::fromInputs(
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/settings/status', 'HTTP_HOST' => '192.168.1.56:8090'],
            [],
            [],
            ['User-Agent' => 'curl/8.14.1', 'Accept' => '*/*'],
            static fn(): string => '',
        );

        self::assertSame('192.168.1.56:8090', $this->relay()->foreignHostOf($request, $this->loopback()));
    }

    /** A Host header that is not a host name is reported without its text. */
    public function testAnUnreadableHostIsReportedWithoutItsText(): void
    {
        self::assertSame('an unreadable address', $this->relay()->foreignHostOf($this->request('<script>:7676'), $this->loopback()));
    }

    /**
     * An install served on port 80 or 443 is asked for by its name with no port, because a browser
     * leaves out the port of its scheme, so the name alone is this computer's there.
     */
    public function testAnInstallOnTheSchemesOwnPortTakesItsNameWithNoPort(): void
    {
        foreach ([80, 443] as $port) {
            foreach (['debian13', 'localhost', '127.0.0.1', '[::1]'] as $host) {
                self::assertNull($this->relay(port: $port)->foreignHostOf($this->request($host), $this->loopback()), "{$host} on {$port}");
            }
        }
    }

    /** The served port is the setting, so an install on another port judges by that port. */
    public function testTheServedPortComesFromTheSetting(): void
    {
        $relay = $this->relay(port: 8811);

        self::assertNull($relay->foreignHostOf($this->request('localhost:8811'), $this->loopback()));
        self::assertSame('localhost:7676', $relay->foreignHostOf($this->request('localhost:7676'), $this->loopback()));
    }

    /** @return iterable<string, array{string, array<string, string>, bool}> */
    public static function visitors(): iterable
    {
        yield 'a browser on this computer' => ['127.0.0.1', ['host' => 'localhost:7676'], true];
        yield 'a browser on this computer by its name' => ['::1', ['host' => 'debian13:7676'], true];
        yield 'a relay on this computer on another port' => ['127.0.0.1', ['host' => 'debian13:8090'], false];
        yield 'a relay on this computer at its network address' => ['127.0.0.1', ['host' => '192.168.1.56:7676'], false];
        yield 'a proxy nobody listed, naming its visitor' => ['127.0.0.1', ['host' => 'localhost:7676', 'x-forwarded-for' => '203.0.113.9'], false];
        yield 'a device on the local network' => ['192.168.1.59', ['host' => '192.168.1.56:7676'], false];
    }

    /**
     * "On this computer" is loopback with no relay spotted, the one rule every desktop surface asks.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('visitors')]
    public function testOnThisComputerIsLoopbackWithNoRelaySpotted(string $peer, array $headers, bool $onThisComputer): void
    {
        $server = ['REMOTE_ADDR' => $peer];
        if (isset($headers['x-forwarded-for'])) {
            $server['HTTP_X_FORWARDED_FOR'] = $headers['x-forwarded-for'];
        }
        $client = ClientAddress::fromGlobals($server, []);

        self::assertSame($onThisComputer, $this->relay()->isOnThisComputer(new Request('GET', '/', [], $headers), $client));
    }

    /** @return iterable<string, array{string, string, array<string, string>, bool}> */
    public static function visitorsBeforeSettings(): iterable
    {
        yield 'localhost' => ['127.0.0.1', 'localhost:7676', [], true];
        yield 'the loopback address on another port' => ['127.0.0.1', '127.0.0.1:8811', [], true];
        yield 'IPv6 loopback' => ['::1', '[::1]:7676', [], true];
        yield 'a .localhost name with no port' => ['127.0.0.1', 'tabularr.localhost', [], true];
        yield 'a relay at a network address' => ['127.0.0.1', '192.168.1.56:7676', [], false];
        yield 'a relay by its name' => ['127.0.0.1', 'debian13:8090', [], false];
        yield 'a public name through a header-stripping proxy' => ['127.0.0.1', 'tabularr.example.com', [], false];
        yield 'no host' => ['127.0.0.1', '', [], false];
        yield 'a proxy that names its visitor' => ['127.0.0.1', 'localhost:7676', ['HTTP_X_FORWARDED_FOR' => '203.0.113.9'], false];
        yield 'a proxy that names its visitor another way' => ['127.0.0.1', 'localhost:7676', ['HTTP_FORWARDED' => 'for=203.0.113.9'], false];
        yield 'another computer that writes localhost' => ['192.168.1.59', 'localhost:7676', [], false];
    }

    /**
     * An answer that goes out before the settings admits loopback under a loopback name alone.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('visitorsBeforeSettings')]
    public function testBeforeTheSettingsOnlyALoopbackNameIsThisComputer(string $peer, string $host, array $headers, bool $onThisComputer): void
    {
        self::assertSame($onThisComputer, LoopbackRelay::isOnThisComputerBeforeSettings(['REMOTE_ADDR' => $peer, 'HTTP_HOST' => $host] + $headers));
    }

    /** Every surface that offers or does something on this computer asks the one rule, so no second definition drifts. */
    public function testOnlyThisRuleAsksWhetherAVisitorIsLoopback(): void
    {
        $callers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $code = $file instanceof \SplFileInfo && $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (preg_match('/->isSameMachine\(\)/', $code) === 1) {
                $callers[] = $file->getFilename();
            }
        }

        self::assertSame(['LoopbackRelay.php'], $callers);
    }

    private function relay(bool $inContainer = false, int $port = 7676): LoopbackRelay
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingInt')->willReturn($port);

        return new LoopbackRelay(new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => self::NAMES), $config, $inContainer);
    }

    private function request(string $host): Request
    {
        return new Request('GET', '/settings/status', [], ['host' => $host]);
    }

    private function loopback(): ClientAddress
    {
        return ClientAddress::fromGlobals(['REMOTE_ADDR' => '127.0.0.1'], []);
    }
}

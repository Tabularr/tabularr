<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\EnvironmentProxy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A proxy from the environment carries a request as libcurl decides it does, and a proxied
 * request's host is looked up on this computer so its target can be judged.
 */
final class EnvironmentProxyTest extends TestCase
{
    /**
     * @param array<string, string> $environment
     * @param array<string, list<string>> $names
     */
    private static function proxy(array $environment, array $names = []): EnvironmentProxy
    {
        return new EnvironmentProxy($environment, static fn(string $host): array => $names[$host] ?? []);
    }

    /** @return iterable<string, array{array<string, string>, string, bool}> */
    public static function cases(): iterable
    {
        yield 'no variable' => [[], 'http://sonarr.example/', false];
        yield 'http_proxy carries http' => [['http_proxy' => 'http://proxy:3128'], 'http://sonarr.example/', true];
        yield 'http_proxy leaves https alone' => [['http_proxy' => 'http://proxy:3128'], 'https://sonarr.example/', false];
        yield 'https_proxy carries https' => [['https_proxy' => 'http://proxy:3128'], 'https://sonarr.example/', true];
        yield 'HTTPS_PROXY carries https' => [['HTTPS_PROXY' => 'http://proxy:3128'], 'https://sonarr.example/', true];
        yield 'all_proxy carries both' => [['all_proxy' => 'socks5://proxy:1080'], 'http://sonarr.example/', true];
        yield 'ALL_PROXY carries both' => [['ALL_PROXY' => 'socks5://proxy:1080'], 'https://sonarr.example/', true];
        yield 'no_proxy names the host' => [['all_proxy' => 'http://proxy:3128', 'no_proxy' => 'sonarr.example'], 'http://sonarr.example/', false];
        yield 'no_proxy names a parent domain' => [['all_proxy' => 'http://proxy:3128', 'no_proxy' => '.example'], 'http://sonarr.example/', false];
        yield 'NO_PROXY names the host' => [['all_proxy' => 'http://proxy:3128', 'NO_PROXY' => 'other.lan, sonarr.example'], 'http://sonarr.example/', false];
        yield 'no_proxy suffix is a whole label' => [['all_proxy' => 'http://proxy:3128', 'no_proxy' => 'ample'], 'http://sonarr.example/', true];
        yield 'no_proxy star names every host' => [['all_proxy' => 'http://proxy:3128', 'no_proxy' => '*'], 'http://sonarr.example/', false];
        yield 'no_proxy address' => [['all_proxy' => 'http://proxy:3128', 'no_proxy' => '192.168.1.10'], 'http://192.168.1.10:8989/', false];
        yield 'no_proxy block' => [['all_proxy' => 'http://proxy:3128', 'no_proxy' => '192.168.0.0/16'], 'http://192.168.1.10:8989/', false];
        yield 'no_proxy block misses' => [['all_proxy' => 'http://proxy:3128', 'no_proxy' => '10.0.0.0/8'], 'http://192.168.1.10:8989/', true];
        yield 'no_proxy IPv6 address' => [['all_proxy' => 'http://proxy:3128', 'no_proxy' => 'fd00::5'], 'http://[fd00::5]:8989/', false];
        yield 'no_proxy IPv6 address in brackets names nothing' => [['all_proxy' => 'http://proxy:3128', 'no_proxy' => '[fd00::5]'], 'http://[fd00::5]:8989/', true];
        yield 'no_proxy with a port names nothing' => [['all_proxy' => 'http://proxy:3128', 'no_proxy' => 'sonarr.example:8989'], 'http://sonarr.example:8989/', true];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('cases')]
    public function testAProxyCarriesARequestAsLibcurlDecides(array $environment, string $url, bool $carries): void
    {
        self::assertSame($carries, self::proxy($environment)->carries($url));
    }

    /**
     * Each `no_proxy` value and URL beside whether libcurl sent the request through the proxy,
     * measured with libcurl 8.20.0 on Windows and 8.23.0 in the Linux runtime, which agreed.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function libcurlReadings(): iterable
    {
        $cases = [
            ['169.254.169.254', 'http://[::ffff:169.254.169.254]/x', true],
            ['169.254.0.0/16', 'http://[::ffff:169.254.169.254]/x', true],
            ['::ffff:169.254.169.254', 'http://[::ffff:169.254.169.254]/x', false],
            ['2001:db8::1', 'http://[2001:db8::1]/x', false],
            ['[2001:db8::1]', 'http://[2001:db8::1]/x', true],
            ['2001:db8::/32', 'http://[2001:db8::1]/x', false],
            ['2001:db8::/0', 'http://[2001:db8::1]/x', true],
            ['::/0', 'http://[2001:db8::1]/x', true],
            ['10.0.0.0/8', 'http://10.1.2.3/x', false],
            ['10.0.0.0/0', 'http://10.1.2.3/x', true],
            ['0.0.0.0/0', 'http://10.1.2.3/x', true],
            ['10.1.2.3/32', 'http://10.1.2.3/x', false],
            ['10.1.2.3/33', 'http://10.1.2.3/x', true],
            ['10.1.2.3', 'http://[::ffff:10.1.2.3]/x', true],
            ['..b.example', 'http://x.b.example/x', true],
            ['.b.example', 'http://b.example/x', false],
            ['b.example..', 'http://b.example/x', true],
            ['b.example', 'http://b.example./x', false],
            ['b.example', 'http://B.Example/x', false],
            [',,b.example', 'http://b.example/x', false],
            ['a.example ,b.example', 'http://b.example/x', false],
            ['a.example, b.example', 'http://b.example/x', false],
            ["a.example\t,\tb.example", 'http://b.example/x', false],
            ['*', 'http://b.example/x', false],
            ['*.example', 'http://b.example/x', true],
            ['a.example,*', 'http://b.example/x', true],
            ['example', 'http://b.example/x', false],
            ['b.example/24', 'http://b.example/x', true],
            ['10.1.2.3', 'http://10.1.2.3:8080/x', false],
            ['10.1.2.3:8080', 'http://10.1.2.3:8080/x', true],
            ['a.example b.example', 'http://b.example/x', true],
            ["a.example\tb.example", 'http://b.example/x', true],
            ["a.example\nb.example", 'http://b.example/x', true],
            [' *', 'http://b.example/x', true],
            ['* ', 'http://b.example/x', true],
        ];
        foreach ($cases as [$noProxy, $url, $carried]) {
            yield json_encode($noProxy) . ' ' . $url => [$noProxy, $url, $carried];
        }
    }

    #[DataProvider('libcurlReadings')]
    public function testNoProxyIsReadAsLibcurlReadsIt(string $noProxy, string $url, bool $carried): void
    {
        self::assertSame($carried, self::proxy(['http_proxy' => 'http://127.0.0.1:18931', 'no_proxy' => $noProxy])->carries($url));
    }

    public function testAnAddressLiteralIsItsOwnAddress(): void
    {
        self::assertSame(['192.168.1.30'], self::proxy([])->addressesOf('http://192.168.1.30:32400/'));
        self::assertSame(['fd00::5'], self::proxy([])->addressesOf('http://[fd00::5]:8989/'));
    }

    public function testANameIsLookedUpInLowerCaseWithoutItsTrailingDot(): void
    {
        $proxy = self::proxy([], ['sonarr.example' => ['192.168.1.10']]);

        self::assertSame(['192.168.1.10'], $proxy->addressesOf('http://Sonarr.Example.:8989/'));
        self::assertSame([], $proxy->addressesOf('http://unknown.example/'));
    }

    public function testThisProcessReadsAValueAsItStands(): void
    {
        $saved = [];
        foreach (['http_proxy', 'no_proxy', 'NO_PROXY'] as $name) {
            $saved[$name] = getenv($name, true);
        }

        try {
            putenv('NO_PROXY');
            putenv('http_proxy=http://127.0.0.1:9');
            putenv('no_proxy= *');

            self::assertTrue(EnvironmentProxy::ofThisProcess()->carries('http://b.example/'));
        } finally {
            foreach ($saved as $name => $value) {
                putenv(is_string($value) ? $name . '=' . $value : $name);
            }
        }
    }

    public function testThisProcessReadsLocalhostAsLoopback(): void
    {
        self::assertContains('127.0.0.1', EnvironmentProxy::ofThisProcess()->addressesOf('http://localhost/'));
    }
}

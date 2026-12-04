<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\CaddyfileRenderer;
use App\Config\Deployment\CaddyfileSettings;
use App\Config\Deployment\FfiSupply;
use App\Config\Deployment\OwnAddressPortDecision;
use App\Config\Deployment\OwnAddressPortProvisioner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Changing server.port is one edit, so an address that reached Tabularr's own server on the port
 * it served before follows the new port at the next start. An address that reaches Tabularr in
 * any other way, through a reverse proxy, another machine, or a port mapping, stays as it is.
 */
final class OwnAddressPortProvisionerTest extends TestCase
{
    /** The address the server answered at moves to the new port, with its path and its spelling. */
    #[DataProvider('ownAddresses')]
    public function testAnAddressOfThisComputerOnTheServedPortFollowsThePort(string $before, string $after): void
    {
        $decision = $this->follow(['server.port' => 7777, 'server.app_address' => $before], servedPort: 7676);

        self::assertSame($after, self::setting($decision, 'server.app_address'));
        self::assertSame(['server.app_address' => [$before, $after]], $decision->moved);
    }

    /** @return iterable<string, array{string, string}> */
    public static function ownAddresses(): iterable
    {
        yield 'IPv4 loopback' => ['http://127.0.0.1:7676', 'http://127.0.0.1:7777'];
        yield 'localhost with a path' => ['http://localhost:7676/tabularr/', 'http://localhost:7777/tabularr/'];
        yield 'IPv6 loopback' => ['http://[::1]:7676', 'http://[::1]:7777'];
        yield 'this computer on the network' => ['http://192.168.1.20:7676', 'http://192.168.1.20:7777'];
        yield 'this computer by name' => ['http://media-pc:7676/', 'http://media-pc:7777/'];
    }

    /** Plex's address for the provider is the same kind of address, and follows the same way. */
    public function testThePlexProviderAddressFollowsToo(): void
    {
        $decision = $this->follow([
            'server.port' => 7777,
            'server.app_address' => 'https://tabularr.example.com',
            'plex_provider.host' => 'http://192.168.1.20:7676',
        ], servedPort: 7676);

        self::assertSame('https://tabularr.example.com', self::setting($decision, 'server.app_address'));
        self::assertSame('http://192.168.1.20:7777', self::setting($decision, 'plex_provider.host'));
        self::assertSame(['plex_provider.host' => ['http://192.168.1.20:7676', 'http://192.168.1.20:7777']], $decision->moved);
    }

    /** An address that did not reach the server directly is the person's own, and nothing changes it. */
    #[DataProvider('otherAddresses')]
    public function testAnAddressThatDidNotReachTheServerDirectlyStays(string $address): void
    {
        $decision = $this->follow(['server.port' => 7777, 'server.app_address' => $address], servedPort: 7676);

        self::assertSame($address, self::setting($decision, 'server.app_address'));
        self::assertSame([], $decision->moved);
    }

    /** @return iterable<string, array{string}> */
    public static function otherAddresses(): iterable
    {
        yield 'a reverse proxy' => ['https://tabularr.example.com'];
        yield 'a proxy on this computer' => ['https://localhost'];
        yield 'another port on this computer' => ['http://127.0.0.1:8080'];
        yield 'another computer on the served port' => ['http://192.168.1.99:7676'];
        yield 'blank' => [''];
        yield 'not an address' => ['tabularr:7676'];
    }

    /** Nothing moves without a port change, before the first render, or in a container. */
    public function testNothingMovesWithoutAPortChangeTheServerMadeHere(): void
    {
        $global = ['server.port' => 7777, 'server.app_address' => 'http://127.0.0.1:7676'];

        self::assertSame([], $this->follow($global, servedPort: 7777)->moved, 'the port did not change');
        self::assertSame([], $this->follow($global, servedPort: null)->moved, 'no Caddyfile names a served port');
        // A container's port is mapped on the host, so the address a person opens keeps the host's port.
        self::assertSame([], $this->follow($global, servedPort: 7676, inContainer: true)->moved, 'a container');
        self::assertSame([], $this->follow(['server.app_address' => 'http://127.0.0.1:7676'], servedPort: 7676)->moved, 'the default port');
    }

    /** The default port is the one a config.json without server.port serves. */
    public function testAMissingPortIsTheDefault(): void
    {
        $decision = $this->follow(['server.app_address' => 'http://127.0.0.1:9000'], servedPort: 9000);

        self::assertSame('http://127.0.0.1:7676', self::setting($decision, 'server.app_address'));
    }

    /** The served port is read back from the file the render wrote, and from the dev server's. */
    public function testTheServedPortIsTheRenderedSitesPort(): void
    {
        $template = file_get_contents(__DIR__ . '/../../../../Caddyfile.template');
        self::assertIsString($template);
        $rendered = (new CaddyfileRenderer())->render($template, new CaddyfileSettings(
            true,
            2,
            4,
            256,
            300,
            7777,
            null,
            '/srv/app',
            false,
            'pub',
            'sub',
            5,
            '/srv/data/runtime/mercure-history.db',
            true,
            'INFO',
        ), FfiSupply::none());
        self::assertTrue($rendered->isSuccess(), $rendered->getMessage());

        self::assertSame(7777, CaddyfileRenderer::servedPort($rendered->getValue()));
        self::assertSame(8811, CaddyfileRenderer::servedPort("{\n}\n:8811 {\n\tbind 127.0.0.1 [::1]\n}\n"));
        self::assertNull(CaddyfileRenderer::servedPort(''));
        self::assertNull(CaddyfileRenderer::servedPort("example.com {\n}\n"));
    }

    private static function setting(OwnAddressPortDecision $decision, string $key): mixed
    {
        $global = $decision->document['global_config'] ?? null;
        self::assertIsArray($global);

        return $global[$key] ?? null;
    }

    /**
     * @param array<string, mixed> $global
     */
    private function follow(array $global, ?int $servedPort, bool $inContainer = false): OwnAddressPortDecision
    {
        $thisComputer = static fn(string $host): bool => in_array($host, ['127.0.0.1', 'localhost', '::1', '192.168.1.20', 'media-pc'], true);

        return (new OwnAddressPortProvisioner())->provision(['global_config' => $global], $servedPort, $inContainer, $thisComputer);
    }
}

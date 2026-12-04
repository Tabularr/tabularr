<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Net\IpRange;

/**
 * Says whether a peer address stands for every visitor, so it names no one visitor.
 *
 * Docker Desktop hands the app each published-port connection from the gateway of the
 * container's network, whoever made it. Docker Engine does that only for a browser on its own
 * host, so {@see ContainerRuntime} decides first and a gateway alone proves nothing.
 *
 * Under Docker Desktop two peers still name themselves: this container's own loopback, and
 * another container on one of its networks. Everything else counts as relayed, an unreadable
 * route table included, because a wrong yes asks for a password and a wrong no skips it.
 * Under Podman the one relayed peer is {@see self::PODMAN_RELAY}, which only slirp4netns uses.
 * docs/SECURITY.md "Network access" holds the rule.
 */
final readonly class RelayedVisitors
{
    /** The address rootlessport connects every visitor from on Podman's slirp4netns network. */
    public const string PODMAN_RELAY = '10.0.2.100';

    public function __construct(private string $routeTablePath = '/proc/net/route') {}

    /** Whether this install cannot tell its visitors apart. */
    public function appliesHere(): bool
    {
        return $this->relayName() !== '';
    }

    /** What gives every visitor the same address here, as the Status and Security pages name it, or ''. */
    public function relayName(): string
    {
        return match (ContainerRuntime::current()) {
            ContainerRuntime::DockerDesktop     => 'Docker Desktop',
            ContainerRuntime::PodmanSlirp4netns => "Podman's slirp4netns network",
            ContainerRuntime::Podman, null      => '',
        };
    }

    /** Whether this normalized peer address is the runtime's relay rather than one visitor. */
    public function isRelayed(string $peerIp): bool
    {
        return match (ContainerRuntime::current()) {
            ContainerRuntime::DockerDesktop => !IpRange::isLoopbackAddress($peerIp) && !$this->isAnotherContainer($peerIp),
            ContainerRuntime::Podman, ContainerRuntime::PodmanSlirp4netns => $peerIp === self::PODMAN_RELAY,
            null => false,
        };
    }

    /**
     * Whether the peer is on a network this container joins and is not that network's gateway.
     *
     * Docker gives a network's gateway the first address of its subnet. The default route's
     * gateway is excluded by name as well, for a network created with another one. A route to a
     * subnet carries no gateway of its own, so the first address is the one way to name the
     * gateway of a second network.
     */
    private function isAnotherContainer(string $peerIp): bool
    {
        $peer = ip2long($peerIp);
        if ($peer === false) {
            return false;
        }

        $routes = $this->routes();
        foreach ($routes as $route) {
            if ($peer === $route['gateway']) {
                return false;
            }
        }

        foreach ($routes as $route) {
            $isOnSubnet = $route['gateway'] === 0
                && $route['mask'] !== 0
                && ($peer & $route['mask']) === $route['subnet'];
            if ($isOnSubnet && $peer !== $route['subnet'] + 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The route table as numbers. A row the kernel never writes, or a missing file, gives nothing.
     *
     * @return list<array{subnet: int, gateway: int, mask: int}>
     */
    private function routes(): array
    {
        $lines = @file($this->routeTablePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        $routes = [];
        foreach (array_slice($lines, 1) as $line) {
            $columns = preg_split('/\s+/', trim($line));
            if ($columns === false || count($columns) < 8) {
                continue;
            }

            $subnet = self::fromKernelHex($columns[1]);
            $gateway = self::fromKernelHex($columns[2]);
            $mask = self::fromKernelHex($columns[7]);
            if ($subnet !== null && $gateway !== null && $mask !== null) {
                $routes[] = ['subnet' => $subnet, 'gateway' => $gateway, 'mask' => $mask];
            }
        }

        return $routes;
    }

    /** Reads one address column, which the kernel writes in the host's little-endian byte order. */
    private static function fromKernelHex(string $hex): ?int
    {
        if (preg_match('/\A[0-9A-Fa-f]{8}\z/', $hex) !== 1) {
            return null;
        }

        return (int) hexdec(substr($hex, 6, 2) . substr($hex, 4, 2) . substr($hex, 2, 2) . substr($hex, 0, 2));
    }
}

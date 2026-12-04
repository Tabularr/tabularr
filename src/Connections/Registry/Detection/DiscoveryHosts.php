<?php

declare(strict_types=1);

namespace App\Connections\Registry\Detection;

use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;

/**
 * The hosts the setup looks for apps on: this computer, and in a container the computer that
 * runs it.
 *
 * The container's host is `host.docker.internal`, or `host.containers.internal` under Podman,
 * where the name resolves to a private address, and otherwise the default gateway the container
 * routes through. The gateway is the container's host only behind the bridge a container
 * runtime makes. On the host's own network, or on a macvlan, the gateway is the router, so
 * neither names one. A name a DNS server answers with a public address is another computer.
 * Nothing else is ever named, so discovery never scans the network. A request still goes
 * through `HttpClient` and its destination policy, as every connection request does.
 */
class DiscoveryHosts
{
    /** The names a container runtime gives the computer it runs on, in the order they are tried. */
    public const array CONTAINER_HOST_NAMES = ['host.docker.internal', 'host.containers.internal'];

    /** The marker files Docker and Podman leave at the container's root. */
    private const array CONTAINER_MARKERS = ['/.dockerenv', '/run/.containerenv'];

    /** The kernel's IPv4 routing table, which names the default gateway. */
    private const string ROUTE_TABLE = '/proc/net/route';

    /** Where the kernel describes each network interface of this network namespace. */
    private const string INTERFACES = '/sys/class/net';

    /** The route flag that marks a route through a gateway. */
    private const int ROUTE_GATEWAY_FLAG = 0x2;

    /** How long one name's lookup waits. A DNS server that is up answers within one second. */
    private const int LOOKUP_SECONDS = 1;

    public function __construct(private readonly CommandRunner $commands) {}

    /** @return list<string> this computer first, then the container's host when there is one */
    public function hosts(): array
    {
        $hosts = [ConnectionDetection::THIS_COMPUTER];
        $containerHost = $this->containerHost();
        if ($containerHost !== null && $containerHost !== ConnectionDetection::THIS_COMPUTER) {
            $hosts[] = $containerHost;
        }

        return $hosts;
    }

    /** The computer that runs this container, or null outside a container or when no name or route leads to it. */
    public function containerHost(): ?string
    {
        if (!$this->inContainer()) {
            return null;
        }
        foreach (self::CONTAINER_HOST_NAMES as $name) {
            if (self::noneIsPublic($this->addressesOf($name))) {
                return $name;
            }
        }
        $route = self::defaultRoute($this->routeTable());

        return $route !== null && $this->isRuntimeBridge($route['interface']) ? $route['gateway'] : null;
    }

    /**
     * Whether a name has addresses, and none that a computer on the internet has. A DNS server
     * that answers every unknown name with its own page sends discovery there otherwise.
     *
     * @param list<string> $addresses
     */
    private static function noneIsPublic(array $addresses): bool
    {
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false) {
                return false;
            }
        }

        return $addresses !== [];
    }

    /**
     * The default gateway a `/proc/net/route` table names and the interface it is reached
     * through, or null.
     *
     * Each address is eight hex digits in the kernel's byte order, which is little endian on
     * every machine the container images are built for.
     *
     * @return array{interface: string, gateway: string}|null
     */
    public static function defaultRoute(string $routeTable): ?array
    {
        foreach (preg_split('/\R/', $routeTable) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            if (count($fields) < 4 || $fields[1] !== '00000000' || preg_match('/\A[0-9A-Fa-f]{8}\z/', $fields[2]) !== 1) {
                continue;
            }
            if ((hexdec($fields[3]) & self::ROUTE_GATEWAY_FLAG) === 0 || $fields[2] === '00000000') {
                continue;
            }
            $bytes = array_reverse(str_split($fields[2], 2));

            return [
                'interface' => $fields[0],
                'gateway'   => implode('.', array_map(static fn(string $byte): int => (int) hexdec($byte), $bytes)),
            ];
        }

        return null;
    }

    /** Whether this process runs in a Docker or Podman container. */
    protected function inContainer(): bool
    {
        if (ContainerRuntime::current() !== null) {
            return true;
        }
        foreach (self::CONTAINER_MARKERS as $marker) {
            if (is_file($marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The IPv4 addresses `$name` resolves to, none when the lookup passes its limit.
     *
     * `getent` asks the resolver PHP's own lookup asks, in a child this can end. A lookup in
     * this process takes no limit, and a DNS server that does not answer holds it for the
     * resolver's own.
     *
     * @return list<string>
     */
    protected function addressesOf(string $name): array
    {
        $ran = $this->commands->runWithTimeout(CommandLine::create('getent')->with('ahostsv4')->with($name), self::LOOKUP_SECONDS);
        $answer = $ran->isSuccess() ? $this->commands->stdout() : '';
        $this->commands->clearOutput();

        return self::addressesIn($answer);
    }

    /**
     * The addresses a `getent ahostsv4` answer lists, one line per address and socket type.
     *
     * @return list<string>
     */
    public static function addressesIn(string $answer): array
    {
        $addresses = [];
        foreach (preg_split('/\R/', $answer) ?: [] as $line) {
            $address = (string) strtok($line, " \t");
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $addresses[$address] = $address;
            }
        }

        return array_values($addresses);
    }

    /**
     * Whether `$interface` is one end of the pair a container runtime connects to its bridge.
     *
     * The two ends have two indexes, the kernel gives every such pair a speed of 10000 at full
     * duplex, and its carrier comes up after it is made. A network card has one index. A
     * macvlan and an ipvlan take the speed of the card below them, and their carrier is up from
     * the start, as read on Debian 13 on 2026-11-23. A bridge beside the interface says this is
     * the host's own network.
     */
    protected function isRuntimeBridge(string $interface): bool
    {
        return preg_match('/\A[A-Za-z0-9_.@-]{1,32}\z/', $interface) === 1
            && self::isRuntimePair(self::INTERFACES, $interface);
    }

    /** {@see isRuntimeBridge()} over the interfaces a folder describes, which a test writes. */
    public static function isRuntimePair(string $interfaces, string $interface): bool
    {
        $read = static fn(string $name): string => trim(self::text($interfaces . '/' . $interface . '/' . $name));
        if ($read('ifindex') === '' || $read('iflink') === '' || $read('ifindex') === $read('iflink')) {
            return false;
        }
        if ($read('speed') !== '10000' || $read('duplex') !== 'full' || (int) $read('carrier_changes') === 0) {
            return false;
        }
        if (str_contains($read('uevent'), 'DEVTYPE=')) {
            return false;
        }

        $bridges = glob($interfaces . '/*/bridge', GLOB_ONLYDIR);

        return $bridges === [];
    }

    private static function text(string $file): string
    {
        if (!is_readable($file)) {
            return '';
        }
        $text = file_get_contents($file);

        return is_string($text) ? $text : '';
    }

    /** The routing table's text, or '' where there is none. */
    protected function routeTable(): string
    {
        return self::text(self::ROUTE_TABLE);
    }
}

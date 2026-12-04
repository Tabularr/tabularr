<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Connections\Registry\Connection;
use App\Core\Net\IpRange;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\MonotonicClock;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\ClientAddress;

/**
 * Which Plex that Tabularr has a connection to made a request to the provider's address, so the
 * request uses that Plex's own allowance and its row in Recent Requests is kept apart from other
 * callers' rows.
 *
 * It is told by the address the request came from, as {@see ClientAddress} resolves it with
 * `security_trusted_proxies`, compared with the host each Plex connection names. Anyone who has the
 * provider's address can send any header and name any server, but nobody can choose the address
 * their request comes from, so no header and no id in the request takes part. A request whose
 * address cannot be read, or that a proxy nobody listed forwarded, belongs to no connection.
 *
 * Two Plex servers on one machine have one address, so the address cannot say which of them asked.
 * The ID the request gives then chooses between the connections at that address, by the ID each
 * server answered with when a sync or a check last asked it. It chooses only between them, because
 * every one of them is at the address the request came from, so the ID never gives a request to a
 * connection at another address. A request that gives no ID, or one no connection at the address
 * has, belongs to the first of them.
 *
 * A connection's host name is never looked up here, because a lookup waits for as long as the
 * system's resolver does and holds the web worker for that long. The background runner looks the
 * names up and keeps their addresses, see {@see PlexProviderHostAddresses}, and a request reads them.
 * A Plex on the machine Tabularr runs on reaches it from loopback or from any address of this
 * machine, whichever the connection names, so any of them counts for it.
 *
 * A Plex in a container on Docker's bridge network, or on another network that lives inside this
 * machine, reaches Tabularr from its own address on that network, which no connection names, because
 * Tabularr reaches that Plex at a port this machine publishes. A request from such a network belongs
 * to the connection that names this machine and whose server answered with the ID the request gives,
 * because only a container or a virtual machine on this machine can send from that network. A
 * request from it that gives no such ID belongs to no connection.
 */
final class PlexProviderCallers
{
    /** How long the recorded server IDs and the container networks are used before they are read again. */
    private const float READ_SECONDS = 60.0;

    /** @var array{at: float, ids: array<string, string>}|null */
    private ?array $serverIds = null;

    /** @var array{at: float, blocks: list<string>}|null */
    private ?array $containerBlocks = null;

    /**
     * @param \Closure(string): list<string> $addressesOf the addresses the background runner last
     *        found for a host name in {@see ThisMachineNames::canonical()} form, which asks no resolver,
     *        {@see PlexProviderHostAddresses::addresses()} outside tests
     * @param (\Closure(): array<string, string>)|null $recordedIds the ID each server answered with,
     *        by its connection's key, read only where the ID has to choose a connection, and at most
     *        once a minute
     * @param (\Closure(): list<string>)|null $containerNetworks the CIDR blocks of the container
     *        networks inside this machine, {@see \App\Core\Net\ServerNetworks::containerBlocks()}
     *        outside tests, read at most once a minute
     */
    public function __construct(
        private readonly PlexProviderServers $servers,
        private readonly ThisMachineNames $thisMachine,
        private readonly MonotonicClock $clock,
        private readonly \Closure $addressesOf,
        private readonly AuthPolicyFactory $policies,
        private readonly ?\Closure $recordedIds = null,
        private readonly ?\Closure $containerNetworks = null,
    ) {}

    /**
     * The key of the Plex connection whose address this request came from, or '' for none, with the
     * trusted proxies saved now. `$machineId` is the ID the request gives, which chooses between
     * several connections at that address.
     */
    public function ofThisRequest(string $machineId = ''): string
    {
        // Without a connection no request is a connection's, and the address need not be read.
        return $this->servers->all() === [] ? '' : $this->connectionOf($this->policies->clientAddress($this->policies->current()), $machineId);
    }

    /**
     * The key of the Plex connection whose address the request came from, or '' for none. Where
     * several connections are at that address, it is the one whose server answered with `$machineId`,
     * and the first of them when none did. A request from a container network inside this machine
     * belongs to the connection that names this machine and whose server answered with `$machineId`.
     */
    public function connectionOf(ClientAddress $address, string $machineId = ''): string
    {
        if (!$address->isKnown()) {
            return '';
        }
        $source = ThisMachineNames::canonical($address->ip);
        $atAddress = [];
        $onThisMachine = [];
        foreach ($this->servers->all() as $connection) {
            $host = $this->host($connection);
            if ($host === '') {
                continue;
            }
            $here = $this->thisMachine->names($host);
            if ($here) {
                $onThisMachine[] = $connection->id;
            }
            if (($here && $this->thisMachine->names($source)) || in_array($source, $this->addresses($host), true)) {
                $atAddress[] = $connection->id;
            }
        }
        if ($atAddress === []) {
            // A Plex in a container on this machine, which only the ID its server answered with tells.
            if ($onThisMachine === [] || $machineId === '' || !IpRange::matchesAny($source, $this->containerBlocks())) {
                return '';
            }
            $ids = $this->serverIds();

            return array_find($onThisMachine, static fn(string $key): bool => ($ids[$key] ?? '') === $machineId) ?? '';
        }
        if (count($atAddress) < 2 || $machineId === '') {
            return $atAddress[0];
        }
        $ids = $this->serverIds();

        return array_find($atAddress, static fn(string $key): bool => ($ids[$key] ?? '') === $machineId) ?? $atAddress[0];
    }

    /**
     * The container networks inside this machine, read at most once a minute.
     *
     * @return list<string>
     */
    private function containerBlocks(): array
    {
        if ($this->containerNetworks === null) {
            return [];
        }
        $now = $this->clock->now();
        if ($this->containerBlocks === null || $now - $this->containerBlocks['at'] >= self::READ_SECONDS || $now < $this->containerBlocks['at']) {
            $this->containerBlocks = ['at' => $now, 'blocks' => ($this->containerNetworks)()];
        }

        return $this->containerBlocks['blocks'];
    }

    /**
     * The ID each server answered with, by its connection's key, read at most once a minute.
     *
     * @return array<string, string>
     */
    private function serverIds(): array
    {
        if ($this->recordedIds === null) {
            return [];
        }
        $now = $this->clock->now();
        if ($this->serverIds === null || $now - $this->serverIds['at'] >= self::READ_SECONDS || $now < $this->serverIds['at']) {
            $this->serverIds = ['at' => $now, 'ids' => ($this->recordedIds)()];
        }

        return $this->serverIds['ids'];
    }

    /** The host a connection reaches its Plex at, in {@see ThisMachineNames::canonical()} form. */
    private function host(Connection $connection): string
    {
        $host = parse_url($this->servers->baseUrl($connection), PHP_URL_HOST);

        return is_string($host) ? ThisMachineNames::canonical($host) : '';
    }

    /**
     * The addresses of a connection's host: the host itself when it is an address, and otherwise what
     * the background runner last found for the name.
     *
     * @return list<string>
     */
    private function addresses(string $host): array
    {
        return IpRange::normalize($host) !== null ? [$host] : ($this->addressesOf)($host);
    }
}

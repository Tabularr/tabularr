<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Connections\Registry\Connection;

/**
 * Which media server each connection reaches, as the key that the notify cap and the gap
 * between requests are counted on, so a server that is added as two connections is counted once.
 *
 * A server can be added once by its IP address and once by another name, or once with HTTPS and
 * once without, so its address does not say which server it is. The id the server answered with,
 * which Tabularr records for each connection, does. Two connections are one server when they
 * share a recorded id or an address, so a connection whose id is not recorded yet joins the
 * server at its address. Two servers on one host with different ports have different addresses
 * and different ids, so they stay two.
 */
final readonly class ServerKeys
{
    /** @param array<string, string> $keys by connection id */
    private function __construct(private array $keys) {}

    /**
     * Groups the connections by the server they reach.
     *
     * @param list<Connection> $connections
     * @param callable(Connection): string $baseUrl
     * @param array<string, string> $serverIds The recorded id of each connection that has one, by connection id.
     */
    public static function group(array $connections, callable $baseUrl, array $serverIds): self
    {
        // Each node is an address or a recorded id, and a group's lead is its smallest node,
        // because the smaller lead is kept at every join.
        /** @var array<string, string> $parent by node, the node it joined */
        $parent = [];
        $find = static function (string $node) use (&$parent): string {
            $parent[$node] ??= $node;
            while ($parent[$node] !== $node) {
                $node = $parent[$node];
            }

            return $node;
        };
        $nodesOf = [];
        foreach ($connections as $connection) {
            $nodes = [self::addressKey($baseUrl($connection))];
            $serverId = strtolower(trim($serverIds[$connection->id] ?? ''));
            if ($serverId !== '') {
                $nodes[] = 'id ' . $connection->type . ' ' . $serverId;
            }
            $nodesOf[$connection->id] = $nodes;
            $first = $find($nodes[0]);
            foreach (array_slice($nodes, 1) as $node) {
                $other = $find($node);
                if ($other !== $first) {
                    // So the key of a group does not hang on the order of the connections.
                    [$lead, $joined] = strcmp($first, $other) < 0 ? [$first, $other] : [$other, $first];
                    $parent[$joined] = $lead;
                    $first = $lead;
                }
            }
        }

        $keys = [];
        foreach ($nodesOf as $connectionId => $nodes) {
            $keys[(string) $connectionId] = $find($nodes[0]);
        }

        return new self($keys);
    }

    /** No connection is grouped, so each is counted by its address. */
    public static function byAddress(): self
    {
        return new self([]);
    }

    /** The key of the server the connection reaches, and its address for a connection that was not grouped. */
    public function of(Connection $connection, string $baseUrl): string
    {
        return $this->keys[$connection->id] ?? self::addressKey($baseUrl);
    }

    /**
     * An address in capitals or with a trailing slash is the same address. Every id key starts
     * with "id " and no address key can, so an id key, which outlasts a change of address, leads
     * any group that holds one.
     */
    private static function addressKey(string $baseUrl): string
    {
        return 'url ' . strtolower(rtrim($baseUrl, '/'));
    }
}

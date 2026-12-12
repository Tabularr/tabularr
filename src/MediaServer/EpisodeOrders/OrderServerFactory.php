<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;

/** Finds the connections whose servers have episode orders. */
final class OrderServerFactory
{
    public function __construct(
        private readonly MediaServerShowOrdersRegistry $orders,
        private readonly ConnectionRegistry $connections,
    ) {}

    /** Null when the connection's type has no orders, or it has no address or key. */
    public function create(Connection $connection): ?OrderServer
    {
        $service = $this->orders->forType($connection->type);
        $baseUrl = $this->connections->buildConnectionBaseUrl($connection);

        return $service === null || $baseUrl === '' || !$connection->hasUsableApiKey() ? null : new OrderServer($service, $connection, $baseUrl);
    }

    /**
     * The server as only the kept read of a series answers for it, through {@see kept()} with
     * `$keptOnly`, which asks the server nothing. It needs no address or key, so a connection
     * Tabularr cannot reach still counts what was read of it, as a sync's count does. Null when
     * the connection is turned off or its type has no orders.
     */
    public function forKeptRead(Connection $connection): ?OrderServer
    {
        $service = $this->orders->forType($connection->type);

        return $service === null || !$connection->enabled ? null : new OrderServer($service, $connection, $this->connections->buildConnectionBaseUrl($connection));
    }

    /** The connection with this key that is turned on and whose server has orders, whether or not Tabularr can reach it. */
    public function keptReadConnection(string $key): ?Connection
    {
        return array_find(
            $this->connections->getEnabledConnections(),
            fn(Connection $connection): bool => $connection->id === $key && $this->orders->forType($connection->type) !== null,
        );
    }

    /**
     * The server as the Set Episode Order in Media Servers dialog reads one series of it: from the series'
     * kept read where it holds what is asked, and from the server otherwise.
     *
     * @param int $connectionId The connection's row id, which the kept reads are kept under.
     * @param KeptOrderRead|null $kept The series' kept read, or null to ask the server.
     * @param int $now When a read of the server is made, as a Unix time.
     */
    public function kept(OrderServer $server, KeptOrderRepository $repository, ResultHandler $resultHandler, int $connectionId, ?KeptOrderRead $kept, int $now, bool $keptOnly = false): KeptShowOrders
    {
        return new KeptShowOrders($server->orders, $repository, $resultHandler, $connectionId, $kept, $now, $keptOnly);
    }

    /** The orders given, with the time each kind of read takes, for the debug log. */
    public function timed(MediaServerShowOrders $orders, MonotonicClock $clock): TimedShowOrders
    {
        return new TimedShowOrders($orders, $clock);
    }

    /** The server read through the orders given, such as a {@see KeptShowOrders}. */
    public function through(OrderServer $server, MediaServerShowOrders $orders): OrderServer
    {
        return new OrderServer($orders, $server->connection, $server->baseUrl, $server->id);
    }

    /**
     * The server with its own id, which tells it from another server at the address.
     *
     * @return Result<OrderServer>
     */
    public function identified(OrderServer $server): Result
    {
        $id = $server->orders->serverId($server->connection, $server->baseUrl);

        return $id->isFailure() ? $id : Result::successWithObject(new OrderServer($server->orders, $server->connection, $server->baseUrl, $id->getValue()), '', LogLevel::Debug);
    }

    /** @return list<Connection> every enabled connection whose server has orders */
    public function connections(): array
    {
        return array_values(array_filter(
            $this->connections->getEnabledConnections(),
            fn(Connection $connection): bool => $connection->isUsable() && $this->orders->forType($connection->type) !== null,
        ));
    }

    /** @return list<string> the connection types that have orders */
    public function types(): array
    {
        return $this->orders->types();
    }
}

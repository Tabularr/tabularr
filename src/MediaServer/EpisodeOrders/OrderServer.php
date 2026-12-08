<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionTypes;

/** A media server whose shows have episode orders. */
final readonly class OrderServer
{
    /** @param string $id The server's own id as it answered, '' before it was asked. */
    public function __construct(
        public MediaServerShowOrders $orders,
        public Connection $connection,
        public string $baseUrl,
        public string $id = '',
    ) {}

    /** The name of the server's type, such as Plex or Jellyfin, which a reason given to a person names. */
    public function typeLabel(): string
    {
        return self::labelOf($this->connection);
    }

    /** The name of a connection's type, such as Plex or Jellyfin, or the type itself for one no module declares. */
    public static function labelOf(Connection $connection): string
    {
        return ConnectionTypes::find($connection->type)->label ?? $connection->type;
    }
}

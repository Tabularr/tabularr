<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LogText;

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

    /**
     * The connection's own name, such as Living Room Plex, which every reason a run or the dialog
     * gives names, because a person may connect two servers of one type.
     */
    public function name(): string
    {
        return LogText::name($this->connection->name);
    }

    /** The name of the server's type, such as Plex or Jellyfin, which the dialog's headings name. */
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

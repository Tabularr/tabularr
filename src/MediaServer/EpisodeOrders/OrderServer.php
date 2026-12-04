<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\Connection;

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
}

<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/** How many rows of one kind deleting a connection deletes. */
final readonly class ConnectionDataCount
{
    public function __construct(
        public ConnectionDataKind $kind,
        public int $count,
    ) {}
}

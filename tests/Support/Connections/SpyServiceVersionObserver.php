<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ServiceVersionObserver;

/** Records each version the connection monitor hands over, in order. */
final class SpyServiceVersionObserver implements ServiceVersionObserver
{
    /** @var list<array{string, string}> connection id and version, per observation */
    public array $observed = [];

    public function observe(Connection $connection, string $version): void
    {
        $this->observed[] = [$connection->id, $version];
    }
}

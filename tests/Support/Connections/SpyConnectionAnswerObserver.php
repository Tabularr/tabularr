<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionAnswerObserver;

/** Records each connection the connection monitor saw answer, in order. */
final class SpyConnectionAnswerObserver implements ConnectionAnswerObserver
{
    /** @var list<string> the config key of each connection that answered */
    public array $answered = [];

    public function answered(Connection $connection): void
    {
        $this->answered[] = $connection->id;
    }
}

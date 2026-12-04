<?php

declare(strict_types=1);

namespace Tests\Support\Database {
    /** Records retry delays inside an isolated test process. */
    final class SqliteRetrySleeps
    {
        /** @var list<int> */
        public static array $delays = [];
    }
}

namespace App\Core\Database {
    use Tests\Support\Database\SqliteRetrySleeps;

    /** Records the requested delay without blocking the isolated test process. */
    function usleep(int $microseconds): void
    {
        SqliteRetrySleeps::$delays[] = $microseconds;
    }
}

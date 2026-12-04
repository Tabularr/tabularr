<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/** What one run over an owed clear did: the rows it deleted, and whether nothing is left to delete. */
final readonly class ConnectionDataClearOutcome
{
    public function __construct(
        public int $rows,
        public bool $finished,
    ) {}
}

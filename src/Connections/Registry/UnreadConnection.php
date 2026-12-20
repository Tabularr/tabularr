<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * A connection that gave a run no answer it could read, with the settings the run asked it under,
 * as {@see ConnectionHealthLedger::fingerprint()} writes them, and when the run met that, as a
 * {@see \App\Core\Utils\DbClock} time.
 */
final readonly class UnreadConnection
{
    public function __construct(
        public string $id,
        public string $fingerprint,
        public string $metAt,
    ) {}
}

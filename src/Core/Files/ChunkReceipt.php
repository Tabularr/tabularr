<?php

declare(strict_types=1);

namespace App\Core\Files;

/** The answer to one upload chunk: what happened, and where the staging file now ends. */
final readonly class ChunkReceipt
{
    public function __construct(
        public ChunkStatus $status,
        public int         $received,
        public bool        $complete,
    ) {}
}

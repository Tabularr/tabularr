<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/** The machine's physical memory and the part of it free for a new allocation, in bytes. */
final readonly class PhysicalMemory
{
    public function __construct(
        public int $totalBytes,
        public int $availableBytes,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Nfo\Scan;

/** An NFO file a walk found in its place, with the size and modification time it had then. */
final readonly class NfoCandidate
{
    public function __construct(
        public string $path,
        public NfoRole $role,
        public int $size,
        public int $mtime,
    ) {}
}

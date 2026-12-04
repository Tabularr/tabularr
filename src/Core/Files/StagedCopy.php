<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * A verified copy waiting under a staging name in a `.tmp/` folder, before it takes a real name.
 *
 * @internal to {@see FileTransfer}.
 */
final readonly class StagedCopy
{
    public function __construct(
        public string $path,
        public StreamedCopyReadout $readout,
        public int $attempts,
        public bool $fullHash,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Config\Deployment;

/**
 * The outcome of an {@see OwnAddressPortProvisioner} pass: the document to persist, each address it
 * moved to the new port, as the old and the new address, and the ports it moved them between.
 */
final readonly class OwnAddressPortDecision
{
    /**
     * @param array<string, mixed> $document The config document, with the addresses on the new port.
     * @param array<string, array{string, string}> $moved The setting key of each moved address, with its old and new value.
     * @param int $from The port the last render served, or 0 when nothing moved.
     * @param int $to The port config.json names now, or 0 when nothing moved.
     */
    public function __construct(
        public array $document,
        public array $moved,
        public int $from = 0,
        public int $to = 0,
    ) {}

    public function changed(): bool
    {
        return $this->moved !== [];
    }
}

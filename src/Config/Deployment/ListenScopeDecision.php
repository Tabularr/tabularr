<?php

declare(strict_types=1);

namespace App\Config\Deployment;

/**
 * The outcome of a {@see ListenScopeProvisioner} pass: the document to persist, whether it
 * changed, and whether an upgrade moved the install to this computer alone.
 */
final readonly class ListenScopeDecision
{
    /** @param array<string, mixed> $document The config document, with `server.listen` decided. */
    public function __construct(
        public array $document,
        public bool $changed,
        public bool $movedToThisComputer,
    ) {}
}

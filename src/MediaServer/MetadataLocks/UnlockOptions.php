<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

/** What an unlock run was asked. */
final readonly class UnlockOptions
{
    /**
     * @param list<LockField> $fields
     * @param bool $keepOthers Whether locks the app did not set stay.
     * @param int|null $undoOf The run whose locks are taken away and no others, null for an ordinary run.
     * @param bool $parents Whether the seasons and the series are unlocked with their episodes. An undo
     *                      takes the run's locks whatever this says.
     */
    public function __construct(
        public array $fields,
        public bool $keepOthers,
        public bool $dryRun,
        public ?int $undoOf = null,
        public bool $parents = true,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * One staged output an Accept run installs: the original it replaces or splits, and the
 * `staged_outputs` row that holds it.
 */
final readonly class AcceptStagedOutputEntry implements PlanEntryInterface
{
    public function __construct(
        public int    $mediaFileId,
        public string $path,
        public int    $stagedId,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }
}

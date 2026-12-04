<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * One file of a browser upload: the name it lands under, how many bytes will arrive, and
 * the modification time the sender's copy carried.
 *
 * `index` is the entry's position in the plan, which names its staging file through
 * {@see UploadPlan::stagingPathFor()}. The staging path is derived rather than stored, so
 * an edited plan cannot point the chunk endpoint at a file of its choosing.
 */
final readonly class UploadEntry implements PlanEntryInterface
{
    public function __construct(
        public int    $index,
        public string $name,
        public string $path,
        public int    $size,
        public ?int   $mtime,
        public bool   $keptBoth = false,
        public ?string $requestedName = null,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }
}

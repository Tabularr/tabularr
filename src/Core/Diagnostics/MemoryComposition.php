<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Where one process's resident memory went.
 *
 * {@see AppMemorySnapshot} answers how much, and this answers what of. The first app-wide
 * reading came back at about 674 MB idle with no way to tell an oversized cache from a leak,
 * so the per-process total is the right number and not an actionable one.
 *
 * Only the measuring web process can be decomposed, because opcache statistics, the realpath
 * cache and the PHP arena are readable from inside the process and nowhere else. A task
 * worker's total stays a single figure.
 */
final readonly class MemoryComposition
{
    /**
     * @param list<MemoryComponent> $components Largest first, with the remainder last.
     */
    public function __construct(
        public int   $processBytes,
        public array $components,
        /**
         * FrankenPHP worker threads share this process. A per-thread slice, such as the PHP
         * arena or one SQLite connection's page cache, occurs once per worker, so the
         * process pays as many times what a single thread reports as there are workers,
         * which is why a 390 MB cache reads as a 650 MB process.
         */
        public bool  $isMultiWorker,
        /** The smaps detail for the JSON endpoint, or null when /proc is unavailable. */
        public ?MemoryMappingDiagnostics $mappings = null,
    ) {}

    /** @return list<MemoryComponent> */
    public function measured(): array
    {
        return array_values(array_filter(
            $this->components,
            static fn(MemoryComponent $c): bool => $c->kind === MemoryComponentKind::Measured,
        ));
    }

    /** @return list<MemoryComponent> */
    public function ceilings(): array
    {
        return array_values(array_filter(
            $this->components,
            static fn(MemoryComponent $c): bool => $c->kind === MemoryComponentKind::Ceiling,
        ));
    }

    public function remainder(): ?MemoryComponent
    {
        foreach ($this->components as $component) {
            if ($component->kind === MemoryComponentKind::Remainder) {
                return $component;
            }
        }

        return null;
    }
}

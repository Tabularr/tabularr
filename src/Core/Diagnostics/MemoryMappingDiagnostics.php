<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * The smaps facts that inform a diagnosis and do not earn a panel row.
 *
 * {@see MemoryComposition} carries them so `GET /ui/system/memory` can expose them.
 * Hunting the anonymous remainder on a production server means asking which mappings are biggest
 * and what shape they are, without shell access to the server, and this is the only channel
 * that answers. It carries sizes and classifications and no addresses, because the endpoint
 * is unauthenticated and an address list is the process's ASLR layout.
 *
 * @phpstan-import-type MappingEntry from ProcessMemoryReader
 */
final readonly class MemoryMappingDiagnostics
{
    /**
     * @param int $sharedMemoryBytes The PSS of the pseudo-file segments `/dev/zero`,
     *        `/SYSV` and `/memfd:`, where OPcache's SHM resides, as ground truth against its
     *        self-reported statistics.
     * @param list<MappingEntry> $largest The biggest individual mappings by PSS, classified
     *        by {@see ProcessMemoryReader::selfMappingTotals()}. `size` is the mapping's
     *        address-space extent and `pss` is what is resident, so a 64 MiB `malloc_arena`
     *        with 3 MB of PSS is a reservation rather than a cost.
     */
    public function __construct(
        public int   $sharedMemoryBytes,
        public array $largest,
    ) {}
}

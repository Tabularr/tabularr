<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Utils\Cast;
use App\Core\Utils\SettingsPath;

/**
 * Decomposes the web process's resident memory into named slices.
 *
 * What can honestly be attributed from inside a PHP process is narrow. Opcache publishes its
 * own statistics, the realpath cache publishes its size, and the arena is one
 * `memory_get_usage()` call. Everything else lands in the remainder, because no PHP API
 * reaches it: the Go runtime, the loaded binary and shared libraries, extension allocations,
 * and above all SQLite's page cache.
 *
 * {@see SqlitePageCacheReporter} is therefore consulted separately and reported as a ceiling.
 * The page cache cannot be measured but it can be named, and naming it turns an anonymous
 * several-hundred-megabyte remainder into a number with an owner.
 *
 * @phpstan-import-type MappingTotals from ProcessMemoryReader
 */
final class MemoryCompositionProbe
{
    public function __construct(
        private readonly SqlitePageCacheReporter $sqlitePageCacheReporter,
        private readonly OpcacheStatusSource     $opcacheStatusSource,
        private readonly ProcessMemoryReader     $processMemoryReader,
    ) {}

    /**
     * @param ProcessMemory $webProcess The measuring process's row from the snapshot.
     */
    public function compose(ProcessMemory $webProcess): MemoryComposition
    {
        // The reading is taken once and threaded through, because parsing smaps walks every
        // mapping in the process. This class is a long-lived singleton under worker mode, so
        // the reading is not memoized on the instance either.
        $mappings = $this->processMemoryReader->selfMappingTotals();

        $components = $this->processComponents($mappings);

        // Only measured slices come out of the process total, keyed off the kind rather than
        // off which method produced the component. The opcache reserved-SHM row is built
        // alongside the measured ones but is a ceiling, and summing it subtracted 120 MB of
        // never-paged-in memory from the remainder.
        $attributed = 0;
        foreach ($components as $component) {
            if ($component->kind === MemoryComponentKind::Measured) {
                $attributed += $component->bytes;
            }
        }

        $ceiling = $this->sqliteCeilingComponent();
        if ($ceiling !== null) {
            $components[] = $ceiling;
        }

        // Largest first among the slices that could be measured. The remainder is appended
        // last whatever its size, because it is a residue rather than a slice and reads as
        // one at the bottom of the list.
        usort($components, static fn(MemoryComponent $a, MemoryComponent $b): int => $b->bytes <=> $a->bytes);

        $components[] = new MemoryComponent(
            $this->remainderLabel($mappings),
            max(0, $webProcess->bytes - $attributed),
            MemoryComponentKind::Remainder,
            $this->remainderNote($mappings),
        );

        return new MemoryComposition(
            $webProcess->bytes,
            $components,
            $this->isWorkerMode(),
            $mappings === null ? null : new MemoryMappingDiagnostics(
                $mappings['shared_memory'],
                $mappings['largest'],
            ),
        );
    }

    /**
     * The slices PHP reports, which are the measured readings and the opcache ceiling. Each
     * carries its own {@see MemoryComponentKind}, and the caller keys off that rather than off
     * the fact that they arrived together.
     *
     * @param MappingTotals|null $mappings
     * @return list<MemoryComponent>
     */
    private function processComponents(?array $mappings): array
    {
        $components = [
            new MemoryComponent(
                'PHP heap (this worker thread)',
                memory_get_usage(true),
                MemoryComponentKind::Measured,
                'Memory PHP has allocated for this worker thread. Each FrankenPHP worker '
                . 'thread has its own, and only this one can be read from here. It never '
                . 'shrinks once it has grown, so it reflects the largest request this worker '
                . 'has served.',
            ),
            new MemoryComponent(
                'Realpath cache',
                (int) realpath_cache_size(),
                MemoryComponentKind::Measured,
                'Resolved file paths the process keeps rather than looking up again, '
                . 'capped by the realpath_cache_size setting in php.ini.',
            ),
        ];

        foreach ($this->opcacheComponents() as $component) {
            $components[] = $component;
        }

        $programFiles = $this->programFilesComponent($mappings);
        if ($programFiles !== null) {
            $components[] = $programFiles;
        }

        $goHeap = $this->goHeapComponent($mappings);
        if ($goHeap !== null) {
            $components[] = $goHeap;
        }

        $dataFiles = $this->dataFilesComponent($mappings);
        if ($dataFiles !== null) {
            $components[] = $dataFiles;
        }

        return $components;
    }

    /**
     * Databases the process maps into memory, which are the opposite of program text although
     * both are file-backed. Program text is the unreleasable floor, and mapped data is clean
     * pages the kernel can drop under pressure, backed by a file whose owner can prune it.
     * Found live as a 3 GB Mercure Bolt event store with 47 MB resident that the Program row
     * was passing off as floor.
     *
     * @param MappingTotals|null $totals
     */
    private function dataFilesComponent(?array $totals): ?MemoryComponent
    {
        if ($totals === null || $totals['data_files'] <= 0) {
            return null;
        }

        return new MemoryComponent(
            'Memory-mapped data files',
            $totals['data_files'],
            MemoryComponentKind::Measured,
            'Database files the process maps instead of reading, typically the Mercure '
            . 'hub\'s event store. Only the pages touched are resident, the kernel '
            . 'can reclaim them at any time, and pruning the file itself releases the '
            . 'memory for good.',
        );
    }

    /**
     * The executable and shared libraries, from smaps. It is the large slice of the remainder
     * that PHP cannot see and that nothing in the app controls.
     *
     * It is safe to subtract from the process total alongside the arena and opcache figures.
     * Those are anonymous or shared-memory mappings and this counts only mappings backed by a
     * real file, so the two cannot overlap.
     *
     * @param MappingTotals|null $totals
     */
    private function programFilesComponent(?array $totals): ?MemoryComponent
    {
        if ($totals === null || $totals['file_backed'] <= 0) {
            return null;
        }

        return new MemoryComponent(
            'Program + shared libraries',
            $totals['file_backed'],
            MemoryComponentKind::Measured,
            'The FrankenPHP binary and every shared library mapped into the process, '
            . 'counted as this process\'s share of files it may hold in common with others. '
            . 'Tabularr neither allocates this nor can release it; it is the floor a running '
            . 'install sits on.',
        );
    }

    /**
     * The Go side of FrankenPHP, identified by its allocator's address signature. It is the
     * slice of this process that is not PHP at all.
     *
     * It earns its own row because an idle install with an empty database still showed
     * hundreds of MB of anonymous memory, and whether that was the app or the embedded server
     * was unanswerable. It is the embedded server. It is bounded by the GOMEMLIMIT environment
     * variable and by nothing in php.ini, and removing Caddy modules shrinks it: the Mercure
     * hub measured 40 MB on a production server.
     *
     * @param MappingTotals|null $totals
     */
    private function goHeapComponent(?array $totals): ?MemoryComponent
    {
        if ($totals === null || $totals['go_heap'] <= 0) {
            return null;
        }

        return new MemoryComponent(
            'Go runtime heap',
            $totals['go_heap'],
            MemoryComponentKind::Measured,
            'FrankenPHP embeds PHP inside a Go web server, and this is the Go side of it: '
            . 'HTTP handling, the Mercure hub, and the config watcher when it is enabled. '
            . 'It is garbage-collected on its own schedule and bounded by the GOMEMLIMIT '
            . 'environment variable, not by any PHP setting.',
        );
    }

    /**
     * With smaps available the remainder is no longer everything that could not be seen.
     * Program text has been taken out of it, so what is left is strictly anonymous memory.
     * Saying so is the difference between a residue and a lead.
     *
     * @param MappingTotals|null $mappings
     */
    private function remainderLabel(?array $mappings): string
    {
        return $mappings === null
            ? 'Unattributed'
            : 'Unattributed (anonymous memory)';
    }

    /** @param MappingTotals|null $mappings */
    private function remainderNote(?array $mappings): string
    {
        if ($mappings === null) {
            return 'SQLite page caches, the Go side of FrankenPHP, the loaded binary, and its '
                . 'shared libraries, and allocations made by PHP extensions. None of these can '
                . 'be read through a PHP API, so they are only knowable as what is left over.';
        }

        // What is still hiding in here shrinks as more of smaps gets its own row, so the note
        // must not keep naming things that have been taken out.
        $goAlsoAttributed = $mappings['go_heap'] > 0
            ? 'Program text and the Go runtime heap are no longer counted here; each has its own row. '
            : 'Program text is no longer counted here; it has its own Program + shared libraries row. ';

        return 'Memory Tabularr asked for that none of the rows above account for: the SQLite '
            . 'page cache of every open connection, the other worker threads\' PHP heaps, and '
            . 'interpreter state, and space the allocator holds but is not using. '
            . $goAlsoAttributed
            . 'This is the part that responds to configuration.';
    }

    /**
     * OPcache's shared memory, split into the parts worth acting on separately.
     *
     * Unlike the arena it is shared across every worker thread in the process, so it is
     * counted once and raising the worker count does not multiply it.
     *
     * @return list<MemoryComponent>
     */
    private function opcacheComponents(): array
    {
        $status = $this->opcacheStatusSource->summary();
        if ($status === null) {
            return [];
        }

        $components = [];

        $usage = $status['memory_usage'] ?? null;
        if (is_array($usage)) {
            // On a production server, PHP 8.5 ZTS under FrankenPHP, used_memory comes back negative,
            // at roughly minus free plus wasted. A negative slice rendered as "0 B / -12.9%"
            // and shrank the attributed total, inflating the remainder by its own magnitude.
            // Anything under 1 byte is treated as no reading.
            $used = Cast::toInt($usage['used_memory'] ?? 0);
            if ($used < 1) {
                $used = $this->opcacheUsedFromScriptList();
            }
            if ($used > 0) {
                $components[] = new MemoryComponent(
                    'OPcache (compiled scripts)',
                    $used,
                    MemoryComponentKind::Measured,
                    'Shared by every worker thread, so this is counted once for the process.',
                );
            }

            // This is a ceiling rather than a reading. It is shared memory opcache reserved
            // and has not filled, and Linux makes a page resident only once it is touched.
            // Counting it as measured subtracts up to opcache.memory_consumption from the
            // remainder for memory the process may never have paged in.
            $reserved = max(0, Cast::toInt($usage['free_memory'] ?? 0))
                + max(0, Cast::toInt($usage['wasted_memory'] ?? 0));
            if ($reserved > 0) {
                $components[] = new MemoryComponent(
                    'OPcache (reserved, unused)',
                    $reserved,
                    MemoryComponentKind::Ceiling,
                    'Space reserved through the opcache.memory_consumption setting that has '
                    . 'not been filled. A page only becomes resident once something touches '
                    . 'it, so most of this typically costs nothing.',
                );
            }
        }

        $interned = $status['interned_strings_usage'] ?? null;
        if (is_array($interned)) {
            $components[] = new MemoryComponent(
                'OPcache (interned strings)',
                Cast::toInt($interned['used_memory'] ?? 0),
                MemoryComponentKind::Measured,
                'Deduplicated PHP strings stored in OPcache, shared by every worker thread.',
            );
        }

        return $components;
    }

    /**
     * The sum of what opcache says each cached script occupies, as the fallback for when
     * `memory_usage.used_memory` is unusable.
     *
     * It is reached only in that case, because passing true asks opcache for its whole script
     * table, which is far more work than reading one summary field.
     */
    private function opcacheUsedFromScriptList(): int
    {
        $status = $this->opcacheStatusSource->withScripts();
        if ($status === null || !is_array($status['scripts'] ?? null)) {
            return 0;
        }

        $total = 0;
        foreach ($status['scripts'] as $script) {
            if (is_array($script)) {
                $total += max(0, Cast::toInt($script['memory_consumption'] ?? 0));
            }
        }

        return $total;
    }

    /**
     * The SQLite page cache, reported as a per-worker ceiling.
     *
     * It is not subtracted from the process total. It is a limit that fills lazily, so its
     * real cost is already inside the remainder, and subtracting it produces a negative
     * remainder and implies the cache is full when nothing measured it.
     */
    private function sqliteCeilingComponent(): ?MemoryComponent
    {
        $ceiling = $this->sqlitePageCacheReporter->pageCacheCeilingBytes();
        if ($ceiling === null || $ceiling <= 0) {
            return null;
        }

        return new MemoryComponent(
            sprintf('SQLite page cache (%s)', $this->sqlitePageCacheReporter->pageCacheLabel()),
            $ceiling,
            MemoryComponentKind::Ceiling,
            'Every FrankenPHP worker opens its own connection, so the process can hold '
            . 'this much once per worker. The cache fills lazily to the working set and is '
            . 'never released after that, so its real cost sits in the Unattributed row '
            . 'above rather than in this number. Raising it above the working set costs '
            . 'nothing, and lowering it below trades query time for memory '
            . '(' . SettingsPath::Database->then('Library Cache Size') . ').',
        );
    }

    /**
     * Whether this process is serving under FrankenPHP worker mode, which runs several
     * threads.
     *
     * It is delegated rather than checked inline. The obvious
     * `function_exists('frankenphp_handle_request')` also answers true under classic
     * FrankenPHP, which has this widget describe a one-request-per-process deployment as a
     * multi-threaded worker pool. See {@see FrankenPhpRuntime}.
     */
    private function isWorkerMode(): bool
    {
        return FrankenPhpRuntime::isWorkerMode();
    }
}

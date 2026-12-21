<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\SettingsRegistry;
use App\Core\Files\FolderListing;
use App\Core\Utils\Cast;

/**
 * Reads process memory from the OS, through Linux `/proc`, and on macOS, which has no `/proc`,
 * through {@see MacOsProcessFootprint}.
 *
 * Everything here is best-effort. A missing or unreadable file means this process cannot be
 * measured from here, which is an expected outcome: a process can exit between the directory
 * listing and the read, `smaps_rollup` needs PTRACE_MODE_READ so a process owned by another
 * user yields RSS instead of PSS, and Windows answers neither way. Those are answers rather than
 * failures to log, so the methods return null rather than a Result.
 *
 * `$procRoot` is a constructor parameter so the unit tests can point it at a fixture tree and
 * exercise the parsing on any OS. Production always uses `/proc`. A reader pointed at a tree of
 * its own reads no footprint of this machine, so a test on a Mac sees only its tree.
 *
 * @phpstan-type MappingEntry array{kind: string, file: string, size: int, pss: int}
 * @phpstan-type MappingTotals array{
 *     file_backed: int,
 *     data_files: int,
 *     anonymous: int,
 *     go_heap: int,
 *     shared_memory: int,
 *     largest: list<MappingEntry>,
 * }
 */
final class ProcessMemoryReader
{
    private const string DEFAULT_PROC_ROOT = '/proc';

    /** `Pss:` / `VmRSS:` lines report kilobytes, always with a ' kB' suffix. */
    private const int KB = 1024;

    /**
     * Where the Go runtime puts its heap on linux/amd64. It hints its arena reservations at
     * 0xc000000000 and grows upward in 64 MiB arenas, at an address no other allocator in this
     * process uses: glibc and musl heaps sit either at the brk break just above the binary,
     * around 0x55xx_xxxxxxxx for a PIE, or in the mmap region up near 0x7fxx_xxxxxxxx. The
     * address range is therefore a reliable signature for an anonymous mapping belonging to
     * the Go side of FrankenPHP, with no cooperation from the runtime. The ceiling is generous
     * at 2 TiB of heap while still ending far below where C mappings begin.
     */
    private const int GO_HEAP_BASE = 0xc000000000;
    private const int GO_HEAP_CEILING = 0x20000000000;

    /**
     * glibc sizes every per-thread malloc heap at HEAP_MAX_SIZE, 64 MiB, and mmaps it aligned
     * to that size, which is the signature of arena-per-thread memory growth. It only names
     * mappings in the diagnostic list and never builds a UI row, because the alignment can
     * coincide and on a static musl build it means nothing.
     */
    private const int MALLOC_ARENA_ALIGNMENT = 64 * 1024 * 1024;


    /** @var \Closure(int): ?int */
    private readonly \Closure $footprint;

    /**
     * @param ?\Closure(int): ?int $footprint The physical footprint of a process by its ID, which
     *        {@see MacOsProcessFootprint::bytes()} gives by default and which is null on every
     *        system but macOS.
     */
    public function __construct(
        private readonly string $procRoot = self::DEFAULT_PROC_ROOT,
        ?\Closure               $footprint = null,
    ) {
        $this->footprint = $footprint ?? ($procRoot === self::DEFAULT_PROC_ROOT
            ? (new MacOsProcessFootprint())->bytes(...)
            : static fn(int $pid): ?int => null);
    }

    /**
     * Whether `/proc` can be read, which lists the processes as well as measuring them. It is
     * false on Windows and macOS, where a {@see SpawnedProcessTable} lists them, although
     * {@see read()} still measures a process of a Mac.
     */
    public function isSupported(): bool
    {
        return @is_dir($this->procRoot . '/self');
    }

    /**
     * This process's memory, as PSS where it can be read and as the physical footprint on macOS.
     * It returns null where neither answers.
     *
     * @return array{bytes: int, metric: MemoryMetric}|null
     */
    public function readSelf(): ?array
    {
        return $this->readPath($this->procRoot . '/self') ?? $this->readFootprint((int) getmypid());
    }

    /**
     * A named process's memory, as {@see readSelf()} gives this one's.
     *
     * @return array{bytes: int, metric: MemoryMetric}|null
     */
    public function read(int $pid): ?array
    {
        if ($pid < 1) {
            return null;
        }

        return $this->readPath($this->procRoot . '/' . $pid) ?? $this->readFootprint($pid);
    }

    /**
     * This process's resident memory split by what backs it, from `/proc/self/smaps`.
     *
     * The breakdown's remainder was 562 MB on a 589 MB process, so everything PHP can
     * introspect accounted for 5% of it, and no PHP API goes further. smaps does: every mapping
     * carries its own `Pss` and the file it came from, so the residue separates into two
     * different things. File-backed memory is the executable and the shared libraries, which
     * are large because a static FrankenPHP binary is hundreds of MB of text, shared between
     * processes, and not something the app allocated or can release. Anonymous memory is
     * everything malloc'd: every worker thread's PHP arena, SQLite's page caches, the Go
     * runtime's heap and allocator fragmentation. Anonymous is the half that responds to
     * configuration.
     *
     * A shared-memory mapping, such as `/dev/zero`, `/SYSV…`, `/memfd:…` or `/anon_hugepage`,
     * names a pseudo-file but is not program text, so it counts as anonymous, which is where
     * OPcache's SHM belongs.
     *
     * The anonymous side is classified further, because on a production server it was 296 MB against
     * an empty database and anonymous stopped being an answer. Two subsets can be named
     * without guessing. `go_heap` is the anonymous mappings inside the Go runtime's address
     * signature, listed at GO_HEAP_BASE, holding Caddy, the Mercure hub and the config
     * watcher, and it is the slice of the process that GOMEMLIMIT bounds and no PHP setting
     * touches. `shared_memory` is the pseudo-file segments, where OPcache's SHM resides, whose
     * PSS is ground truth to compare against opcache's self-reported figures. Both are also
     * included in `anonymous`, which keeps its meaning of everything not backed by a program
     * file.
     *
     * `largest` lists the biggest individual mappings by PSS, classified, with sizes and no
     * addresses. The memory JSON is served without auth, and a mapped address list hands out
     * the process's ASLR layout.
     *
     * @return MappingTotals|null Null when smaps is unreadable.
     */
    public function selfMappingTotals(): ?array
    {
        $contents = @file_get_contents($this->procRoot . '/self/smaps');
        if (!is_string($contents) || $contents === '') {
            return null;
        }

        $totals = ['file_backed' => 0, 'data_files' => 0, 'anonymous' => 0, 'go_heap' => 0, 'shared_memory' => 0];
        /** @var list<array{kind: string, file: string, size: int, pss: int}> $entries */
        $entries = [];
        $current = null;

        foreach (explode("\n", $contents) as $line) {
            // A mapping header ends with the backing path when it has one:
            // "7f3c…-7f3c… r-xp 00000000 08:01 1234   /usr/local/bin/frankenphp"
            if (preg_match('/^([0-9a-f]+)-([0-9a-f]+)\s+\S+\s+\S+\s+\S+\s+\d+\s*(.*)$/i', $line, $header) === 1) {
                $start = Cast::hexToIntOrNull($header[1]);
                $end = Cast::hexToIntOrNull($header[2]);
                // The kernel's vsyscall page sits at ffffffffff600000, above the signed
                // 64-bit range, where hexdec() answers with a float and, from PHP 8.6 on,
                // raises a notice on every read. That page is kernel-owned and reports no Pss,
                // so skipping it leaves every total unchanged.
                $current = $start !== null && $end !== null
                    ? $this->classifyMapping($start, $end, trim($header[3]))
                    : null;
                continue;
            }

            if ($current === null || preg_match('/^Pss:\s+(\d+)\s*kB$/i', $line, $matches) !== 1) {
                continue;
            }

            $pss = (int) $matches[1] * self::KB;
            if ($current['kind'] === 'file') {
                $totals['file_backed'] += $pss;
            } elseif ($current['kind'] === 'data_file') {
                $totals['data_files'] += $pss;
            } else {
                $totals['anonymous'] += $pss;
                if ($current['kind'] === 'go_heap') {
                    $totals['go_heap'] += $pss;
                } elseif ($current['kind'] === 'shared_memory') {
                    $totals['shared_memory'] += $pss;
                }
            }

            if ($pss > 0) {
                $entries[] = ['kind' => $current['kind'], 'file' => $current['file'], 'size' => $current['size'], 'pss' => $pss];
            }
            // There is one Pss line per mapping, and this stops a stray duplicate from
            // double-counting.
            $current = null;
        }

        if ($totals['file_backed'] === 0 && $totals['data_files'] === 0 && $totals['anonymous'] === 0) {
            return null;
        }

        usort($entries, static fn(array $a, array $b): int => $b['pss'] <=> $a['pss']);
        $totals['largest'] = array_slice($entries, 0, SettingsRegistry::MEMORY_MAPPING_DIAGNOSTIC_LIMIT);

        return $totals;
    }

    /**
     * What one smaps mapping is, from the two facts its header offers, which are the address
     * range and the backing path.
     *
     *  - 'file' is a real file on disk, the binary or a shared library.
     *  - 'data_file' is a real file the process mapped as data rather than code it runs, such
     *    as the Mercure hub's Bolt store or an mmap'd SQLite database. It is split from 'file'
     *    because the two mean opposite things: program text is the unreleasable floor, and
     *    mapped data is clean pages the kernel can drop and the file's owner can shrink. Found
     *    live as a 3 GB mercure.db with 47 MB resident, masquerading as program floor.
     *  - 'shared_memory' is a pseudo-file standing in for RAM, such as OPcache's SHM.
     *  - 'go_heap' is unnamed and inside the Go allocator's address signature.
     *  - 'malloc_arena' is unnamed and 64 MiB-aligned, which is the shape of a glibc
     *    per-thread heap. It is a naming aid for the diagnostic list rather than a fact.
     *  - 'heap' and 'stack' are the kernel's own labels for the brk heap and main stack.
     *  - 'anonymous' is everything else malloc'd or mmap'd without a name.
     *
     * @return array{kind: string, file: string, size: int}
     */
    private function classifyMapping(int $start, int $end, string $path): array
    {
        $size = max(0, $end - $start);

        if ($this->isProgramFile($path)) {
            $kind = $this->isDataFile($path) ? 'data_file' : 'file';

            return ['kind' => $kind, 'file' => basename($path), 'size' => $size];
        }

        if ($path !== '' && str_starts_with($path, '/')) {
            return ['kind' => 'shared_memory', 'file' => basename($path), 'size' => $size];
        }

        if ($path === '[heap]') {
            return ['kind' => 'heap', 'file' => $path, 'size' => $size];
        }
        if ($path === '[stack]') {
            return ['kind' => 'stack', 'file' => $path, 'size' => $size];
        }

        if ($path === '' && $start >= self::GO_HEAP_BASE && $start < self::GO_HEAP_CEILING) {
            return ['kind' => 'go_heap', 'file' => '', 'size' => $size];
        }

        if ($path === '' && $start % self::MALLOC_ARENA_ALIGNMENT === 0) {
            return ['kind' => 'malloc_arena', 'file' => '', 'size' => $size];
        }

        return ['kind' => 'anonymous', 'file' => $path, 'size' => $size];
    }

    /**
     * A mapped file that is a database rather than code, decided by extension. It is an
     * allowlist because it must never misfire the other way. Calling a shared library data
     * understates the floor, while an exotic data file that slips through stays in the program
     * row, which is the behavior that existed before the split.
     */
    private function isDataFile(string $path): bool
    {
        $name = strtolower(basename($path));
        // A file that is deleted but still mapped keeps its name plus the kernel's marker.
        $name = preg_replace('/\s+\(deleted\)$/', '', $name) ?? $name;

        foreach (['.db', '.sqlite', '.sqlite3', '.bolt', '.db-wal', '.db-shm', '-journal'] as $suffix) {
            if (str_ends_with($name, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /** A real file on disk backing program text or data, rather than a pseudo-file standing in for RAM. */
    private function isProgramFile(string $path): bool
    {
        if ($path === '' || !str_starts_with($path, '/')) {
            return false;
        }

        foreach (['/dev/zero', '/SYSV', '/memfd:', '/anon_hugepage', '/anon_inode', '/dev/shm'] as $pseudo) {
            if (str_starts_with($path, $pseudo)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every live process whose command line runs a script out of `$binDir`, keyed by pid. It is
     * the app's own CLI tier, found without any PID bookkeeping.
     *
     * Scanning beats reading recorded PIDs out of the database. It needs no query on a path
     * the memory widget polls, it cannot go stale when a worker dies without clearing its row,
     * and it sees processes nothing recorded at all, such as a hand-run `bin/library-scan.php`
     * or a scan lane.
     *
     * {@see AppProcessCommandLine} decides what counts as one of the app's own, shared with
     * the Windows reader so the two platforms cannot drift on it.
     *
     * @param string $binDir     The absolute path of the app's bin/ directory.
     * @param int    $excludePid The measuring process, accounted for separately.
     * @return array<int, string> The command line per pid, with NULs rendered as spaces, in pid order.
     */
    public function discoverAppProcesses(string $binDir, int $excludePid): array
    {
        $handle = @opendir($this->procRoot);
        if ($handle === false) {
            return [];
        }

        $found = [];

        while (($entry = FolderListing::read($handle)) !== false) {
            if (!ctype_digit($entry)) {
                continue;
            }

            $pid = (int) $entry;
            if ($pid === $excludePid) {
                continue;
            }

            $cmdline = $this->readCmdline($pid);
            if ($cmdline === '' || !AppProcessCommandLine::runsAppScript($cmdline, $binDir)) {
                continue;
            }

            $found[$pid] = $cmdline;
        }

        closedir($handle);
        // `/proc` lists in no promised order.
        ksort($found);

        return $found;
    }

    /**
     * PSS first and VmRSS second. PSS is the only one of the two that sums across processes
     * without double-counting what they share, so it is always preferred. VmRSS is the
     * fallback for a process this one may look at but not trace.
     *
     * @return array{bytes: int, metric: MemoryMetric}|null
     */
    private function readPath(string $procPath): ?array
    {
        $pss = $this->kilobyteField($procPath . '/smaps_rollup', 'Pss');
        if ($pss !== null) {
            return ['bytes' => $pss, 'metric' => MemoryMetric::Pss];
        }

        $rss = $this->kilobyteField($procPath . '/status', 'VmRSS');
        if ($rss !== null) {
            return ['bytes' => $rss, 'metric' => MemoryMetric::Rss];
        }

        return null;
    }

    /** @return array{bytes: int, metric: MemoryMetric}|null */
    private function readFootprint(int $pid): ?array
    {
        $bytes = ($this->footprint)($pid);

        return $bytes === null ? null : ['bytes' => $bytes, 'metric' => MemoryMetric::Footprint];
    }

    /**
     * Reads a `Field:   1234 kB` line and returns it in bytes.
     *
     * The ' kB' unit is parsed rather than assumed to be pages. `/proc/<pid>/statm` is cheaper
     * but reports pages, and multiplying by a hard-coded 4096 understates by 4x or 16x on an
     * arm64 kernel with larger pages.
     */
    private function kilobyteField(string $file, string $field): ?int
    {
        $contents = @file_get_contents($file);
        if (!is_string($contents) || $contents === '') {
            return null;
        }

        if (preg_match('/^' . preg_quote($field, '/') . ':\s+(\d+)\s*kB$/mi', $contents, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1] * self::KB;
    }

    /** The process's command line with NUL separators rendered as spaces, or '' when unreadable. */
    private function readCmdline(int $pid): string
    {
        $raw = @file_get_contents($this->procRoot . '/' . $pid . '/cmdline');
        if (!is_string($raw) || $raw === '') {
            return '';
        }

        return trim(str_replace("\0", ' ', $raw));
    }
}

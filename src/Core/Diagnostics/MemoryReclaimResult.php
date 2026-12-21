<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * What one {@see MemoryReclaimer::reclaim()} run gave back.
 *
 * It carries both sides of the measurement rather than the difference, because the
 * difference alone is ambiguous. Four megabytes freed reads as a failed release until the
 * reader knows whether the process was 1.3 GB or 40 MB to begin with.
 */
final readonly class MemoryReclaimResult
{
    public function __construct(
        /** The process's memory before the release, or null where {@see ProcessMemoryReader} cannot read it. */
        public ?int $beforeBytes,
        /** The process's memory after the release, null under the same conditions. */
        public ?int $afterBytes,
        /** Which reading the two figures are, so the caller can label them. */
        public ?MemoryMetric $metric,
        /** Whether SQLite accepted `PRAGMA shrink_memory`. */
        public bool $sqliteReleased,
        /** The cycles PHP's cycle collector reclaimed, which is usually a small number. */
        public int $phpCyclesCollected,
        /**
         * Whether the C allocator was asked to hand its freed chunks to the operating
         * system. True and false are malloc_trim's own answers, that it released something
         * or had nothing, and null means no trim was possible on this platform. See
         * {@see AllocatorTrimmer}.
         */
        public ?bool $allocatorTrimmed = null,
        /** Why no trim could run, when the field above is null. */
        public ?AllocatorTrimGap $trimGap = null,
    ) {}

    /**
     * The bytes handed back to the operating system.
     *
     * It is zero rather than negative when the process grew during the release, because the
     * reading is of a live process and a request served on another thread mid-measurement
     * can outweigh what was freed.
     */
    public function freedBytes(): int
    {
        if ($this->beforeBytes === null || $this->afterBytes === null) {
            return 0;
        }

        return max(0, $this->beforeBytes - $this->afterBytes);
    }

    public function wasMeasured(): bool
    {
        return $this->beforeBytes !== null && $this->afterBytes !== null;
    }

    /**
     * The reading in words, and which of the differing conclusions the numbers support.
     *
     * A release that frees little is not a failed release. Without a trim, SQLite's pages
     * stay in glibc's arenas and the release frees 0 B, so the note names the
     * {@see AllocatorTrimGap} instead. With the trim a small figure means there was little
     * cached, and the standing memory is the interpreter, OPcache and FrankenPHP's Go side,
     * none of which this action reaches.
     */
    public function note(): string
    {
        // The panel shows this note alone when the release was not measured, so it opens with
        // what SQLite did rather than a bare "Released." that a refusal would contradict.
        if (!$this->wasMeasured()) {
            return ($this->sqliteReleased
                    ? 'Released.'
                    : 'SQLite refused PRAGMA shrink_memory, so the page cache is untouched.')
                . ' The process total could not be read, because this system has no '
                . '/proc, so there is no before and after to compare.'
                . ($this->allocatorTrimmed === null && $this->trimGap !== null ? ' ' . $this->trimGap->sentence() : '');
        }

        if (!$this->sqliteReleased) {
            return 'SQLite refused PRAGMA shrink_memory, so the page cache is untouched. '
                . 'Any change in the total is ordinary request traffic, not this action.';
        }

        $before = max(1, (int) $this->beforeBytes);
        if ($this->freedBytes() * 10 >= $before) {
            return 'The cache was holding real resident memory and the OS has it back. '
                . 'The next folder query on this worker will be cold; it refills from there.';
        }

        if ($this->allocatorTrimmed === null) {
            return 'SQLite released its cache, and the C allocator kept the freed pages rather '
                . 'than handing them to the OS, so the process barely shrank. '
                . ($this->trimGap?->sentence() ?? 'No malloc_trim could run here to ask it.');
        }

        return 'This worker\'s SQLite cache, PHP cycles, and the C allocator have all been '
            . 'asked, and the process barely shrank because there was little cached to give back. '
            . 'What remains resident is the PHP interpreter, OPcache, and the Go side of '
            . 'FrankenPHP (Caddy and the Mercure hub), which no PHP-side action reaches.';
    }
}

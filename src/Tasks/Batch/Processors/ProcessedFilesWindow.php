<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\SettingsRegistry;
use App\Core\Utils\PerfTrace;

/**
 * Answers a Skip Processed run's two questions, whether the live file at a path was processed
 * by the task and whether a library file was, from the processed memory of a chunk of the run's
 * own listed files at a time.
 *
 * The run follows its list in order, so the window reads the next chunk of the list when a file
 * outside the chunk is asked about, and lets the chunk before it go. A file asked about out of
 * the list's order, such as a file that moved while the run ran, is read on its own. So a run
 * holds the processed memory of one chunk, whatever the task processed before in this library
 * or any other, and it skips the same files a read of the task's whole memory skipped.
 */
final class ProcessedFilesWindow
{
    /** @var list<string> The run's listed files in the order it works them. */
    private array $order = [];

    /** Where the next chunk of the list starts. */
    private int $cursor = 0;

    /**
     * Each path of the chunk in hand, with its live library ID and whether the task processed it,
     * or null for a path with no live library file.
     *
     * @var array<string, array{0: int, 1: bool}|null>
     */
    private array $paths = [];

    /** @var array<int, bool> Each library ID the window knows the answer for, and the answer. */
    private array $ids = [];

    /**
     * @param \Closure(list<string>): array<string, array{0: int, 1: bool}> $readChunk Each path's live
     *        library ID and whether the task processed it, as
     *        {@see \App\Tasks\Execution\History\TaskRunHistory::fetchProcessedAmong()} reads them,
     *        or nothing for a read that failed.
     * @param \Closure(int): bool $wasProcessed Whether the task processed one library file, as
     *        {@see \App\Tasks\Execution\History\TaskRunHistory::wasProcessedBefore()} answers.
     */
    public function __construct(
        private readonly \Closure $readChunk,
        private readonly \Closure $wasProcessed,
        private readonly int $chunkFiles = SettingsRegistry::TASK_SKIP_PROCESSED_CHUNK_FILES,
    ) {}

    /**
     * Gives the window the run's listed files in the order the run works them.
     *
     * @param list<string> $files
     */
    public function follow(array $files): void
    {
        $this->order = $files;
        $this->cursor = 0;
        $this->paths = [];
        $this->ids = [];
    }

    /** The library ID of the live file at `$path` when the task processed it, else null. */
    public function processedIdAt(string $path): ?int
    {
        if (!array_key_exists($path, $this->paths)) {
            $this->readFor($path);
        }
        $known = $this->paths[$path] ?? null;

        return $known !== null && $known[1] ? $known[0] : null;
    }

    /** Whether the task processed the library file `$mediaFileId`. */
    public function isProcessed(int $mediaFileId): bool
    {
        if (!isset($this->ids[$mediaFileId])) {
            $this->ids[$mediaFileId] = ($this->wasProcessed)($mediaFileId);
        }

        return $this->ids[$mediaFileId];
    }

    /**
     * Reads the next chunk of the list when `$path` is in it, in place of the chunk in hand, and
     * `$path` alone beside the chunk in hand when it is not, so a file of a season or a title
     * that the run works a little out of the list's order costs one small read and the chunk
     * stays. A read that fails gives nothing, which answers that nothing in it was processed, so
     * those files are worked on, as a run whose processed memory could not be read works on every
     * file.
     */
    private function readFor(string $path): void
    {
        $chunk = array_slice($this->order, $this->cursor, $this->chunkFiles);
        if (in_array($path, $chunk, true)) {
            $this->cursor += count($chunk);
            $this->paths = [];
            $this->ids = [];
        } else {
            $chunk = [$path];
            // Files read alone are kept beside the chunk only up to a second chunk's worth, so a
            // run that works its list in another order still holds a bounded window.
            if (count($this->paths) >= 2 * $this->chunkFiles) {
                $this->paths = [];
                $this->ids = [];
            }
        }
        $this->paths += array_fill_keys($chunk, null);
        $perfMark = PerfTrace::mark();
        $read = ($this->readChunk)($chunk);
        PerfTrace::add('skip_map_load', $perfMark);
        foreach ($read as $file => [$mediaFileId, $processed]) {
            $this->paths[$file] = [$mediaFileId, $processed];
            $this->ids[$mediaFileId] = $processed;
        }
    }
}

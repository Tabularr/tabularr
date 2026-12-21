<?php

declare(strict_types=1);

namespace App\Tasks\Logging;

use App\Config\SettingsRegistry;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Expands the {@see FileLogMarker} lines in a stored job-level log into the per-file output
 * they reference, producing one seamless log for display.
 *
 * The per-file bytes live once in runtime.job_files.raw_output, and this reads them back at
 * view time, so storage holds no duplicate. A job log with no markers, from a run with no
 * per-file output, returns untouched through the fast path.
 *
 * Two things bound memory, because this runs inside the web request, whose limit the
 * Caddyfile sets to 256M in production, and a run's log scales with the number of files it
 * touched:
 *  - per-file output is fetched in chunks as the log is walked rather than up front, so only
 *    {@see SettingsRegistry::TASK_LOG_STITCH_FETCH_CHUNK} rows of raw output are resident at
 *    a time;
 *  - the stitched text is capped at {@see SettingsRegistry::TASK_LOG_STITCH_MAX_BYTES}, and
 *    past it the remaining files are summarized in a footer instead of inlined.
 *
 * The output accumulates into one string rather than an array of lines imploded at the end,
 * which would hold the array and its imploded copy at once.
 */
final class TaskLogStitcher
{
    /** Rendered in place of a marker whose per-file log was pruned from runtime.db. */
    private const string MISSING_PLACEHOLDER = '(per-file log no longer available)';

    /** The rule above and below the per-file section header, matching Logger's HEADER_SEPARATOR. */
    private const string DIVIDER = '--------------------------------------------------------------------------';

    /** How many leading lines of a per-file log may hold the line that names its file. */
    private const int NAMING_LINES = 4;

    /**
     * A captured line that names its file: the task's `File (n/m): path` banner or a find
     * task's `File: path`, after the record's level, time and identity.
     */
    private const string NAMING_LINE = '/^\[[A-Z]+\] \S+ \S+ \S+: (?:\[job=\d+ pid=\d+ seq=\d+\] )?\s*File(?: \(\d+\/\d+\))?: /';

    public function __construct(
        private readonly TaskLogRepository $taskLogRepository,
        private readonly ResultHandler     $resultHandler,
        private readonly ByteFormatter     $byteFormatter,
    ) {}

    /**
     * Return the job log with every marker line replaced by the referenced per-file text
     * verbatim, or by a placeholder when that per-file log is no longer stored. A non-marker
     * line passes through unchanged.
     *
     * A per-file text that names its file, as the task's own `File (n/m): path` banner does,
     * stands as it is. Any other gets a `File: <path>` header built here from the stored
     * job_files row, because a log written before the banner reached the saved log, a find
     * task's quiet file and a section's first file name nothing themselves. The header
     * carries no number, so it never contradicts the task's own count.
     */
    public function stitch(string $jobRawOutput): string
    {
        $ids = FileLogMarker::extractIds($jobRawOutput);
        if ($ids === []) {
            return $jobRawOutput;
        }

        $total = count($ids);

        // Per-file logs for the markers reached so far. It refills a chunk at a time and
        // clears as the walk advances, so the whole run's output is never resident at once.
        $logsById = [];
        $pending = $ids;

        $out = '';
        $fileIndex = 0;
        $truncatedAt = null;

        foreach (FileLogMarker::lines($jobRawOutput) as $line) {
            $markerId = FileLogMarker::idFromLine($line);
            if ($markerId === null) {
                $out .= $line . "\n";
                continue;
            }

            $fileIndex++;

            // Stop at the cap rather than walking the rest. The tail is not emitted, and
            // $total already tells the footer how much is left.
            if (strlen($out) >= SettingsRegistry::TASK_LOG_STITCH_MAX_BYTES) {
                $truncatedAt = $fileIndex;
                break;
            }

            if (!array_key_exists($markerId, $logsById)) {
                $logsById = $this->loadNextChunk($pending, $markerId);
            }

            $entry = $logsById[$markerId] ?? null;
            if ($entry === null) {
                $out .= "\n" . self::MISSING_PLACEHOLDER . "\n";
                continue;
            }
            $out .= (self::namesItsFile($entry['raw_output']) ? '' : $this->header($entry['file_path'])) . "\n";
            $out .= $entry['raw_output'] . "\n";
        }

        if ($truncatedAt !== null) {
            $out .= $this->truncationFooter($truncatedAt, $total);
        }

        // An explode and re-join is line-exact except for the trailing newline this loop
        // appends to the final line, so dropping it leaves a log without one unchanged.
        return substr($out, -1) === "\n" ? substr($out, 0, -1) : $out;
    }

    /**
     * Load the next chunk of per-file logs, starting at the marker needed now. It returns
     * the fresh map, replacing the previous chunk, which is behind the walk and is not asked
     * for again.
     *
     * The map holds a key for every id in the chunk, `null` where the row is gone. That is
     * what separates a chunk that has been read from one the walk has not reached, and the
     * two are different questions. getFileLogsByIds() returns only rows that still have
     * raw_output, so without the seeded keys one pruned per-file log reads as not loaded
     * yet: the caller reloads, the next chunk replaces the map, and every remaining marker
     * of the current chunk misses too, each draining another chunk out of $pending until it
     * is empty. One pruned row at file 250 of a 600-file run turned 351 files into the
     * placeholder, including all 100 in the second chunk, which had been fetched
     * successfully. Seeding the keys keeps the damage to the one row that is gone.
     *
     * On failure every marker in the chunk degrades to the placeholder, so the view never
     * shows a raw marker and never fails to render, and the chunk still counts as read for
     * the same reason.
     *
     * @param list<int> $pending Remaining ids in log order; consumed as chunks are taken.
     * @return array<int, array{file_path: string, raw_output: string}|null>
     */
    private function loadNextChunk(array &$pending, int $neededId): array
    {
        $position = array_search($neededId, $pending, true);
        if ($position !== false && $position > 0) {
            $pending = array_slice($pending, (int) $position);
        }

        $chunk = array_slice($pending, 0, SettingsRegistry::TASK_LOG_STITCH_FETCH_CHUNK);
        $pending = array_slice($pending, count($chunk));
        if ($chunk === []) {
            return [];
        }

        /** @var array<int, array{file_path: string, raw_output: string}|null> $covered */
        $covered = array_fill_keys($chunk, null);

        $logsResult = $this->taskLogRepository->getFileLogsByIds($chunk)
            ->log($this->resultHandler, __METHOD__);

        return $logsResult->isSuccess() ? $logsResult->getValue() + $covered : $covered;
    }

    /**
     * Closing note when the cap stopped the expansion. It names how many files were left out
     * and where to find them, so a truncated log does not read as a run that stopped.
     */
    private function truncationFooter(int $truncatedAt, int $total): string
    {
        $omitted = max(0, $total - $truncatedAt + 1);

        return "\n" . self::DIVIDER . "\n"
            . sprintf(
                'Log truncated at %s: %d of %s not shown (from file %d onward).',
                $this->byteFormatter->formatRounded(SettingsRegistry::TASK_LOG_STITCH_MAX_BYTES),
                $omitted,
                CountFormatter::withNoun($total, 'per-file log', 'per-file logs'),
                $truncatedAt,
            ) . "\n"
            . 'Open an individual file from the run to read its full log.' . "\n"
            . self::DIVIDER;
    }

    /**
     * Build the three-line section header, a blank spacer then a rule, the label and a rule,
     * that precedes a per-file block naming no file of its own, so file boundaries stand out
     * in the stitched job log. The path is omitted when it is not recorded.
     */
    private function header(string $path): string
    {
        return "\n" . self::DIVIDER . "\n" . ($path !== '' ? 'File: ' . $path : 'File') . "\n" . self::DIVIDER;
    }

    /** Whether a per-file log's leading lines name its file. */
    private static function namesItsFile(string $rawOutput): bool
    {
        $lines = explode("\n", $rawOutput, self::NAMING_LINES + 1);
        foreach (array_slice($lines, 0, self::NAMING_LINES) as $line) {
            if (preg_match(self::NAMING_LINE, $line) === 1) {
                return true;
            }
        }

        return false;
    }
}

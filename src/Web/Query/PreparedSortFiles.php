<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Library\Libraries\FolderGroupCountCacheRepository;

/**
 * Holds what a slow sort of titles or folders read, in files of the runtime directory, until the
 * sort that asked has read them.
 *
 * Such a sort takes seconds for a large library, and a query PHP has started cannot be ended. So
 * it is prepared by a request of its own, in steps: between two steps it looks whether the page
 * ended it, and an advisory `flock()` lets one such request run across every worker. With two
 * workers, the shipped number, one always answers the pages. A file is what lets either worker
 * sort by the values, because a TEMP table belongs to one.
 *
 * The steps answer, when they end, the change counts of the tables they read, which were read
 * before the first step, see {@see \App\Core\Database\Changes\ConnectionChangeProbe::watchedSince()},
 * and the file keeps those counts beside the values. A worker that fills a set from the file then
 * keeps the set while those counts hold, as it keeps a set it filled from the database itself,
 * rather than only until the next commit. Steps that read anything no count covers answer null,
 * so a set filled from their values is dropped on any commit, as before.
 *
 * A file holds the length of what follows, the stamp of {@see stamp()}, the counts as JSON, and
 * then one line for each step.
 */
class PreparedSortFiles
{
    /** The folder inside the runtime directory. */
    public const string FOLDER_NAME = AppDataRoot::TITLE_SORTS_FOLDER;

    private const string LANE_FILE = 'lane.lock';

    public function __construct(
        private readonly string $folder,
        private readonly LoggerInterface $logger,
        private readonly FolderGroupCountCacheRepository $fileStamps,
        private readonly MonotonicClock $monotonicClock,
    ) {}

    public static function defaultFolder(): string
    {
        return AppDataRoot::runtimeDir() . '/' . self::FOLDER_NAME;
    }

    /**
     * Whether the values of a sort are held. A view already open in that sort goes on with values
     * read up to {@see SettingsRegistry::TITLE_VALUES_KEPT_SECONDS} ago, so a scan that writes all
     * the time does not read them again for each block and each live update.
     */
    public function holds(string $key, bool $ofOpenView): bool
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        $written = @filemtime($path);
        $age = $written === false ? null : time() - $written;
        if ($age === null || $age >= SettingsRegistry::TITLE_VALUES_KEPT_SECONDS) {
            return false;
        }

        return $ofOpenView || ($age < SettingsRegistry::TITLE_SET_STAMP_SECONDS && $this->stampOfFile($path) === $this->stamp());
    }

    /**
     * Runs the steps and writes what they answered to the file, one line each, with the change
     * counts the steps answer when they end. The answer is `ready`, `busy` while another request
     * prepares a sort, or `ended` when the page ended it.
     *
     * @param \Closure(): \Generator $steps the steps, each a closure that reads one part, which return the change counts their values were read at
     * @return Result<string>
     */
    public function prepare(string $key, string $ticket, \Closure $steps): Result
    {
        if (!is_dir($this->folder)) {
            @mkdir($this->folder, 0o775, true);
        }
        $lane = @fopen($this->folder . '/' . self::LANE_FILE, 'c');
        if ($lane !== false && !flock($lane, LOCK_EX | LOCK_NB)) {
            fclose($lane);

            return Result::successWithString('busy', '', LogLevel::Debug);
        }
        try {
            $this->removeOldFiles();

            return $this->holds($key, false) ? Result::successWithString('ready', '', LogLevel::Debug) : $this->write($key, $ticket, $steps());
        } finally {
            if ($lane !== false) {
                flock($lane, LOCK_UN);
                fclose($lane);
            }
            @unlink($this->endMark($ticket));
        }
    }

    /** Ends the preparation a page asked for, at its next step. */
    public function end(string $ticket): void
    {
        if (!is_dir($this->folder)) {
            @mkdir($this->folder, 0o775, true);
        }
        @touch($this->endMark($ticket));
    }

    /**
     * What the steps answered, one line each, with the change counts they were read at, or null
     * when nothing is held or a write of it was cut short.
     *
     * @return array{lines: list<string>, watched: array<string, int>|null}|null
     */
    public function held(string $key): ?array
    {
        $handle = @fopen($this->path($key), 'r');
        if ($handle === false) {
            return null;
        }
        flock($handle, LOCK_SH);
        $length = (int) fgets($handle);
        $text = (string) stream_get_contents($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
        if ($length <= 0 || strlen($text) !== $length) {
            return null;
        }
        $lines = explode("\n", $text);

        return ['lines' => array_slice($lines, 2), 'watched' => self::counts($lines[1] ?? '')];
    }

    /**
     * The change counts a file's line names, or null for none, or for a text that is no such list.
     *
     * @return array<string, int>|null
     */
    private static function counts(string $line): ?array
    {
        // A line that is no JSON list names no counts, so the values are kept on no change.
        $decoded = Json::decodeValue($line, $error);
        if ($error !== null || !is_array($decoded) || $decoded === []) {
            return null;
        }
        $counts = [];
        foreach ($decoded as $table => $count) {
            if (!is_string($table) || !is_int($count)) {
                return null;
            }
            $counts[$table] = $count;
        }

        return $counts;
    }

    /**
     * @param \Generator<int, \Closure(): Result<string>, mixed, array<string, int>|null> $steps
     * @return Result<string>
     */
    private function write(string $key, string $ticket, \Generator $steps): Result
    {
        $startedAt = $this->monotonicClock->now();
        // Read before the values are, so a file that arrives meanwhile moves it.
        $lines = [$this->stamp(), 'null'];
        foreach ($steps as $step) {
            // The end's mark is a file another worker made.
            clearstatcache();
            if (is_file($this->endMark($ticket))) {
                return Result::successWithString('ended', '', LogLevel::Debug);
            }
            $line = $step();
            if ($line->isFailure()) {
                return $line;
            }
            $lines[] = $line->getValue();
        }
        $lines[1] = Json::encodeValue($steps->getReturn()) ?? 'null';
        $text = implode("\n", $lines);
        if (@file_put_contents($this->path($key), strlen($text) . "\n" . $text, LOCK_EX) === false) {
            return Result::fileSystemFailure('The values of the sort could not be written to ' . LogText::path($this->folder) . '.')->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->debug(sprintf(
            'Sort prepared in %s steps and %.1fms: %s.',
            CountFormatter::format(count($lines) - 2),
            ($this->monotonicClock->now() - $startedAt) * 1000,
            $key,
        ), LogCategory::forClass(self::class));

        return Result::successWithString('ready', '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private function stampOfFile(string $path): ?string
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return null;
        }
        fgets($handle);
        $stamp = trim((string) fgets($handle));
        fclose($handle);

        return $stamp;
    }

    /** What the files of every library stand at. An unreadable one matches nothing. */
    private function stamp(): string
    {
        $stamp = $this->fileStamps->stamp([]);

        return $stamp->isSuccess() ? (string) $stamp->getValue() : '-';
    }

    private function removeOldFiles(): void
    {
        $oldest = time() - SettingsRegistry::TITLE_VALUES_KEPT_SECONDS;
        foreach (glob($this->folder . '/*') ?: [] as $path) {
            if (basename($path) !== self::LANE_FILE && (int) @filemtime($path) < $oldest) {
                @unlink($path);
            }
        }
    }

    /**
     * The file of a sort. A file that holds no counts, as an older version of Tabularr wrote, has
     * another extension, so it is never read as one, and {@see removeOldFiles()} removes it.
     */
    private function path(string $key): string
    {
        return $this->folder . '/' . md5($key) . '.sort';
    }

    private function endMark(string $ticket): string
    {
        return $this->folder . '/' . md5($ticket) . '.ended';
    }
}

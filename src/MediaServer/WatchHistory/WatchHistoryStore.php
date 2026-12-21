<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Config\AppDataRoot;
use App\Core\Files\FolderListing;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * The saved watch histories, one folder each in the data root, newest first.
 *
 * A folder holds the marks as gzipped JSON lines and a manifest, which is written last and which
 * the list reads. A folder that does not have a save's name is never listed or deleted.
 */
final class WatchHistoryStore
{
    public const string NAME_PREFIX = AppDataRoot::WATCH_HISTORY_SAVE_PREFIX;

    /** How many saves may share the second that names them. */
    public const int MOST_PER_SECOND = 999;

    public const string MANIFEST = 'manifest.json';

    public const string MARKS = 'marks.jsonl.gz';

    /** What the last dry run of a restore found for this save, see {@see WatchRestorePreview}. */
    public const string PREVIEW = 'preview.json';

    /**
     * The file that holds the name of the last save that finished, so a name whose save was
     * deleted is not given again within its second. Its name does not start with {@see NAME_PREFIX}, so no
     * listing reads it as a save.
     */
    public const string LAST_NAME = AppDataRoot::WATCH_HISTORY_LAST_SAVE;

    /** The shape of a save's name, with a counter when two share a second. */
    private const string NAME_PATTERN = '/\Awatch-history-\d{8}-\d{6}(?:-\d{1,3})?\z/';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly PrivateDataFile $privateFile = new PrivateDataFile(),
    ) {}

    /** @return Result<WatchHistoryWriter> */
    public function create(int $savedAt): Result
    {
        $this->clearAbandoned();

        return WatchHistoryWriter::open(AppDataRoot::watchHistoryDir(), $savedAt, $this->privateFile);
    }

    /** @return list<WatchHistorySave> */
    public function saves(): array
    {
        $dir = AppDataRoot::watchHistoryDir();
        $names = is_dir($dir) ? @FolderListing::scan($dir, SCANDIR_SORT_DESCENDING) : false;
        $saves = array_values(array_filter(array_map($this->find(...), $names === false ? [] : $names)));
        usort($saves, static fn(WatchHistorySave $a, WatchHistorySave $b): int => [$b->savedAt, self::numberOf($b->name)] <=> [$a->savedAt, self::numberOf($a->name)]);

        return $saves;
    }

    /**
     * Where a save stands among the saves of its second: 1 for the first, which has no counter,
     * and the counter for every later one. Saves of one second are ordered by this number, because
     * their names sort `-10` before `-2`.
     */
    public static function numberOf(string $name): int
    {
        return preg_match('/-\d{6}-(\d{1,3})\z/', $name, $counter) === 1 ? (int) $counter[1] : 1;
    }

    /**
     * Deletes a server's older saves of everything past the newest ones, counted apart for each
     * server the connection reached and each choice of accounts. The newest save that holds an account
     * stays, whatever its age, so a server that names fewer accounts for a while takes nobody's last
     * save. The fullest save of an account, the one with the most of its marks, stays too while a newer
     * save that stays holds less than half of them, so a server that lost its watch history cannot push
     * out the last full save with saves of almost nothing. A save of titles never counts.
     *
     * @param int $keep How many stay, 0 for all.
     * @return list<WatchHistorySave> what was deleted
     */
    public function prune(string $connectionKey, int $keep): array
    {
        $saves = [];
        foreach ($keep > 0 ? $this->saves() : [] as $save) {
            if ($save->connectionKey === $connectionKey && !$save->isOfTitles()) {
                $choice = $save->accountIds;
                sort($choice);
                $saves[$save->serverId . "|" . implode(' ', $choice)][] = $save;
            }
        }

        $deleted = [];
        foreach ($saves as $group) {
            $fullest = self::fullest($group);
            $held = [];
            /** @var array<string, int> $fewest the fewest marks of each account in a newer save that stays */
            $fewest = [];
            foreach ($group as $index => $save) {
                $accounts = array_map(strval(...), array_keys($save->accounts));
                $holdsMore = array_diff($accounts, $held) !== [];
                $held = array_values(array_unique([...$held, ...$accounts]));
                $lastFull = array_any(
                    $accounts,
                    static fn(string $id): bool => ($fullest[$id] ?? '') === $save->name && 2 * ($fewest[$id] ?? PHP_INT_MAX) < $save->accounts[$id]['marks'],
                );
                if ($index >= $keep && !$holdsMore && !$lastFull && $this->delete($save)->isSuccess()) {
                    $deleted[] = $save;
                    continue;
                }
                foreach ($save->accounts as $id => $account) {
                    $fewest[(string) $id] = min($fewest[(string) $id] ?? PHP_INT_MAX, $account['marks']);
                }
            }
        }

        return $deleted;
    }

    /**
     * The name of the save with the most marks of each account that has any, the newest of those
     * with the same count.
     *
     * @param list<WatchHistorySave> $group newest first
     * @return array<string, string> by account id
     */
    private static function fullest(array $group): array
    {
        $most = [];
        $names = [];
        foreach ($group as $save) {
            foreach ($save->accounts as $id => $account) {
                $id = (string) $id;
                if ($account['marks'] > ($most[$id] ?? 0)) {
                    $most[$id] = $account['marks'];
                    $names[$id] = $save->name;
                }
            }
        }

        return $names;
    }

    /**
     * What the app wrote to the server a connection reaches, which a restore reads and adds to.
     * Another server at the address has items of the same ids, which the app did not write.
     *
     * @return Result<WatchWriteLog>
     */
    public function writeLog(string $connectionKey, string $serverId): Result
    {
        return WatchWriteLog::open(self::writeLogPath($connectionKey, $serverId), $this->privateFile);
    }

    /** Whether a record of the app's writes to that server is kept. */
    public function hasWriteLog(string $connectionKey, string $serverId): bool
    {
        return is_file(self::writeLogPath($connectionKey, $serverId));
    }

    /** Deletes the record of the app's writes to that server. One that is not there is deleted already. */
    public function dropWriteLog(string $connectionKey, string $serverId): bool
    {
        $path = self::writeLogPath($connectionKey, $serverId);

        return !is_file($path) || @unlink($path);
    }

    /**
     * Keeps what a dry run found, beside the save and as private as it. The next one replaces it.
     *
     * @return Result<null>
     */
    public function writePreview(WatchHistorySave $save, WatchRestorePreview $preview): Result
    {
        $path = AppDataRoot::watchHistoryDir() . '/' . $save->name . '/' . self::PREVIEW;
        $text = Json::encodeValue($preview->toArray());

        return $text !== null && WatchHistoryWriter::writeFile($path, $text, $this->privateFile)
            ? Result::success('', LogLevel::Debug)
            : self::failure('What the dry run found could not be written to ' . $path . '.');
    }

    /** What the last dry run of a save found, null when there is none. */
    public function preview(WatchHistorySave $save): ?WatchRestorePreview
    {
        $path = AppDataRoot::watchHistoryDir() . '/' . $save->name . '/' . self::PREVIEW;
        $text = is_file($path) ? @file_get_contents($path) : false;
        $found = $text === false ? null : Json::decodeValue($text, $error);

        return is_array($found) ? WatchRestorePreview::fromArray($found) : null;
    }

    /** Forgets what a dry run found, which a restore has made untrue. */
    public function dropPreview(WatchHistorySave $save): void
    {
        $path = AppDataRoot::watchHistoryDir() . '/' . $save->name . '/' . self::PREVIEW;
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** The save of this name, which comes from a request, or null when there is none. */
    public function find(string $name): ?WatchHistorySave
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return null;
        }
        $path = AppDataRoot::watchHistoryDir() . '/' . $name;
        $text = is_file($path . '/' . self::MANIFEST) ? @file_get_contents($path . '/' . self::MANIFEST) : false;
        if ($text === false) {
            return null;
        }
        $manifest = Json::decodeValue($text, $error);
        if (!is_array($manifest)) {
            $this->logger->notice('Skipped the watch history in ' . LogText::path($path) . ': its manifest does not read. ' . $error, LogCategory::forClass(self::class));

            return null;
        }

        return WatchHistorySave::fromArray($name, $manifest, self::sizeOf($path));
    }

    /**
     * Hands over every mark of a save. A save whose marks do not read to the end is a failure,
     * because a restore from part of one would leave out what it did not reach.
     *
     * @param callable(SavedWatchMark): void $each
     * @return Result<int> the marks handed over
     */
    public function readMarks(WatchHistorySave $save, callable $each): Result
    {
        $path = AppDataRoot::watchHistoryDir() . '/' . $save->name . '/' . self::MARKS;
        $handle = is_file($path) ? @gzopen($path, 'rb') : false;
        if ($handle === false) {
            return self::failure('The watch history ' . $save->name . ' could not be opened.');
        }
        $read = 0;
        while (($line = gzgets($handle)) !== false) {
            $row = Json::decodeValue($line, $error);
            $mark = is_array($row) ? SavedWatchMark::fromArray($row) : null;
            if ($mark === null) {
                break;
            }
            $read++;
            $each($mark);
        }
        gzclose($handle);

        return $read === $save->marks()
            ? Result::successWithInt($read, '', LogLevel::Debug)
            : self::failure(sprintf('The watch history %s is damaged. %d of its %d marks read.', $save->name, $read, $save->marks()));
    }

    /** @return Result<null> */
    public function delete(WatchHistorySave $save): Result
    {
        if (!self::removeFolder(AppDataRoot::watchHistoryDir() . '/' . $save->name)) {
            return self::failure('The watch history ' . $save->name . ' could not be deleted.');
        }
        if (!array_any($this->saves(), static fn(WatchHistorySave $other): bool => $other->connectionKey === $save->connectionKey)) {
            // A folder name may hold the characters a pattern reads, so the names are compared as text.
            $prefix = 'written-' . substr(hash('sha256', $save->connectionKey), 0, 16) . '-';
            foreach (FolderListing::scan(AppDataRoot::watchHistoryDir()) ?: [] as $name) {
                if (str_starts_with($name, $prefix) && str_ends_with($name, '.jsonl')) {
                    @unlink(AppDataRoot::watchHistoryDir() . '/' . $name);
                }
            }
        }

        return Result::success('Deleted the watch history ' . LogText::name($save->name) . '.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /** A connection's key and a server's id are any text, so their hashes name the file. */
    private static function writeLogPath(string $connectionKey, string $serverId): string
    {
        return AppDataRoot::watchHistoryDir() . '/' . AppDataRoot::name(AppDataRoot::WATCH_HISTORY_WRITTEN, substr(hash('sha256', $connectionKey), 0, 16), substr(hash('sha256', $serverId), 0, 16));
    }

    /** Deletes a save's folder and the files a save writes. A folder that holds another file stays. */
    public static function removeFolder(string $path): bool
    {
        foreach ([self::MANIFEST, self::MARKS, self::PREVIEW] as $file) {
            if (is_file($path . '/' . $file) && !@unlink($path . '/' . $file)) {
                return false;
            }
        }

        return !is_dir($path) || @rmdir($path);
    }

    public static function sizeOf(string $path): int
    {
        return (int) array_sum(array_map(
            static fn(string $file): int => (int) @filesize($path . '/' . $file),
            array_filter([self::MANIFEST, self::MARKS], static fn(string $file): bool => is_file($path . '/' . $file)),
        ));
    }

    /** Deletes what a run that died left more than a day ago, which has no manifest. */
    private function clearAbandoned(): void
    {
        $left = new \DateTimeImmutable('-1 day');
        foreach (glob(AppDataRoot::watchHistoryDir() . '/' . self::NAME_PREFIX . '*', GLOB_ONLYDIR) ?: [] as $path) {
            $modified = @filemtime($path);
            if (preg_match(self::NAME_PATTERN, basename($path)) === 1 && !is_file($path . '/' . self::MANIFEST) && $modified !== false && $modified < $left->getTimestamp()) {
                self::removeFolder($path);
            }
        }
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::fileSystemFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}

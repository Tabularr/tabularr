<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Core\Files\FolderListing;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * Writes one save: the marks as they are read, and the manifest last. A save with no manifest is
 * not listed, so a listed one is whole.
 *
 * The folder is 0700 and each file 0600 before a byte is written, so no other account on the
 * machine reads what people watched.
 */
final class WatchHistoryWriter
{
    /** @var resource|null */
    private $marks;

    private bool $failed = false;

    private function __construct(
        private readonly string $path,
        private readonly PrivateDataFile $privateFile,
    ) {}

    /**
     * @param string $dir The folder that holds every save.
     * @return Result<self>
     */
    public static function open(string $dir, int $savedAt, PrivateDataFile $privateFile): Result
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return self::failure('The folder ' . $dir . ' for watch history could not be made.');
        }
        $base = $dir . '/' . WatchHistoryStore::NAME_PREFIX . gmdate('Ymd-His', $savedAt);
        // The number after the highest of this second that a save has or had, so the new save is
        // listed after them and never takes the name of one that was deleted, which a link, a
        // restore, or its report may still name.
        for ($attempt = self::nextNumber($dir, basename($base)); ; $attempt++) {
            $path = $attempt === 1 ? $base : $base . '-' . $attempt;
            if ($attempt > WatchHistoryStore::MOST_PER_SECOND) {
                return self::failure('The folder ' . $dir . ' for watch history could not be written to.');
            }
            if (@mkdir($path, 0700)) {
                break;
            }
            if (!is_dir($path)) {
                return self::failure('The folder ' . $dir . ' for watch history could not be written to.');
            }
        }
        $writer = new self($path, $privateFile);
        $privateFile->createEmpty($path . '/' . WatchHistoryStore::MARKS);
        $handle = @gzopen($path . '/' . WatchHistoryStore::MARKS, 'ab6');
        if ($handle === false) {
            $writer->discard();

            return self::failure('A watch history file could not be made in ' . $dir . '.');
        }
        $writer->marks = $handle;

        return Result::successWithObject($writer, '', LogLevel::Debug);
    }

    /**
     * The number the next save of the second named `$base` takes: one more than the highest that
     * a folder of that second has, or that the last name given had when it was of that second.
     */
    private static function nextNumber(string $dir, string $base): int
    {
        $highest = 0;
        $last = @file_get_contents($dir . '/' . WatchHistoryStore::LAST_NAME);
        $names = @FolderListing::scan($dir) ?: [];
        foreach ([...$names, is_string($last) ? trim($last) : ''] as $name) {
            if ($name === $base || str_starts_with($name, $base . '-')) {
                $highest = max($highest, WatchHistoryStore::numberOf($name));
            }
        }

        return $highest + 1;
    }

    public function add(SavedWatchMark $mark): void
    {
        $line = Json::encodeValue($mark->toArray());
        if ($line === null || $this->marks === null || gzwrite($this->marks, $line . "\n") === false) {
            $this->failed = true;
        }
    }

    /**
     * Closes the save and lists it.
     *
     * @return Result<WatchHistorySave>
     */
    public function finish(WatchHistorySave $save): Result
    {
        $closed = $this->marks !== null && gzclose($this->marks);
        $this->marks = null;
        $manifest = Json::encodeValue($save->toArray());
        $path = $this->path . '/' . WatchHistoryStore::MANIFEST;
        if ($this->failed || !$closed || $manifest === null || !self::writeFile($path, $manifest, $this->privateFile)) {
            $this->discard();

            return self::failure('The watch history could not be written to ' . $this->path . '.');
        }
        // The name of the newest save that was listed, which prune may delete later. A save that
        // was discarded was never listed, so its name may be given again and leaves no file. A
        // failed write only loses the guard against a name given again, so the save stands.
        @file_put_contents(dirname($this->path) . '/' . WatchHistoryStore::LAST_NAME, basename($this->path));

        return Result::successWithObject($save->named(basename($this->path), WatchHistoryStore::sizeOf($this->path)), '', LogLevel::Debug);
    }

    /** Writes a file of a save, 0600 before its first byte. */
    public static function writeFile(string $path, string $text, PrivateDataFile $privateFile): bool
    {
        $privateFile->createEmpty($path);
        $privateFile->restrict($path);

        return @file_put_contents($path, $text) === strlen($text);
    }

    /** Deletes what was written. */
    public function discard(): void
    {
        if ($this->marks !== null) {
            gzclose($this->marks);
            $this->marks = null;
        }
        WatchHistoryStore::removeFolder($this->path);
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::fileSystemFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}

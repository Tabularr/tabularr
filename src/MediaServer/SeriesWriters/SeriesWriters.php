<?php

declare(strict_types=1);

namespace App\MediaServer\SeriesWriters;

use App\Config\AppDataRoot;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;

/**
 * Keeps two tasks from changing the numbers of one series on a media server at the same time.
 *
 * Each of them saves the watch marks, changes what the server shows, and puts the marks back by
 * file. Two at once would save marks the other has moved. Lock Titles and Summaries in Media Servers takes part because it
 * keeps the text an episode shows, and in the middle of such a change half of them show another. A claim is a file that names the series,
 * and its process holds the lock of a file beside it, so a run that is killed gives its series up.
 */
class SeriesWriters
{
    public const string SET_EPISODE_ORDER = 'Set Episode Order in Media Servers';
    public const string WRITE_PLEXMATCH = 'Write .plexmatch Files';
    public const string REMOVE_PLEXMATCH = 'Remove .plexmatch Files';
    public const string RENAME = 'Rename Files to Episode Order';
    public const string UNDO_RENAME = 'Undo Rename';
    public const string RENAME_TITLE_FOLDERS = 'Rename Title Folders from Template';
    public const string MATCH_TITLE_FOLDERS = 'Rename Title Folders to Match Media Manager';
    public const string LOCK_METADATA = 'Lock Titles and Summaries in Media Servers';

    /** What the lock's file adds to the claim's name. */
    public const string LOCK = AppDataRoot::LOCK_SUFFIX;
    private const string EXTENSION = '.claim';
    /** Held while a claim is looked for and written, so no two runs take one series. */
    private const string GATE = 'claims.lock';
    private const string NO_NOTE = 'The data folder took no note of the series, so nothing was changed.';

    public function __construct(
        private readonly string $directory,
        private readonly SeriesTwins $twins,
        private readonly WatchPutBackService $putBack,
    ) {}

    /**
     * Claims series whose watch history no other run puts back.
     *
     * @param list<string> $titlePaths The series' folders.
     * @return Result<SeriesWriterClaim>
     */
    public function claim(string $task, array $titlePaths): Result
    {
        $opened = $this->open($task);
        if ($opened->isFailure()) {
            return $opened;
        }
        $claim = $opened->getValue();
        $all = $this->twins->with($titlePaths);
        $taken = $all->isFailure() ? $all : $this->takeAll($claim, $all->getValue());
        $free = $taken->isFailure() ? $taken : $this->putBack->free($all->getValue());
        if ($free->isFailure()) {
            $claim->release();

            return $free;
        }

        return $opened;
    }

    /**
     * A claim of no series yet, for a run that takes one series after another.
     *
     * @return Result<SeriesWriterClaim>
     */
    public function open(string $task): Result
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            return self::noNote();
        }
        $path = $this->directory . '/' . (int) getmypid() . '-' . bin2hex(random_bytes(8)) . self::EXTENSION;
        $lock = @fopen($path . self::LOCK, 'c+e');
        if ($lock === false || !@flock($lock, LOCK_EX | LOCK_NB)) {
            return self::noNote();
        }
        $handle = @fopen($path, 'xe');
        if ($handle === false) {
            fclose($lock);
            @unlink($path . self::LOCK);

            return self::noNote();
        }
        $claim = new SeriesWriterClaim($handle, $lock, $path);

        return $claim->write((string) Json::encodeStored([$task]))
            ? Result::successWithObject($claim, 'The claim is open.', LogLevel::Debug)
            : self::noNote();
    }

    /**
     * Takes other series into a claim. A failure names who has one of them.
     *
     * @param list<string> $titlePaths The series' folders.
     * @return Result<null>
     */
    public function take(SeriesWriterClaim $claim, array $titlePaths): Result
    {
        $all = $this->twins->with($titlePaths);

        return $all->isFailure()
            ? Result::databaseFailure($all->getMessage())->withCategory(LogCategory::forClass(self::class))->withCause($all)
            : $this->takeAll($claim, $all->getValue());
    }

    /**
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    private function takeAll(SeriesWriterClaim $claim, array $titlePaths): Result
    {
        $lines = array_map(static fn(string $path): string => (string) Json::encodeStored([PathNormalizer::onDiskKey($path)]), $titlePaths);
        $gate = @fopen($this->directory . '/' . self::GATE, 'c+e');
        if ($gate === false || !@flock($gate, LOCK_EX)) {
            return self::noNote();
        }
        try {
            foreach (glob($this->directory . '/*' . self::EXTENSION) ?: [] as $path) {
                $holder = $path === $claim->path ? null : self::holder($path, $lines);
                if ($holder !== null) {
                    return Result::runtimeFailure(sprintf('%s is working on it. Run this again when that has ended.', $holder), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
                }
            }
            foreach ($lines as $line) {
                if (!$claim->write($line)) {
                    return self::noNote();
                }
            }
        } finally {
            fclose($gate);
        }

        return Result::success('The series is claimed.', LogLevel::Debug);
    }

    /**
     * The task that holds one of the series by this claim, or null. A claim whose process is gone is
     * taken away.
     *
     * @param list<string> $lines
     */
    private static function holder(string $path, array $lines): ?string
    {
        $lock = @fopen($path . self::LOCK, 'c+e');
        if ($lock !== false && @flock($lock, LOCK_EX | LOCK_NB)) {
            @unlink($path);
            fclose($lock);
            @unlink($path . self::LOCK);

            return null;
        }
        if ($lock !== false) {
            fclose($lock);
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            // It was released a moment ago.
            return null;
        }
        $held = explode("\n", $contents);
        $task = array_shift($held);
        $name = Json::decodeStoredArrayOrEmpty($task)[0] ?? null;

        return array_intersect($lines, $held) === [] ? null : (is_string($name) ? $name : 'Another task');
    }

    /** @return Result<never> */
    private static function noNote(): Result
    {
        return Result::fileSystemFailure(self::NO_NOTE)->withCategory(LogCategory::forClass(self::class));
    }
}

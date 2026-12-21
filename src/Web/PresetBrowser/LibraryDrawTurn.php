<?php

declare(strict_types=1);

namespace App\Web\PresetBrowser;

use App\Config\AppDataRoot;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use Closure;

/**
 * Lets one preset at a time be drawn on the person's library, because a big one reads every file for
 * seconds and holds one of the server's few workers while it does, and drops a drawing nobody waits for.
 *
 * The turn is a `flock()` on a file in the runtime directory, which the OS releases when the holder
 * dies, and a file beside it holds the ID of the drawing that has the turn, because Windows lets no
 * other process read a file one has locked. A drawing ID is the page's own token and the page's count
 * of drawings, such as `3f2a9c0d41e5b6a7-12`. A page waits only for its newest drawing, so a drawing
 * is dropped once its page drops it through {@see drop()}, which a page does when it steps to another
 * preset or closes the dialog, or once its page asks for a newer drawing. A third file keeps, for each
 * of the pages that dropped one most recently, the highest count it no longer waits for, so a drop is
 * never undone by a drop that comes after it. A dropped drawing does not start once it has the turn,
 * and one that runs stops at its next step, so it never holds a worker for a page left behind. A
 * drawing asked for while another of the same page has the turn waits for that one to stop, and one
 * asked for while another page's drawing has it is refused at once. A lock file that cannot be opened
 * lets every drawing run.
 */
final readonly class LibraryDrawTurn
{
    /** The file name inside the runtime directory. */
    public const string FILE_NAME = AppDataRoot::LIBRARY_DRAW_LOCK;

    /** The file that holds the ID of the drawing that has the turn, beside the lock file. */
    public const string HOLDER_FILE_NAME = AppDataRoot::LIBRARY_DRAW_HOLDER;

    /** The file that holds, for each page that dropped a drawing, the highest count it dropped, beside the lock file. */
    public const string DROPPED_FILE_NAME = AppDataRoot::LIBRARY_DRAW_DROPPED;

    /**
     * How many pages the file of drops remembers, the pages that dropped one most recently. A page
     * drops at most one drawing at a time while it waits for none, so the pages that dropped longer
     * ago have no drawing left to stop.
     */
    private const int DROPPED_PAGES_KEPT = 64;

    /** How long a drawing waits, in milliseconds, for the drawing of the same page before it to stop at a step. */
    public const int WAIT_MILLISECONDS = 8_000;

    /** How long a wait sleeps between two tries of the lock, in microseconds. */
    private const int RETRY_MICROSECONDS = 50_000;

    /** A drawing ID: the page's token of 16 hex digits, a hyphen, and the page's count of drawings. */
    private const string ID_PATTERN = '/^[0-9a-f]{16}-[0-9]{1,9}$/D';

    public function __construct(private string $path, private int $waitMilliseconds = self::WAIT_MILLISECONDS) {}

    public static function atDefaultPath(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    /** Whether the text is a drawing ID a page sends. An empty ID is none, and its drawing is never dropped. */
    public static function isDrawId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * What the closure answers, or a failure while another page's drawing runs. The drawing asks
     * {@see isDropped()} between its steps.
     *
     * @template T
     * @param Closure(): Result<T> $draw
     * @return Result<T>
     */
    public function hold(Closure $draw, string $drawId = ''): Result
    {
        $drawId = self::isDrawId($drawId) ? $drawId : '';
        $handle = $this->path === '' ? false : @fopen($this->path, 'c');
        if ($handle === false) {
            return $draw();
        }
        // The page waits for this drawing alone now, so every older drawing of it is dropped.
        $this->dropBefore($drawId);
        if (!$this->take($handle, $drawId)) {
            fclose($handle);

            return $this->isDropped($drawId)
                ? self::droppedAnswer()
                : Result::commandFailure('Tabularr is drawing another preset on your library. Try again once it is done.', LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->isDropped($drawId)) {
            flock($handle, LOCK_UN);
            fclose($handle);

            return self::droppedAnswer();
        }
        @file_put_contents($this->besidePath(self::HOLDER_FILE_NAME), $drawId, LOCK_EX);
        try {
            return $draw();
        } finally {
            @file_put_contents($this->besidePath(self::HOLDER_FILE_NAME), '', LOCK_EX);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Drops a drawing, and every older drawing of its page, which stop at their next step or do not
     * start. A text that is no drawing ID drops nothing.
     */
    public function drop(string $drawId): void
    {
        if (self::isDrawId($drawId)) {
            $this->dropUpTo(self::pageOf($drawId), self::countOf($drawId));
        }
    }

    /**
     * Whether the page of a drawing dropped it, or asked for a newer one. A drawing without an ID is
     * never dropped.
     *
     * @phpstan-impure
     */
    public function isDropped(string $drawId): bool
    {
        if (!self::isDrawId($drawId)) {
            return false;
        }
        $dropped = self::droppedCounts($this->read(self::DROPPED_FILE_NAME, 4096));

        return ($dropped[self::pageOf($drawId)] ?? 0) >= self::countOf($drawId);
    }

    /**
     * The answer of a drawing its page dropped, which nobody reads.
     *
     * @return Result<never>
     */
    public static function droppedAnswer(): Result
    {
        return Result::commandFailure('The drawing was dropped, because its page moved on.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Drops the drawings of the page of `$drawId` that came before it. */
    private function dropBefore(string $drawId): void
    {
        if (self::isDrawId($drawId) && self::countOf($drawId) > 1) {
            $this->dropUpTo(self::pageOf($drawId), self::countOf($drawId) - 1);
        }
    }

    /**
     * Records that `$page` waits for none of its drawings up to `$count`. The file is read and written
     * under its own lock, so two pages that drop at once both keep their drop.
     */
    private function dropUpTo(string $page, int $count): void
    {
        if ($this->path === '') {
            return;
        }
        $handle = @fopen($this->besidePath(self::DROPPED_FILE_NAME), 'c+');
        if ($handle === false) {
            return;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return;
            }
            $dropped = self::droppedCounts((string) stream_get_contents($handle));
            $highest = max($dropped[$page] ?? 0, $count);
            unset($dropped[$page]);
            $dropped[$page] = $highest;
            $dropped = array_slice($dropped, -self::DROPPED_PAGES_KEPT, null, true);
            $lines = '';
            foreach ($dropped as $each => $upTo) {
                $lines .= $each . '-' . $upTo . "\n";
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $lines);
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    /**
     * The highest dropped count of each page the file of drops names, oldest drop first. A line that
     * is no drawing ID is passed over.
     *
     * @return array<string, int>
     */
    private static function droppedCounts(string $text): array
    {
        $dropped = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if (self::isDrawId($line)) {
                $dropped[self::pageOf($line)] = max($dropped[self::pageOf($line)] ?? 0, self::countOf($line));
            }
        }

        return $dropped;
    }

    /**
     * Takes the turn, after the drawing of the same page that has it stops, or answers false.
     *
     * @param resource $handle
     */
    private function take($handle, string $drawId): bool
    {
        if (flock($handle, LOCK_EX | LOCK_NB)) {
            return true;
        }
        $holder = $this->read(self::HOLDER_FILE_NAME, 64);
        if ($drawId === '' || !self::isDrawId($holder) || self::pageOf($holder) !== self::pageOf($drawId)) {
            return false;
        }
        // The holder is an older drawing of this page, which hold() dropped, so it stops at its next step.
        $until = hrtime(true) + $this->waitMilliseconds * 1_000_000;
        while (hrtime(true) < $until) {
            usleep(self::RETRY_MICROSECONDS);
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                return true;
            }
            // A newer drawing of the page dropped this one while it waited, so it waits no longer.
            if ($this->isDropped($drawId)) {
                return false;
            }
        }

        return false;
    }

    private static function pageOf(string $drawId): string
    {
        return explode('-', $drawId, 2)[0];
    }

    private static function countOf(string $drawId): int
    {
        return (int) explode('-', $drawId, 2)[1];
    }

    /**
     * What one of the files beside the lock file holds, up to `$length` bytes, or an empty text.
     *
     * @param int<0, max> $length
     */
    private function read(string $fileName, int $length): string
    {
        $text = @file_get_contents($this->besidePath($fileName), length: $length);

        return is_string($text) ? trim($text) : '';
    }

    private function besidePath(string $fileName): string
    {
        return dirname($this->path) . '/' . $fileName;
    }
}

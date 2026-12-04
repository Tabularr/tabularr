<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;

/**
 * Turns how far one connection's read of titles has come into the task's line, so the line
 * moves with every page or batch the connection answers rather than standing still on
 * "Reading 3,494 titles again from Jellyfin." until the whole read ends.
 *
 * A pass that counts titles puts its count on the line, such as "Reading titles again from
 * Jellyfin: 1,500 of 3,494.". A media manager's pass counts titles in every advance it
 * reports. A media server's pass counts the items it fetches by id in the advances it names
 * `titles`, which is one item for each title in each library that holds it. A media server
 * reads a title it found no item for in a second pass that starts again at 0, so a pass that
 * starts below where the last one stood is added onto the count rather than taking it back.
 *
 * A media server that walks a library instead counts the library's own items, so the line keeps
 * how many titles the read asks for and adds the walk's note in parentheses, such as "Reading
 * 3,494 titles again from Jellyfin (Movies: 1,500 of 34,000 movies).". Every note a pass gives,
 * such as "merging metadata", follows the line in parentheses, and an empty note gives no line.
 *
 * The task's reporter spaces the lines it writes and publishes to
 * {@see \App\Config\SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS}, so a pass that
 * advances many times a second costs no more writes than one that advances once.
 */
final class TitleReadProgress implements WorkProgressListener
{
    /** The advance detail a media server's fetch by id sends, whose numbers count titles. */
    private const string TITLES_DETAIL = 'titles';

    /** The detail of a walk's closing advance, which says nothing a person needs. */
    private const string FINISHING_DETAIL = 'finishing up';

    /** Whether a pass has counted titles yet, which puts the count on the line. */
    private bool $counted = false;

    /** The count of the passes this read finished before the one that runs now. */
    private int $before = 0;

    private int $done = 0;
    private int $total = 0;

    /**
     * @param string $connectionName The connection the titles are read from, as the line names it.
     * @param int $titles How many titles the read asks for, which the line says until a pass counts them.
     * @param bool $everyAdvanceCountsTitles True for a media manager's pass, false for a media server's.
     * @param \Closure(string, bool=): void $say Hears each line, and true with the first, which opens the step.
     * @param string $opening The line until a pass counts titles, in place of the count of titles asked for, for a read of whole libraries.
     */
    public function __construct(
        private readonly string $connectionName,
        private readonly int $titles,
        private readonly bool $everyAdvanceCountsTitles,
        private readonly \Closure $say,
        private readonly string $opening = '',
    ) {}

    /** Says the line before any pass has reported anything. */
    public function start(): void
    {
        ($this->say)($this->line() . '.', true);
    }

    public function advance(int $done, int $total, string $detail = ''): void
    {
        if (!$this->everyAdvanceCountsTitles && $detail !== self::TITLES_DETAIL) {
            // A walk counts libraries, so only the library it reached is news.
            if ($detail !== self::FINISHING_DETAIL) {
                $this->note($detail);
            }

            return;
        }
        if ($total < 1) {
            return;
        }
        $done = max(0, min($done, $total));
        // A pass that starts again below where the last one stood is the next pass of this read.
        if ($this->counted && $done < $this->done - $this->before) {
            $this->before = $this->done;
        }
        $this->counted = true;
        $this->done = $this->before + $done;
        $this->total = $this->before + $total;
        ($this->say)($this->line() . '.');
    }

    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        $detail = rtrim(trim($detail), '.');
        if ($detail === '') {
            return;
        }
        ($this->say)($this->line() . ' (' . $detail . ').');
    }

    private function line(): string
    {
        if (!$this->counted) {
            return $this->opening !== ''
                ? $this->opening
                : sprintf('Reading %s again from %s', CountFormatter::withNoun($this->titles, 'title', 'titles'), $this->connectionName);
        }

        return sprintf(
            'Reading titles again from %s: %s of %s',
            $this->connectionName,
            CountFormatter::format($this->done),
            CountFormatter::format(max($this->total, $this->done)),
        );
    }
}

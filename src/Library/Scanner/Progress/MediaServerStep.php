<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Core\Progress\ProgressCount;
use App\Core\Utils\CountFormatter;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanWorkload;
use App\MediaServer\Support\MediaServerWalkProgress;
use Override;

/**
 * A media server's pass, such as Plex's, Jellyfin's, or Emby's, which reads the libraries the
 * scan changed. A forced pass reads every file in scope at its type's walk cost, its music left
 * for wave 2 when the walk found new music.
 *
 * A server counts libraries rather than titles, so its row shows the walk inside the library it
 * reads, and once it ends, what it read. Its lane's first pass runs beside media info and slows
 * media info's reads while it does.
 */
final class MediaServerStep extends LaneStep
{
    /**
     * Time in microseconds the media servers' lanes take over their first pass before any title.
     * On production's repeat scan of 2026-11-20 they took 9.7 s to 25.6 s for 70 titles.
     */
    public const int LANE_FIRST_PASS_FIXED_COST_MICROSECONDS = 20_000_000;

    /**
     * Time in microseconds the media servers' lanes take per title of their first pass.
     * Production's first scan of 2026-11-20 ended them 23.4 min in for 47,000 titles.
     */
    public const int LANE_FIRST_PASS_TITLE_COST_MICROSECONDS = 30_000;

    /**
     * What the server read, as titles and files matched, or null while it reported none.
     *
     * @var array{int, int}|null
     */
    private ?array $read = null;

    /** The media server step of `$phase` in the scan `$reporter` reports, or null for a phase that is no media server. */
    public static function in(ScanProgressReporter $reporter, ScanPhase $phase): ?self
    {
        $step = $reporter->step($phase);

        return $step instanceof self ? $step : null;
    }

    /** Seconds the media servers' lanes take over a first pass of `$titles` titles. */
    public static function laneFirstPassSeconds(int $titles): float
    {
        return self::seconds(
            self::LANE_FIRST_PASS_FIXED_COST_MICROSECONDS
            + max(0, $titles) * self::LANE_FIRST_PASS_TITLE_COST_MICROSECONDS,
        );
    }

    /**
     * Adds what one pass of the server read, the titles and files it matched, to the step's total.
     * A server row counts no units, so its finished row shows this total in the counter cell.
     */
    public function recordRead(int $titles, int $files): void
    {
        [$readTitles, $readFiles] = $this->read ?? [0, 0];
        $this->read = [$readTitles + max(0, $titles), $readFiles + max(0, $files)];
    }

    #[Override]
    public function readFigure(): string
    {
        if ($this->read === null) {
            return '';
        }

        return CountFormatter::withNoun($this->read[0], 'title', 'titles') . ', ' . CountFormatter::withNoun($this->read[1], 'file', 'files');
    }

    #[Override]
    protected function forcedFirstPassSeconds(ScanWorkload $whole): float
    {
        $files = $whole->knownOtherFiles + $whole->newVideoFiles + $whole->newOtherFiles + $whole->unwalkedFiles
            + ($whole->newAudioFiles > 0 ? 0 : $whole->knownAudioFiles);

        return self::seconds($files * $this->phase->forcedFileMicroseconds());
    }

    /**
     * How long the lane runs its first pass beside media info: the longest of its forced pass,
     * from `$whole` when given and else from its last size, and a pass over `$titles` titles.
     */
    #[Override]
    public function besideWindow(int $titles, ?ScanWorkload $whole): float
    {
        $forced = $whole === null ? ($this->firstPassSeconds ?? 0.0) : ($this->firstPassSecondsFrom($whole) ?? 0.0);

        return max($forced, self::laneFirstPassSeconds($titles));
    }

    #[Override]
    public function slowsTheReadsBeside(): bool
    {
        return true;
    }

    #[Override]
    protected function unheldPassName(): string
    {
        return 'all but music';
    }

    /**
     * A server counts libraries, so an advance whose detail is the noun of what it counts, as the
     * read of titles by ID names its units `titles`, is a walk count, and the count cell shows it
     * while the message keeps what it said. Any other advance with a detail starts the next
     * library, which ends the walk count of the one before.
     */
    #[Override]
    public function walkOfAdvance(int $done, int $total, string $detail, ?ProgressCount $walk): array
    {
        if ($detail === '') {
            return [$detail, $walk];
        }
        if (MediaServerWalkProgress::isUnit($detail)) {
            $walk = new ProgressCount('', $done, $total, $detail);

            return [$walk->figure(), $walk];
        }

        return [$detail, null];
    }
}

<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Core\Files\FileTypeService;
use App\Core\Progress\ProgressCount;
use App\Library\ValueObjects\ScanWorkload;
use Override;

/**
 * The walk of the scan's folders and its comparison of each file with the database, priced by
 * the files it finds: a new audio file, a new file of any other kind, and a file the database
 * already holds, each at its own cost, measured on a large library's first scans.
 *
 * It earns its time file by file, at the cost of each file's class in the slice being walked, so
 * a slice of music moves the bar at music's pace. While it runs the bar stays within its share of
 * the predicted time, because a walk that finds more files than it was sized for grows that time
 * behind a bar that keeps what it spent.
 *
 * It also measures how fast the scan's shares answer. When it runs slower than its estimate the
 * files sit on a slow share, and the steps that read them later hear of it, see
 * {@see beforeTick()}.
 */
final class WalkStep extends ScanStep
{
    /** The cost classes of a file, by its extension. Audio and video files walk and read at their own costs. */
    public const string AUDIO = 'audio';

    public const string VIDEO = 'video';

    public const string OTHER = 'other';

    /**
     * Time in microseconds the file walk takes per new audio file. Production reconciled its
     * audio files on 2026-11-17 at 18.5 ms each.
     */
    public const int AUDIO_FILE_COST_MICROSECONDS = 17_300;

    /**
     * Time in microseconds the file walk takes per new file that is not audio. Production
     * reconciled 395,000 of them in 3 h 30 min on 2026-11-17, 32.0 ms each.
     */
    public const int OTHER_FILE_COST_MICROSECONDS = 35_600;

    /**
     * Time in microseconds the file walk takes per file the database already holds. A large library's
     * plain scan after its first walked 138,000 known files in about 14.8 s.
     */
    public const int KNOWN_FILE_COST_MICROSECONDS = 107;

    /**
     * How many times slower than its estimate the walk must run before the steps that read from
     * its shares are priced by it. A large library's first walk ran 1.02 to 1.19 times its estimate on
     * its own disks, which are the disks its costs were measured on, and the lab guest's slow
     * share 4.5 times.
     */
    public const float SLOW_FACTOR = 1.5;

    /**
     * The most times its cost media info is priced at after a walk slower than its estimate. A lab
     * guest's Samba share with 20 ms added each way walked 300 new files 4.5 times slower than
     * their estimate and read their media info 3.1 times slower than its Standard cost. A read
     * slower still is priced at its own pace once it has shown one, but an estimate too high holds
     * the bar back until the step ends, so the walk's factor is not taken past this.
     */
    public const float SLOWDOWN_CAP = 4.0;

    /** The seconds each audio file and each other file of the slice being walked earns. */
    private float $audioFileSeconds = 0.0;

    private float $otherFileSeconds = 0.0;

    /** The seconds of work the walk has done, at its files' costs. */
    private float $secondsDone = 0.0;

    /** The slowdown the walk last told the steps that read from its shares, 1 while it told none. */
    private float $toldSlowdown = 1.0;

    /** The cost class of a file by its extension: audio, video, or other. */
    public static function fileClass(string $path): string
    {
        return match (FileTypeService::getCategory(pathinfo($path, PATHINFO_EXTENSION))) {
            FileTypeService::CATEGORY_AUDIO => self::AUDIO,
            FileTypeService::CATEGORY_VIDEO => self::VIDEO,
            default => self::OTHER,
        };
    }

    public static function isAudio(string $path): bool
    {
        return self::fileClass($path) === self::AUDIO;
    }

    /** Seconds the walk's comparison takes for a workload's files. */
    public static function workloadSeconds(ScanWorkload $workload): float
    {
        return self::seconds(
            $workload->newAudioFiles * self::AUDIO_FILE_COST_MICROSECONDS
            + ($workload->newVideoFiles + $workload->newOtherFiles) * self::OTHER_FILE_COST_MICROSECONDS
            + ($workload->knownAudioFiles + $workload->knownOtherFiles + $workload->unwalkedFiles) * self::KNOWN_FILE_COST_MICROSECONDS,
        );
    }

    /**
     * Seconds the walk's comparison takes per audio file and per other file of a slice, its new
     * and known files averaged, so the slice's files earn exactly its {@see workloadSeconds()}.
     *
     * @return array{float, float} [audio, other]
     */
    public static function fileSeconds(ScanWorkload $slice): array
    {
        $other = $slice->newVideoFiles + $slice->newOtherFiles;

        return [
            self::average(
                $slice->newAudioFiles * self::AUDIO_FILE_COST_MICROSECONDS
                + $slice->knownAudioFiles * self::KNOWN_FILE_COST_MICROSECONDS,
                $slice->newAudioFiles + $slice->knownAudioFiles,
            ),
            self::average(
                $other * self::OTHER_FILE_COST_MICROSECONDS
                + $slice->knownOtherFiles * self::KNOWN_FILE_COST_MICROSECONDS,
                $other + $slice->knownOtherFiles,
            ),
        ];
    }

    /** Prices the files of the slice the walk is about to compare. */
    #[Override]
    public function walkSlice(ScanWorkload $slice): void
    {
        [$this->audioFileSeconds, $this->otherFileSeconds] = self::fileSeconds($slice);
    }

    #[Override]
    protected function estimateFrom(ScanWorkload $whole): float
    {
        return self::workloadSeconds($whole);
    }

    #[Override]
    public function countFile(bool $audio): void
    {
        $this->secondsDone += $audio ? $this->audioFileSeconds : $this->otherFileSeconds;
    }

    #[Override]
    public function progress(): float
    {
        $estimate = $this->estimate();

        return $estimate > 0.0 ? min(1.0, $this->secondsDone / $estimate) : parent::progress();
    }

    #[Override]
    public function capsTheBar(): bool
    {
        return true;
    }

    #[Override]
    public function goesOverFiles(): bool
    {
        return true;
    }

    /**
     * Tells the steps that read from the scan's shares when the walk runs slower than its
     * estimate. Media info's costs were measured on a fast disk, and its reads come from the
     * same share the walk lists, so a walk 4 times slower than its estimate says the reads will be
     * slower too. Without it a lab guest's slow share showed 88% when its walk ended at 21% of the
     * scan's time, because media info shows its own pace only once it has read a tenth of its
     * files for 10 s, and the bar never moves back.
     *
     * The walk's pace is its time over the cost of the files it has compared, taken once it has
     * run {@see ScanStep::paceEvidence()} seconds and compared
     * {@see ScanStep::PACE_AFTER_SHARE} of its estimate. It is taken again at each update until
     * the walk ends, so the walk's whole time sets the last one, and it stops at
     * {@see SLOWDOWN_CAP}. A walk less than
     * {@see SLOW_FACTOR} times slower than its estimate tells them
     * nothing, because a large library's own walks vary that much.
     */
    #[Override]
    public function beforeTick(): void
    {
        $estimate = $this->estimate();
        $host = $this->host();
        $ran = max(0.0, $host->now() - ($this->startedAt ?? $host->now()));
        $compared = min($this->secondsDone, $estimate);
        if ($estimate <= 0.0 || $compared < self::PACE_AFTER_SHARE * $estimate || $ran < self::paceEvidence()) {
            return;
        }
        $pace = $ran / $compared;
        $slowdown = $pace < self::SLOW_FACTOR ? 1.0 : min(self::SLOWDOWN_CAP, $pace);
        if ($slowdown === $this->toldSlowdown) {
            return;
        }
        $this->toldSlowdown = $slowdown;
        $walked = $host->work()->walked;
        $newFiles = $walked === null ? 0 : $walked->newAudioFiles + $walked->newVideoFiles;
        foreach ($host->steps() as $step) {
            $step->onSlowShare($slowdown, $newFiles);
        }
    }

    /**
     * The walk's count of the files it has checked, which the run's results bar shows as "2,550
     * of 3,181 checked", so the walk's line leaves it out.
     */
    #[Override]
    public function checkedCount(): ?ProgressCount
    {
        if ($this->total <= 0) {
            return null;
        }

        return new ProgressCount('', min(max(0, $this->done), $this->total), $this->total, $this->phase->unit());
    }

    private static function average(int $microseconds, int $files): float
    {
        return $files > 0 ? self::seconds($microseconds / $files) : 0.0;
    }
}

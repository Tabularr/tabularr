<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Library\ValueObjects\ScanWorkload;
use Override;

/**
 * The check of the files the media managers and the media servers did not list, over the files
 * the walk changed, priced per file after opening reads for each media server of the scan.
 */
final class UnlistedFileStep extends ScanStep
{
    /**
     * Time in microseconds the unlisted-file check takes per changed file. It took about 7.8 s for
     * production's 138,000 files on 2026-11-20.
     */
    public const int FILE_COST_MICROSECONDS = 56;

    /**
     * Time in microseconds the unlisted-file check takes before any file for each media server the
     * scan reads, which it opens to find the files that server has not listed. Production's repeat
     * scan of 2026-11-20 read three media servers and took 3.7 s for 213 files, and guest 949's
     * check with no media server took 5 ms.
     */
    public const int SERVER_COST_MICROSECONDS = 1_230_000;

    /**
     * Time in microseconds the unlisted-file check takes for each file a media server is owed for
     * a library an earlier scan left unsettled, which it asks that server about on top of the
     * scan's changed files. SPEED-HUNT-FOLLOWUPS measured 27 µs a file on Emby's 570,989 and
     * 22 µs on Plex's 373,714 on 2026-12-05.
     */
    public const int OWED_FILE_COST_MICROSECONDS = 27;

    #[Override]
    protected function estimateFrom(ScanWorkload $whole): float
    {
        return $whole->newFiles() * $this->unitSeconds();
    }

    #[Override]
    public function unitSeconds(): float
    {
        return self::seconds(self::FILE_COST_MICROSECONDS);
    }

    /**
     * The check's opening reads: what each media server of the plan read, its folders, its
     * library marks, and the files it has not listed. A check with no media server opens almost
     * nothing. Guest 949's check of a Music library with Lidarr alone took 5 ms, where one fixed
     * price for every check put the bar 45 points behind the time.
     */
    #[Override]
    public function fixedSeconds(): float
    {
        $servers = 0;
        foreach ($this->host()->plan()->phases as $phase) {
            if ($phase->mediaServerType() !== null) {
                $servers++;
            }
        }

        return self::seconds(self::SERVER_COST_MICROSECONDS * $servers);
    }
}

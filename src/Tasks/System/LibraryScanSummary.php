<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\Result;
use App\Library\Models\EnrichmentOutcome;
use App\Library\Models\ScanStats;
use App\Library\Scanner\ScanOutcomeSentence;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Execution\Models\TaskRunSummary;

/**
 * A library scan's run summary, built one way for the worker's scan task and the CLI's
 * owned-job scan so the two cannot report the same scan differently.
 */
final class LibraryScanSummary
{
    /**
     * Maps ScanStats onto the job's result buckets.
     *
     * `total` counts the files seen on disk, as LIBRARY_SCAN_CONTRACT "A full scan takes in the
     * folders that changed while it ran" requires, so a missing row is not one of them. `evaluated` excludes files
     * with no owning library. `changed` is the items the scan changed in the database: new,
     * renamed, moved, relinked and changed files plus the rows marked missing, and `matched`
     * is the new files among them, which the bar counts apart as added. The
     * scanner surfaces no per-file failure disposition, so `failed` stays 0. `skipped` is the
     * files the pipeline refused for having no owning library, so a run that walked 942 files
     * and indexed none of them does not read as an ordinary success.
     *
     * `scopeIncomplete` is set when the run did not see everything it was asked to, because of
     * a configured root the pre-flight could not open or a directory the walk met and could
     * not enter. Neither is a failure, since every reachable file was indexed and no item
     * errored, and neither is a no-op. It is the engine's completed-with-warning: terminal
     * status `completed`, closed at warning level with its message kept. Files the walk could
     * reach but could not stat are not here, because the scope was covered, and the closing
     * sentence says so with a count.
     *
     * A run that walked no files counts what its closing sentence counts instead: every
     * title, or file for media info, an enrichment phase refreshed or could not refresh, the
     * ones whose values changed, and the ones it could not refresh as failed. A title a media
     * manager answered that it does not have is checked and no failure. A connection that has none
     * of the titles it was asked about, or none of a library folder's, closes the run at warning
     * level, because a wrong path mapping answers so, and the run would otherwise read as one with
     * nothing to look at.
     */
    public static function fromStats(ScanStats $stats): TaskRunSummary
    {
        if ($stats->isEnrichmentOnly()) {
            return self::fromEnrichmentOutcomes($stats);
        }

        $total = $stats->getTotalScanned();
        $changed = $stats->getNewFiles()
            + $stats->getRenamed()
            + $stats->getMoved()
            + $stats->getRelinked()
            + $stats->getChanged()
            + $stats->getMissing();
        $scopeIncomplete = $stats->getUnreadableDirectories() !== []
            || $stats->getSkippedRoots() !== []
            || self::leftServerPagesUnread($stats)
            || self::hintsAtAPathMapping($stats);
        // What the scan changed of the files it saw is its count, which the results bar shows, so
        // the closing sentence says only what is not a count, and only when there is something. A
        // scan that saw no file of a scope it could not read in full counts nothing, because "No
        // changes needed" would claim a look it did not take.
        $count = $scopeIncomplete && $total === 0 && $changed === 0 ? null : new SystemTaskCount($changed, $total, 'file', 'files', 'changed', added: $stats->getNewFiles());

        return new TaskRunSummary(
            total          : $total,
            evaluated      : $total - $stats->getUnownedFiles(),
            failed         : 0,
            skipped        : $stats->getUnownedFiles(),
            changed        : $changed,
            matched        : $count === null ? 0 : $count->added,
            closingSentence: SystemTaskOutcome::closingMessage($count, ScanOutcomeSentence::forStats($stats) ?? ''),
            scopeIncomplete: $scopeIncomplete,
            words          : $count?->wording() ?? new TaskResultWording(),
        );
    }

    /**
     * Whether a scan's failure is one a targeted scan reports as completed.
     *
     * A scan named folders inside its libraries and none of them opened. The scan indexed and
     * removed nothing, and {@see \App\Library\Health\MissingLibraryRootHealthCheck} and
     * {@see \App\Core\Health\UnreachableRootHealthCheck} own a library folder that stays
     * away, so a failed job would only add a failed-task alert about a path that has just
     * gone, such as a watched folder deleted or a share unmounted while its scan waited. A
     * scan named at a library path itself, or at every library, that opens nothing fails, as
     * {@see \App\Library\Scanner\LibraryScanner} decides.
     *
     * @param Result<mixed> $scanResult
     */
    public static function isNothingToOpen(Result $scanResult): bool
    {
        return $scanResult->isFileNotFoundFailure();
    }

    /**
     * The summary of a targeted scan that opened none of its paths. It closes completed, at
     * warning level, with the scan's sentence naming each path and why it did not open.
     */
    public static function nothingToOpen(string $sentence): TaskRunSummary
    {
        return new TaskRunSummary(
            total          : 0,
            evaluated      : 0,
            failed         : 0,
            skipped        : 0,
            changed        : 0,
            closingSentence: $sentence,
            scopeIncomplete: true,
        );
    }

    /** The summary of a run that walked no files, from what its enrichment phases did. */
    private static function fromEnrichmentOutcomes(ScanStats $stats): TaskRunSummary
    {
        $total = 0;
        $failed = 0;
        $changed = 0;
        foreach ($stats->getEnrichmentOutcomes() as $outcome) {
            $total += $outcome->refreshed + $outcome->failed + $outcome->unlisted->total();
            $failed += $outcome->failed;
            $changed += $outcome->changed ?? 0;
        }

        return new TaskRunSummary(
            total          : $total,
            evaluated      : $total,
            failed         : $failed,
            skipped        : 0,
            changed        : $changed,
            closingSentence: ScanOutcomeSentence::forStats($stats),
            scopeIncomplete: $stats->getSkippedRoots() !== [] || self::leftServerPagesUnread($stats) || self::hintsAtAPathMapping($stats),
        );
    }

    /**
     * Whether a media server left a page of the run's reads unanswered, which leaves its library
     * read in part, so the run closes completed at warning level rather than as a clean read.
     */
    private static function leftServerPagesUnread(ScanStats $stats): bool
    {
        foreach ($stats->getEnrichmentOutcomes() as $outcome) {
            if ($outcome->unreadPages > 0) {
                return true;
            }
        }

        return false;
    }

    /** Whether a media manager answered that it has none of the titles the run asked it about, or none of a library folder's. */
    private static function hintsAtAPathMapping(ScanStats $stats): bool
    {
        return array_any($stats->getEnrichmentOutcomes(), static fn(EnrichmentOutcome $outcome): bool => $outcome->unlisted->hintsAtAPathMapping());
    }

    /**
     * The counts a finished scan's step list shows under it.
     *
     * @return list<array{label: string, value: int}>
     */
    public static function metrics(ScanStats $stats): array
    {
        return [
            ['label' => 'Scanned', 'value' => $stats->getTotalScanned()],
            ['label' => 'Added', 'value' => $stats->getNewFiles()],
            ['label' => 'Renamed', 'value' => $stats->getRenamed()],
            ['label' => 'Moved', 'value' => $stats->getMoved()],
            ['label' => 'Changed', 'value' => $stats->getChanged()],
            ['label' => 'Missing', 'value' => $stats->getMissing()],
        ];
    }
}

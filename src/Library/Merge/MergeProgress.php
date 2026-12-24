<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Library\Identity\ChangedRows;

/**
 * Runs a {@see MetadataMergeService} merge with its progress line wired: announce it, count
 * the chunks as they land, then clear the line.
 *
 * The counter is the only thing distinguishing a slow merge from a hung one. A caller that
 * announces the pass and passes no `$onChunk` callback leaves the line frozen for its whole
 * duration, and on a large library one chunk is about 111 s. This class is the shape
 * that cannot be half-implemented, because saying to merge and saying where the merge is are
 * one call.
 *
 * It is not a method on MetadataMergeService, because that would move the seam every caller's
 * tests mock. Those tests stub `mergeTitles()` on a mocked service and several assert
 * `expects(never())` on it, and a reporting wrapper inside the service would leave those
 * assertions passing while testing nothing, because a mock never runs the real body. Keeping
 * the wrapper outside means production still calls `mergeTitles()` and every existing
 * expectation stays true.
 *
 * It is static because it holds nothing. It orchestrates two collaborators the caller already
 * has, and injecting it would add a constructor dependency to five services to save no state.
 *
 * It adds no query, round trip or unit of work to the merge. See
 * docs/LIBRARY_SCAN_CONTRACT.md. The notes ride the listener the caller holds and the reporter
 * downstream coalesces its writes on a time cadence, so the cost is one `sprintf` per chunk.
 */
final class MergeProgress
{
    /**
     * What a merge calls itself on the progress line.
     *
     * One owner for the wording, because the Servarr, Plex, Jellyfin, Emby and mediainfo
     * phases all announce the same pass, and five spellings of one step would read as five
     * steps to anyone watching a scan.
     */
    public const string LABEL = 'merging metadata';

    /**
     * @param list<int> $titleIds
     * @param ChangedRows|null $changes Takes every row the merge changed.
     * @param bool $judgeServers {@see MetadataMergeService::mergeTitles()}.
     * @return Result<int> number of titles whose canonical row changed
     */
    public static function mergeTitles(
        MetadataMergeService $merge,
        array                $titleIds,
        WorkProgressListener $progress,
        string               $label = self::LABEL,
        ?ChangedRows         $changes = null,
        bool                 $judgeServers = true,
    ): Result {
        // A merge that is not going to happen has nothing to say, and saying it would leave
        // a label behind for the next step to inherit.
        if ($titleIds === []) {
            return $merge->mergeTitles($titleIds);
        }

        $progress->note($label);
        $result = $merge->mergeTitles($titleIds, self::chunkNote($progress, $label), $changes, $judgeServers);
        self::clear($progress);

        return $result;
    }

    /**
     * The scan's own merge phase, whose units are the titles merged. Each chunk advances the
     * phase's count, so its row reads `2,400 / 14,000` rather than a note.
     *
     * @param list<int>|null $titleIds the titles owed, or null for the whole library
     * @param ChangedRows|null $changes Takes every row the merge changed.
     * @return Result<int> number of titles whose canonical row changed
     */
    public static function mergeAsPhase(MetadataMergeService $merge, ?array $titleIds, WorkProgressListener $progress, ?ChangedRows $changes = null): Result
    {
        $onChunk = static function (int $chunksDone, int $chunks, int $done, int $total) use ($progress): void {
            $progress->advance($done, $total);
        };
        if ($titleIds === null) {
            return $merge->mergeAll($onChunk, $changes);
        }
        $progress->advance(0, count($titleIds));

        return $merge->mergeTitles($titleIds, $onChunk, $changes);
    }

    /**
     * Merges now, or records the titles in `$deferred` for the caller's final merge.
     *
     * @param list<int> $titleIds
     * @param ChangedRows|null $changes Takes every row a merge made now changed.
     * @return Result<int> number of titles whose canonical row changed, 0 when deferred
     */
    public static function mergeTitlesOrDefer(
        MetadataMergeService $merge,
        array                $titleIds,
        WorkProgressListener $progress,
        ?DeferredMerge       $deferred,
        ?ChangedRows         $changes = null,
    ): Result {
        if ($deferred === null) {
            return self::mergeTitles($merge, $titleIds, $progress, changes: $changes);
        }

        $deferred->owe($titleIds);

        return Result::successWithInt(0, 'Merge deferred for ' . CountFormatter::withNoun(count($titleIds), 'title', 'titles') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The whole-library twin, and the one that needs a counter most, because a full merge is
     * measured in hours at library scale.
     *
     * @return Result<int> number of titles whose canonical row changed
     */
    public static function mergeAll(
        MetadataMergeService $merge,
        WorkProgressListener $progress,
        string               $label = self::LABEL,
    ): Result {
        $progress->note($label);
        $result = $merge->mergeAll(self::chunkNote($progress, $label));
        self::clear($progress);

        return $result;
    }

    /** @return callable(int, int): void */
    private static function chunkNote(WorkProgressListener $progress, string $label): callable
    {
        return static function (int $done, int $total) use ($progress, $label): void {
            $progress->note(sprintf(
                '%s: %s/%s',
                $label,
                CountFormatter::format($done),
                CountFormatter::format($total),
            ));
        };
    }

    /**
     * A note is sticky, because `ScanProgressReporter::advance()` carries the previous detail
     * forward whenever it is called without one, which is every file. An uncleared label rides
     * the rest of the phase describing work that ended minutes ago, and one such label rode
     * thousands of files, which read as a scan stuck on music.
     */
    private static function clear(WorkProgressListener $progress): void
    {
        $progress->note('');
    }
}

<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Models\Result;
use App\Core\Progress\ChangeCountListener;
use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\ChangedRows;
use App\Library\ValueObjects\ScanPhase;
use Override;

/**
 * The child half of lane progress: one NDJSON line appended per event, drained by the parent.
 * See docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel".
 *
 * A child never touches the `jobs` table. `jobs.percent` and `latest_log_line` are
 * last-writer-wins with no version column, so a second emitter makes the bar jump, and a
 * child writing a terminal status would pre-empt `markFinished()`'s first-terminal-write-wins
 * guard and strand `finished_at`, which once produced 37-hour job durations. The parent is
 * the sole emitter and this class is how a child gets heard.
 *
 * It appends with a fresh handle per write, because the parent tails the same file by byte
 * offset and a long-lived handle in the child would buffer events on the wrong side of the
 * boundary. The volume is one line per title batch rather than per title, so the open and
 * close cost does not show next to an HTTP round trip.
 *
 * Implementing {@see WorkProgressListener} means the sync services drive it as they drive the
 * in-process reporter, so the lane runner hands one of these to `syncChangedTitles()`
 * and the service needs no change.
 */
final class LaneProgressWriter implements WorkProgressListener, ChangeCountListener
{
    private readonly ScanPhase $phase;

    /** Last emitted counts, so an unchanged advance() does not cost a write. */
    private int $lastDone = -1;
    private int $lastTotal = -1;
    private string $lastNote = '';

    /** The changed count last sent, so a chunk that changed nothing new costs no write. */
    private int $lastChanged = -1;

    /** Last emitted within-unit fraction. -1.0 means none sent yet and is never a real value. */
    private float $lastFraction = -1.0;

    /** What {@see countFrom()} set: the count added to each advance, and the total reported, 0 for none. */
    private int $countBase = 0;

    private int $countTotal = 0;

    public function __construct(
        private readonly string $progressFile,
        ScanPhase $phase,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->phase = $phase;
    }

    public function phase(): ScanPhase
    {
        return $this->phase;
    }

    /**
     * Reports each later advance as `$base` plus its own count, of `$total`, so a provider lane's
     * rounds read as one pass over its titles. A total of 0 reports advances as they come.
     */
    public function countFrom(int $base, int $total): void
    {
        $this->countBase = max(0, $base);
        $this->countTotal = max(0, $total);
    }

    #[Override]
    public function advance(int $done, int $total, string $detail = ''): void
    {
        if ($this->countTotal > 0) {
            $done = min($this->countTotal, $this->countBase + $done);
            $total = $this->countTotal;
        }
        $note = $detail !== '' ? $detail : $this->lastNote;
        if ($done === $this->lastDone && $total === $this->lastTotal && $note === $this->lastNote) {
            return;
        }
        $this->lastDone = $done;
        $this->lastTotal = $total;
        $this->lastNote = $note;

        $this->write(['type' => 'advance', 'done' => $done, 'total' => $total, 'note' => $note])->log($this->resultHandler, __METHOD__);
    }

    /**
     * Tells the parent how many of the titles the pass checked so far it found changed, with the
     * checked count mapped as {@see advance()} maps its count, so the scan's bar prices the merge
     * by them. See {@see \App\Library\Scanner\Progress\MetadataProviderStep::countChanges()}.
     */
    #[Override]
    public function countChanged(int $changed, int $checked): void
    {
        if ($this->countTotal > 0) {
            $checked = min($this->countTotal, $this->countBase + $checked);
        }
        if ($changed === $this->lastChanged) {
            return;
        }
        $this->lastChanged = $changed;
        $this->write(['type' => 'changed', 'done' => max(0, $changed), 'total' => max(0, $checked)])->log($this->resultHandler, __METHOD__);
    }

    #[Override]
    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        // The fraction joins the dedupe key, because a lane crossing one huge library sends
        // the same description with a moving fraction, and dropping those as duplicates would
        // leave the parent's bar frozen. The count is in the description already.
        if ($detail === $this->lastNote && $unitFraction === $this->lastFraction) {
            return;
        }
        $this->lastNote = $detail;
        $this->lastFraction = $unitFraction;
        $event = ['type' => 'note', 'note' => $detail, 'fraction' => $unitFraction];
        if ($count !== null) {
            $event['count'] = $count->toArray();
        }
        $this->write($event)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Tells the parent that a wave 2 lane starts its next pass, which the lane's row then shows
     * by name and counts on its own, as a pass the scanning process makes does. See
     * {@see \App\Library\Scanner\ScanProgressReporter::openLanePass()}.
     */
    public function beginPass(string $name, int $passesLeft, bool $walksHeldWork): void
    {
        $this->lastDone = -1;
        $this->lastTotal = -1;
        $this->lastNote = '';
        $this->lastFraction = -1.0;
        $this->write(['type' => 'pass', 'note' => $name, 'done' => max(1, $passesLeft), 'total' => $walksHeldWork ? 1 : 0])->log($this->resultHandler, __METHOD__);
    }

    /** Marks the current phase finished so the parent may credit its whole slice. */
    public function endPhase(string $note = ''): void
    {
        $this->write(['type' => 'end', 'note' => $note])->log($this->resultHandler, __METHOD__);
    }

    /**
     * Tells the parent that a metadata provider's lane ends its process to wait for the media
     * managers and media servers, having saved its state, and how far it read its inbox. The
     * parent starts it again when it has something to tell it, or when the inbox holds bytes past
     * `$inboxPosition`, which it posted after the lane last read. It takes the place of the
     * summary, which only the lane's last process writes. It answers whether the line was
     * written, because a lane whose line is lost must not end: the parent reads an exit without
     * it as a lane that completed.
     */
    public function ended(int $inboxPosition): bool
    {
        if ($this->progressFile === '') {
            return false;
        }

        return $this->write(['type' => 'ended', 'inbox' => max(0, $inboxPosition)])->log($this->resultHandler, __METHOD__)->isSuccess();
    }

    /**
     * The lane's closing summary. The parent folds these counts into the scan's own log line,
     * which is the only place a reader sees what the children did. It merges the titles the
     * lane wrote in its one final merge, and then announces the rows the lane changed to the
     * browser, which reads canonical values only the merge writes.
     *
     * A media server's lane also sends what its pass read of each connection, which the parent's
     * settle needs, see {@see LaneServerReads}.
     *
     * A wave 2 lane also sends what each of its passes wrote, see {@see WaveTwoPassResult}, and
     * every lane sends which connections it could not read, which it left out, which answered it
     * with an error, and which answered it well, from which the scan's closing line names some, see
     * {@see \App\Connections\Registry\ConnectionRunWatch::toArray()}.
     *
     * @param array<string, int> $counts
     * @param list<int> $mergeTitleIds
     * @param list<WaveTwoPassResult> $waveTwo
     * @param array<string, mixed> $notRead
     * @param list<int> $fullSyncs The connections a media manager's lane read in a full sync but for
     *        the albums it held back, from which wave 2 knows that it completes one, see
     *        {@see \App\MediaManager\HeldBackAlbums}.
     */
    public function summary(
        array            $counts,
        bool             $ok,
        string           $message = '',
        array            $mergeTitleIds = [],
        ?ChangedRows     $changedRows = null,
        ?LaneServerReads $serverReads = null,
        array            $waveTwo = [],
        array            $notRead = [],
        array            $fullSyncs = [],
    ): void {
        $summary = [
            'type' => 'summary',
            'counts' => $counts,
            'ok' => $ok,
            'note' => $message,
            'merge' => $mergeTitleIds,
            'changed' => ($changedRows ?? new ChangedRows())->toArray(),
            'servers' => ($serverReads ?? new LaneServerReads())->toArray(),
        ];
        // What the lane found of its connections, from which the scan's closing line names some.
        $notRead = array_filter($notRead, static fn(mixed $found): bool => $found !== []);
        if ($notRead !== []) {
            $summary['notRead'] = $notRead;
        }
        if ($fullSyncs !== []) {
            $summary['fullSyncs'] = $fullSyncs;
        }
        // Only a wave 2 lane makes passes of its own to report.
        if ($waveTwo !== []) {
            $summary['waveTwo'] = array_map(static fn(WaveTwoPassResult $result): array => $result->toSaved(), $waveTwo);
        }
        $this->write($summary)->log($this->resultHandler, __METHOD__);
    }

    /** @param array<string, mixed> $event
     * @return Result<null>
     */
    private function write(array $event): Result
    {
        if ($this->progressFile === '') {
            return Result::success();
        }

        $event['phase'] = $this->phase->value;
        // Checked rather than thrown and caught, because one lost progress line is not worth
        // failing a sync over.
        // A note may name a file, whose name on Linux is bytes.
        $line = Json::encodeDisplayValue($event);
        if ($line === null) {
            return Result::invalidJsonFailure('Could not encode lane progress for storage.');
        }

        // LOCK_EX so a line is never interleaved with another writer's. Two lanes write to
        // different files, and the parent's line-oriented drain cannot recover from a torn
        // line, so the guarantee is bought here.
        if (@file_put_contents($this->progressFile, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            return Result::fileSystemFailure('Could not write lane progress.');
        }
        return Result::success();
    }
}

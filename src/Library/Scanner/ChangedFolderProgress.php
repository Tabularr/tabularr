<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\MonotonicClock;
use App\Library\Contracts\ScanProgressListener;
use App\Library\Scanner\Progress\ScanInterlude;
use App\Library\ValueObjects\ScanPhase;
use Override;

/**
 * Shows on a scan's Changed Folders row how far the walk of the folders that changed during the
 * scan has got, and then its read of their NFO files.
 *
 * The walk is a reconcile of its own, which reports to a reporter of its own, {@see walk()}, so
 * its counts never touch the scan's Files row. This object listens to that reporter and moves the
 * row's count with it, and the NFO read reports to this object directly. It also times the two
 * steps, which the absorber's log line names. A large library's first scan walked those folders for a
 * long stretch while the monitor showed nothing moving. See {@see ScanChangeAbsorber}.
 */
final class ChangedFolderProgress implements ScanProgressListener, WorkProgressListener
{
    private const string READING_NFO = 'reading NFO files in the folders that changed';

    /** The key and the label of the row a full scan shows while it walks the folders that changed during it. */
    public const string KEY = 'changed_folders';

    private const string LABEL = 'Changed Folders';

    private ?ScanProgressReporter $walk = null;

    private float $stepStartedAt = 0.0;

    private float $walkSeconds = 0.0;

    private float $nfoSeconds = 0.0;

    private bool $readsNfo = false;

    public function __construct(
        private readonly ScanProgressReporter $scan,
        private readonly MonotonicClock       $clock,
    ) {}

    /**
     * The Changed Folders row with `$note`, which says what the walk does in whole words. The
     * walk runs inside media info's step, at its end, so it owns no part of the bar, and it is
     * shown only once it begins, because whether any folder changed is known only then. See
     * docs/LIBRARY_SCAN_CONTRACT.md "A full scan takes in the folders that changed while it ran".
     */
    public static function row(string $note): ScanInterlude
    {
        return new ScanInterlude(
            self::KEY,
            self::LABEL,
            'waiting for the folders that changed during the scan',
            'look through the folders that changed during the scan',
            'looked through the folders that changed during the scan',
            $note,
        );
    }

    /** Takes the reporter the walk reports to, which reports back to this object. */
    public function follow(ScanProgressReporter $walk): void
    {
        $this->walk = $walk;
    }

    /** Shows the row with `$note`, which says in whole words what the walk does. */
    public function begin(string $note): void
    {
        $this->stepStartedAt = $this->clock->now();
        // Media info and the lanes waiting for it wait while the walk runs, because a lane cannot
        // start its next pass and media info cannot read the files the walk queues before it ends.
        $this->scan->beginInterlude(self::row($note));
    }

    /**
     * The reporter the walk reports to, in its files step. {@see ScanProgressReporterFactory::changedFolders()}
     * builds this object with it.
     */
    public function walk(): ScanProgressReporter
    {
        $walk = $this->walk;
        \assert($walk !== null);
        $walk->beginPhase(ScanPhase::reconcile());

        return $walk;
    }

    /** The walk has ended, and the NFO files of the folders it walked are read now. */
    public function readingNfo(): void
    {
        $now = $this->clock->now();
        $this->walkSeconds = max(0.0, $now - $this->stepStartedAt);
        $this->stepStartedAt = $now;
        $this->readsNfo = true;
        $this->scan->advanceInterlude(0, 0, self::READING_NFO);
    }

    /** Ends the row with its totals in `$figure`, or with `$note` where it has none. */
    public function end(string $figure, string $note = ''): void
    {
        $spent = max(0.0, $this->clock->now() - $this->stepStartedAt);
        if ($this->readsNfo) {
            $this->nfoSeconds = $spent;
        } else {
            $this->walkSeconds = $spent;
        }
        $this->scan->endInterlude($figure, $note);
    }

    /** How long the walk took, from the row's start to the start of the NFO read. */
    public function walkSeconds(): float
    {
        return $this->walkSeconds;
    }

    /** How long the NFO read took, and the rest of the step after it. */
    public function nfoSeconds(): float
    {
        return $this->nfoSeconds;
    }

    /** The walk reported, so the row takes the walk's count of the files it compared. */
    #[Override]
    public function onScanProgress(ScanPhase $phase, int $percent, string $message, ?ProgressCount $checked = null): void
    {
        if ($this->walk === null) {
            return;
        }
        [$done, $total] = $this->walk->currentCounts();
        $this->scan->advanceInterlude($done, $total);
    }

    /** The NFO read counts the files it has read. */
    #[Override]
    public function advance(int $done, int $total, string $detail = ''): void
    {
        $this->scan->advanceInterlude($done, $total, self::READING_NFO, 'NFO files');
    }

    /** The NFO read says nothing beside its count, so a note changes nothing on the row. */
    #[Override]
    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void {}
}

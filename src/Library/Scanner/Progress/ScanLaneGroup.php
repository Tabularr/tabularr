<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Config\SettingsRegistry;
use App\Core\Progress\ProgressCount;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Library\ValueObjects\ScanPhase;

/**
 * The steps of a scan that run at the same time, as lanes of one group: what each lane has done
 * of its pass, the passes wave 2 makes over a lane after wave 1, the lanes that wait, and what
 * the group says once its lanes have closed.
 *
 * A lane is a step and knows its own work. The group knows no step by name: the lane that opens
 * it is its own lane, which wave 1 lasts as long as, and every other lane may be held short of
 * its end for wave 2 to finish. {@see groupTime()} sums the group's predicted and earned seconds,
 * wave 1 as long as its slowest lane and each held lane's wave-2 passes after it.
 *
 * @phpstan-type LaneState array{done: int, total: int, note: string, fraction: float, ceiling: float, closed: bool, within: float, pass: string, base: float, span: float, firstSpan: float, firstDone: bool, heldSeconds: float, heldSince: float|null, heldUntil: float|null, passName: string, passNumber: int, passWorked: bool, workedPasses: list<string>, passCounts: array<int, array{int, int}>, passNames: array<int, string>, walk: ProgressCount|null}
 * @phpstan-type LanePass array{phase: ScanPhase, startedAt: float, worked: bool, label: string, share: float, kept: array{int, int}|null}
 */
final class ScanLaneGroup
{
    /** The part of a lane's fraction its first pass owns while the reads an earlier scan left wait for wave 2. */
    private const float FILL_FIRST_PASS_SHARE = 0.5;

    /**
     * What a pass that names the libraries it reads, rather than what it counts, counted, as each
     * pass name a held first pass takes reads in a finished lane's sentence.
     */
    private const array COUNTED_IN = [
        'all but the unfinished libraries' => 'titles in every library but the unfinished ones',
        'all but the held albums' => 'titles in every library but the held albums',
        'all but music' => 'titles in every library but music',
    ];

    /**
     * Per-lane state, keyed by phase value.
     *
     * `fraction` never decreases, because a lane that revises its total upward mid-run, as the
     * Servarr lane does while it learns its title count in stages, would otherwise shrink its own
     * contribution and rewind the bar. `ceiling` is the share of the lane the current pass owns,
     * 1.0 unless {@see holdLaneAt()} says otherwise, and `closed` is presentational, so a lane can
     * be handed to a later pass without the bar rewinding. `within` is how far into the current
     * unit the lane has got, because a media server's lane crosses one library for tens of
     * minutes and its `done` does not move while it does.
     *
     * `pass` names the pass a lane with several is in, as in `pass 2 of 3: music`, and leads its
     * note. `base` and `span` are the slice of the fraction the current pass owns, so a pass counts
     * its own work from 0. `firstSpan` is the slice the wave-1 pass owns, below 1.0 only on a held
     * lane, and `firstDone` says that pass ended. `heldSeconds` is the time the lane's wave-2
     * passes are expected to take, and `heldSince` and `heldUntil` give their pace.
     *
     * `passName`, `passNumber` and `passWorked` describe the pass in progress, `workedPasses` names
     * the passes that did any work, `passCounts` holds what each pass counted, and `passNames` the
     * name each finished pass had, so a finished row with several counting passes names each with
     * its own count.
     *
     * @var array<string, LaneState>
     */
    private array $lanes = [];

    /**
     * The held lanes whose first pass has ended and whose next pass has not started, keyed by
     * phase value. Such a row waits for the group's own lane, then for its turn in wave 2.
     *
     * @var array<string, true>
     */
    private array $waitingLanes = [];

    /**
     * The open wave-2 pass of each lane, keyed by phase value. A pass counts its own work, never
     * adding to an earlier pass's, and takes a lane over only once it reports work, so one with
     * nothing to do leaves the lane's row as it was. `worked` records that it did, and only then
     * is the time from `startedAt` added to the lane's. `label` and `share` are what the pass
     * takes over the lane with: its name and the part of the lane's unearned fraction it owns.
     * `kept` is the count the pass took over, which the row shows again when the pass ends
     * without counting anything.
     *
     * @var array<string, LanePass>
     */
    private array $lanePasses = [];

    /**
     * Which lane the parent process is working, which `advance()` and `note()` route to, so the
     * {@see \App\Core\Progress\WorkProgressListener} contract stays the same inside a group. A
     * child never calls the reporter, because it reports over IPC and the coordinator forwards it
     * through {@see advanceLane()}.
     */
    private ?ScanPhase $parentLane;

    /** The lane the group opened with, media info on a scan, which the waiting lanes wait for first. */
    private readonly ScanPhase $ownLane;

    /** How many of wave 2's held lanes run at once. See {@see waveTwoRunsAtOnce()}. */
    private int $waveTwoAtOnce = 1;

    /**
     * What the group is doing after every lane has closed, or '' when nothing is. A group is not
     * over when its last lane ends, because the final merge still has to run, and on a full scan
     * that is a whole-library merge measured in hours. The line froze on five finished lanes for
     * the whole merge, which was reported from production as a hung scan. It belongs to no lane,
     * because re-opening a finished lane to host it would rewind that lane's count and misname
     * the step that is running.
     */
    private string $tail = '';

    /** Whether the tail is the wait for the lanes still working once the own lane ended. */
    private bool $tailWaitsForLanes = false;

    /** The scan the group belongs to, which {@see open()} joins it to. */
    private ?ScanStepHost $host = null;

    /** When every lane finished its first pass, or null while one has not. */
    private ?float $waveOneEndedAt = null;

    /**
     * @param non-empty-list<ScanPhase> $members The group's steps in plan order.
     * @param float $startedAt When the group began, which wave 1's time is measured from.
     */
    public function __construct(
        public readonly array $members,
        ScanPhase             $parentLane,
        public readonly float $startedAt,
    ) {
        foreach ($members as $member) {
            $this->lanes[$member->value] = self::newLane();
        }
        $this->parentLane = in_array($parentLane, $members, true) ? $parentLane : $members[0];
        $this->ownLane = $this->parentLane;
    }

    /**
     * Joins the group to its scan and holds short of its end each lane that owes the reads an
     * earlier scan left, see {@see ScanStep::owe()}.
     */
    public function open(ScanStepHost $host): void
    {
        $this->host = $host;
        foreach ($this->members as $member) {
            if ($host->step($member)->fillSeconds() > 0.0) {
                $this->holdLaneForFill($member);
            }
        }
    }

    private function host(): ScanStepHost
    {
        $host = $this->host;
        \assert($host !== null);

        return $host;
    }

    /** @return LaneState */
    private static function newLane(): array
    {
        return [
            'done'     => 0,
            'total'    => 0,
            'note'     => '',
            'fraction' => 0.0,
            'ceiling'  => 1.0,
            'closed'   => false,
            'within'   => 0.0,
            'pass'     => '',
            'base'     => 0.0,
            'span'     => 1.0,
            'firstSpan' => 1.0,
            'firstDone' => false,
            'heldSeconds' => 0.0,
            'heldSince' => null,
            'heldUntil' => null,
            'passName' => '',
            'passNumber' => 1,
            'passWorked' => false,
            'workedPasses' => [],
            'passCounts' => [],
            'passNames' => [],
            'walk' => null,
        ];
    }

    public function has(ScanPhase $phase): bool
    {
        return isset($this->lanes[$phase->value]);
    }

    public function parentLane(): ?ScanPhase
    {
        return $this->parentLane;
    }

    public function ownLane(): ScanPhase
    {
        return $this->ownLane;
    }

    public function first(): ScanPhase
    {
        return $this->members[0];
    }

    public function last(): ScanPhase
    {
        return $this->members[count($this->members) - 1];
    }

    /** Whether the parent's own lane is open, so its notes belong to it rather than to the group's tail. */
    public function parentLaneIsOpen(): bool
    {
        return $this->parentLane !== null && !$this->lanes[$this->parentLane->value]['closed'];
    }

    /** Whether a wave-2 pass is open over any lane. */
    public function hasOpenPasses(): bool
    {
        return $this->lanePasses !== [];
    }

    public function isClosed(ScanPhase $phase): bool
    {
        return $this->lanes[$phase->value]['closed'] ?? false;
    }

    /** Whether `$phase` runs as a lane that has not finished its first pass. */
    public function inFirstPass(ScanPhase $phase): bool
    {
        return isset($this->lanes[$phase->value]) && !$this->lanes[$phase->value]['firstDone'];
    }

    /**
     * Caps how much of a lane the current pass may be credited for, because whatever the lane's
     * scope did not cover is walked afterwards by wave 2 in this process. Without this cap a lane
     * that exited having done nothing is credited its whole slice. On a large music library where
     * wave 1 got 0 title paths and wave 2 all 261, all five lanes read done at 99% for 89 of the
     * scan's 90 minutes.
     *
     * `$ceiling` is the share of the lane's work this pass owns, measured from both passes' title
     * counts when the group opens. {@see setParentLane()} releases it when the owning pass takes
     * over. The row names this pass as the first and says what the lane leaves for later, see
     * {@see ScanStep::heldPassName()}. `$heldAlbums` sizes the lane's share of the bar, each at
     * its type's time, on top of the reads an earlier scan left.
     */
    public function holdLaneAt(ScanPhase $phase, float $ceiling, int $heldAlbums = 0): void
    {
        if (!isset($this->lanes[$phase->value])) {
            return;
        }
        $step = $this->host()->step($phase);
        $ceiling = min(1.0, max(0.0, $ceiling));
        $name = $step->heldPassName();
        $lane = $this->lanes[$phase->value];
        $lane['ceiling'] = $ceiling;
        $lane['span'] = $ceiling;
        $lane['firstSpan'] = $ceiling;
        $lane['heldSeconds'] = max(0, $heldAlbums) * $step->heldAlbumMicroseconds() / 1_000_000
            + $step->fillSeconds();
        $lane['passName'] = $name;
        $lane['pass'] = 'pass 1: ' . $name;
        $this->lanes[$phase->value] = $lane;
    }

    /**
     * Holds a lane's first pass short of its end, because its wave-2 pass reads what an earlier
     * scan left unsettled, and gives that pass its time. The split of the lane's fraction is a
     * boundary between the passes and carries no weight, because a scan spent by time weighs the
     * passes by their seconds.
     */
    private function holdLaneForFill(ScanPhase $phase): void
    {
        $name = 'all but the unfinished libraries';
        $lane = $this->lanes[$phase->value];
        $lane['ceiling'] = self::FILL_FIRST_PASS_SHARE;
        $lane['span'] = self::FILL_FIRST_PASS_SHARE;
        $lane['firstSpan'] = self::FILL_FIRST_PASS_SHARE;
        $lane['heldSeconds'] = $this->host()->step($phase)->fillSeconds();
        $lane['passName'] = $name;
        $lane['pass'] = 'pass 1: ' . $name;
        $this->lanes[$phase->value] = $lane;
    }

    /**
     * Points `advance()` and `note()` at a different lane for one wave-2 pass, still inside the
     * one open group. See {@see openLanePass()}.
     */
    public function setParentLane(ScanPhase $phase, string $name = '', int $passesLeft = 1, bool $walksHeldWork = false): void
    {
        if (!isset($this->lanes[$phase->value])) {
            return;
        }
        if ($this->parentLane !== null && $this->parentLane !== $phase) {
            $this->endLanePass($this->parentLane);
        }
        $this->openLanePass($phase, $name, $passesLeft, $walksHeldWork);
        $this->parentLane = $phase;
    }

    /**
     * Opens a wave-2 pass over a lane. `$name` names the pass, and the row reads it numbered, as
     * in `pass 2 of 3: music`. `$passesLeft` counts this pass and the ones after it, so the pass
     * owns an even part of the lane's unearned fraction and counts its own work from 0.
     * `$walksHeldWork` marks the pass that walks what wave 1 held back, which owns all of the
     * unearned fraction, or the held albums' part of it when the lane also reads what an earlier
     * scan left. It releases whatever share {@see holdLaneAt()} held back, and the lane re-opens
     * only when the pass reports work, so a pass with nothing to do leaves a finished lane as it
     * was. A pass the lane had open ends first.
     */
    public function openLanePass(ScanPhase $phase, string $name = '', int $passesLeft = 1, bool $walksHeldWork = false): void
    {
        if (!isset($this->lanes[$phase->value])) {
            return;
        }

        $this->endLanePass($phase);
        $lane = self::withPassNameFinished($this->lanes[$phase->value]);
        $passesLeft = max(1, $passesLeft);
        $number = $lane['passNumber'] + 1;
        $label = $name === '' ? '' : sprintf('pass %d of %d: %s', $number, $number + $passesLeft - 1, $name);
        $now = $this->host()->now();
        $lane['passNumber'] = $number;
        $lane['passName'] = $name;
        $lane['ceiling'] = 1.0;
        $lane['heldSince'] ??= $now;
        if (isset($this->waitingLanes[$phase->value])) {
            unset($this->waitingLanes[$phase->value]);
            $lane['note'] = '';
        }
        $this->lanes[$phase->value] = $lane;
        $this->lanePasses[$phase->value] = [
            'phase'      => $phase,
            'startedAt'  => $now,
            'worked'     => false,
            'label'      => $label,
            'share'      => $walksHeldWork ? $this->heldAlbumShare($phase, $lane) : 1.0 / $passesLeft,
            'kept'       => null,
        ];
        // A named lane is running again, so the group is no longer in its tail.
        $this->tail = '';
        $this->tailWaitsForLanes = false;
    }

    /**
     * The part of a held lane's wave-2 seconds its held albums take, which is all of it unless
     * the lane also reads what an earlier scan left.
     *
     * @param LaneState $lane
     */
    private function heldAlbumShare(ScanPhase $phase, array $lane): float
    {
        $fill = $this->host()->step($phase)->fillSeconds();
        if ($fill <= 0.0 || $lane['heldSeconds'] <= 0.0) {
            return 1.0;
        }

        return max(0.0, $lane['heldSeconds'] - $fill) / $lane['heldSeconds'];
    }

    /** Whether `$phase` has a wave-2 pass open. */
    public function hasOpenPass(ScanPhase $phase): bool
    {
        return isset($this->lanePasses[$phase->value]);
    }

    /**
     * Progress from a wave-2 pass, counted on its own once the pass takes its lane over. Returns
     * whether the lane changed.
     */
    public function advanceLanePass(ScanPhase $phase, int $done, int $total, string $detail): bool
    {
        if ($done <= 0 && $total <= 0) {
            return false;
        }
        $this->claimLaneForPass($phase);

        return $this->advanceLane($phase, $done, $total, $detail);
    }

    /**
     * Hands the lane to the open wave-2 pass the first time that pass reports work: its own counts
     * from 0, its label on the row, and its slice of what the lane has not yet earned.
     */
    public function claimLaneForPass(ScanPhase $phase): void
    {
        $pass = $this->lanePasses[$phase->value] ?? null;
        if ($pass === null || $pass['worked']) {
            return;
        }
        $lane = $this->lanes[$phase->value];
        $lane['passWorked'] = true;
        $pass['worked'] = true;
        $pass['kept'] = $lane['total'] > 0 ? [$lane['done'], $lane['total']] : null;
        $this->lanePasses[$phase->value] = $pass;

        $lane['closed'] = false;
        $lane['heldUntil'] = null;
        $lane['done'] = 0;
        $lane['total'] = 0;
        $lane['within'] = 0.0;
        $lane['note'] = '';
        $lane['walk'] = null;
        $lane['pass'] = $pass['label'];
        $lane['base'] = $lane['fraction'];
        $lane['span'] = (1.0 - $lane['fraction']) * $pass['share'];
        $this->lanes[$phase->value] = $lane;
    }

    /**
     * Progress for one lane. It is the forwarding point for a child process's IPC events and for
     * the parent's own lane. Returns whether its count or note changed, for the row's liveness.
     */
    public function advanceLane(ScanPhase $phase, int $done, int $total, string $note = ''): bool
    {
        if (!isset($this->lanes[$phase->value])) {
            return false;
        }

        $step = $this->host()->step($phase);
        $lane = $this->lanes[$phase->value];
        [$note, $lane['walk']] = $step->walkOfAdvance($done, $total, $note, $lane['walk']);
        $newNote = $note !== '' ? $note : $lane['note'];
        $changed = $done !== $lane['done'] || $newNote !== $lane['note'];

        if ($done !== $lane['done']) {
            $lane['within'] = 0.0;
        }
        $lane['done'] = max(0, $done);
        if ($total > 0) {
            $lane['total'] = $total;
        }
        $lane['note'] = $newNote;
        $lane['passWorked'] = $lane['passWorked'] || $done > 0 || $total > 0 || $note !== '';
        if ($lane['total'] > 0) {
            $lane['passCounts'][$lane['passNumber']] = [$lane['done'], $lane['total']];
        }
        $this->lanes[$phase->value] = self::recomputeLaneFraction($lane);
        $step->onLaneCount($total);

        return $changed;
    }

    /**
     * Replaces one lane's description without completing any of its units. `$unitFraction` moves
     * the bar within the lane's current unit, which is the only thing that moves while a lane
     * spends half an hour inside one library.
     */
    public function noteLane(ScanPhase $phase, string $note, float $unitFraction = 0.0, ?ProgressCount $count = null): bool
    {
        if (!isset($this->lanes[$phase->value])) {
            return false;
        }
        // A note from an open wave-2 pass is that pass at work.
        if ($note !== '') {
            $this->claimLaneForPass($phase);
        }
        $lane = $this->lanes[$phase->value];
        $lane['note'] = $note;
        $lane['walk'] = $count;
        $lane['passWorked'] = $lane['passWorked'] || $note !== '';
        $lane['within'] = max($lane['within'], min(1.0, max(0.0, $unitFraction)));
        $this->lanes[$phase->value] = self::recomputeLaneFraction($lane);

        return true;
    }

    /**
     * One lane's earned share, from its counts and its within-unit estimate, placed in the slice
     * the current pass owns. It never shrinks.
     *
     * @param LaneState $lane
     * @return LaneState
     */
    private static function recomputeLaneFraction(array $lane): array
    {
        if ($lane['total'] > 0) {
            $lane['fraction'] = max(
                $lane['fraction'],
                $lane['base'] + min(1.0, ($lane['done'] + $lane['within']) / $lane['total']) * $lane['span'],
            );
        }

        return $lane;
    }

    /**
     * A pass over a lane finished, and its share is credited in full, a pass that counted nothing
     * included, as an unchanged media server answering from its watermark does. A lane held back
     * by {@see holdLaneAt()} is credited only up to its ceiling and keeps reporting, because the
     * pass that owns the rest has not run yet. Returns whether this ended the lane's own run, which
     * the caller records the time of.
     */
    public function endLane(ScanPhase $phase, string $note = ''): bool
    {
        $inPass = isset($this->lanePasses[$phase->value]);
        if ($inPass) {
            $this->endLanePass($phase);
        }
        if (!isset($this->lanes[$phase->value])) {
            return false;
        }
        $lane = self::withPassNameFinished($this->lanes[$phase->value]);
        // A held lane that ends again with no wave-2 pass open has nothing left to read.
        if (!$inPass && $lane['firstDone']) {
            $lane['ceiling'] = 1.0;
        }
        $ceiling = $lane['ceiling'];
        $lane['fraction'] = max($lane['fraction'], $ceiling);
        $lane['closed'] = $ceiling >= 1.0;
        $lane['firstDone'] = true;
        $lane['walk'] = null;
        if ($lane['closed'] && $lane['heldSince'] !== null) {
            $lane['heldUntil'] = $this->host()->now();
        }
        // A finished row names only the passes that did any work.
        if ($lane['closed']) {
            $lane['pass'] = self::finishedPassLabel($lane['workedPasses']);
        }
        $this->lanes[$phase->value] = $lane;
        if ($note !== '') {
            $this->lanes[$phase->value]['note'] = $note;
        }
        // A held lane's first pass is over, and the rest waits for wave 2.
        if ($ceiling < 1.0) {
            $this->lanes[$phase->value]['note'] = $this->waitingNote();
            $this->waitingLanes[$phase->value] = true;
        }
        if ($phase === $this->ownLane) {
            $this->refreshWaitingNotes();
        }
        // The parent's own pass is over, so what it does next is the group's tail.
        if ($this->parentLane === $phase) {
            $this->parentLane = null;
        }
        $this->noteWaveOneEnd();

        return true;
    }

    /** Ends the lane's open wave-2 pass, adding its time to its step's when it did any work. */
    private function endLanePass(ScanPhase $phase): void
    {
        $pass = $this->lanePasses[$phase->value] ?? null;
        unset($this->lanePasses[$phase->value]);
        if ($pass === null || !$pass['worked']) {
            return;
        }
        $key = $pass['phase']->value;
        $step = $this->host()->step($pass['phase']);
        $step->elapsed = ($step->elapsed ?? 0.0) + $this->passSeconds($pass);
        // A pass that only noted its work leaves the row the count it took over.
        if ($pass['kept'] !== null && isset($this->lanes[$key]) && $this->lanes[$key]['total'] === 0) {
            [$this->lanes[$key]['done'], $this->lanes[$key]['total']] = $pass['kept'];
        }
    }

    /** The seconds the open wave-2 pass over `$phase` has run, when it has done any work, or 0. */
    public function workedPassSeconds(ScanPhase $phase): float
    {
        $pass = $this->lanePasses[$phase->value] ?? null;

        return $pass !== null && $pass['worked'] ? $this->passSeconds($pass) : 0.0;
    }

    /** @param LanePass $pass */
    private function passSeconds(array $pass): float
    {
        return max(0.0, $this->host()->now() - $pass['startedAt']);
    }

    /** Records when the last lane finished its first pass, which ends wave 1's time. */
    private function noteWaveOneEnd(): void
    {
        if ($this->waveOneEndedAt !== null) {
            return;
        }
        foreach ($this->lanes as $lane) {
            if (!$lane['firstDone']) {
                return;
            }
        }
        $this->waveOneEndedAt = $this->host()->now();
    }

    /**
     * @param LaneState $lane
     * @return LaneState
     */
    private static function withPassNameFinished(array $lane): array
    {
        if ($lane['passWorked']) {
            $lane['workedPasses'][] = $lane['passName'];
        }
        $lane['passNames'][$lane['passNumber']] = $lane['passName'];
        $lane['passWorked'] = false;

        return $lane;
    }

    /**
     * A finished lane's pass label, numbered over the passes that did work: the name alone for
     * one, `pass 2 of 2: music` for two, and '' when the only one had no name.
     *
     * @param list<string> $workedPasses
     */
    private static function finishedPassLabel(array $workedPasses): string
    {
        $count = count($workedPasses);
        $last = $workedPasses[$count - 1] ?? '';
        if ($count < 2 || $last === '') {
            return $last;
        }

        return sprintf('pass %d of %d: %s', $count, $count, $last);
    }

    /** What a waiting lane waits for: a running interlude, the own lane while it runs, then its turn in wave 2. */
    private function waitingNote(): string
    {
        $interlude = $this->host()->runningInterlude();
        if ($interlude !== null) {
            return $interlude->waitNote;
        }

        return !$this->lanes[$this->ownLane->value]['closed']
            ? 'waiting for ' . $this->host()->step($this->ownLane)->waitName()
            : 'waiting for its turn';
    }

    /** Gives every waiting lane the note of what it waits for now. */
    public function refreshWaitingNotes(): void
    {
        foreach (array_keys($this->waitingLanes) as $waiting) {
            if (isset($this->lanes[$waiting])) {
                $this->lanes[$waiting]['note'] = $this->waitingNote();
            }
        }
    }

    /**
     * What a lane whose first pass is over says it waits for, as its row's sentence, or '' for a
     * lane that is working.
     */
    public function waitSentence(ScanPhase $phase): string
    {
        if (!isset($this->waitingLanes[$phase->value])) {
            return '';
        }
        $label = $phase->laneLabel();
        $interlude = $this->host()->runningInterlude();
        if ($interlude !== null) {
            return $label . ' reads the rest of its titles once Tabularr has ' . $interlude->taskDone . '.';
        }

        return !$this->lanes[$this->ownLane->value]['closed']
            ? $label . ' reads the rest of its titles once ' . $this->ownLane->laneLabel() . ' has read the new files.'
            : $label . ' reads the rest of its titles when the steps ahead of it are done.';
    }

    /** Says that the own lane has ended and the scan waits for the lanes still working. */
    public function waitForLanes(): void
    {
        $this->tail = '';
        $this->tailWaitsForLanes = true;
    }

    /** Sets what the group does once its lanes have closed, as the final merge. */
    public function setTail(string $tail): void
    {
        $this->tail = $tail;
        $this->tailWaitsForLanes = false;
    }

    /** The group's tail as the line shows it, with the lanes a wait for them names as they are now. */
    public function tailText(): string
    {
        if (!$this->tailWaitsForLanes) {
            return $this->tail;
        }
        $working = [];
        foreach ($this->members as $phase) {
            if (isset($this->lanes[$phase->value]) && !$this->lanes[$phase->value]['closed']) {
                $working[] = $phase->laneLabel();
            }
        }

        return $working === [] ? '' : 'waiting for ' . ListWords::joined($working);
    }

    /** Tells the group how many of wave 2's held lanes run at once. */
    public function waveTwoRunsAtOnce(int $lanes): void
    {
        $this->waveTwoAtOnce = max(1, $lanes);
    }

    /**
     * Ends every open wave-2 pass, which closing the group does, so each adds its time.
     */
    public function endOpenPasses(): void
    {
        foreach ($this->lanePasses as $pass) {
            $this->endLanePass($pass['phase']);
        }
    }

    /**
     * What a lane's finished row keeps once the group closes: by pass when several counted, else
     * as its step keeps a finished row.
     *
     * @return array{done: ?int, total: ?int, note: string, figure: string}|null
     */
    public function finishedCountsOf(ScanPhase $phase): ?array
    {
        $lane = $this->lanes[$phase->value] ?? null;
        if ($lane === null) {
            return null;
        }
        $byPass = self::passesRow($phase, self::withPassNameFinished($lane));

        return $byPass !== null
            ? [...$byPass, 'figure' => '']
            : $this->host()->step($phase)->finishedCountsOf($lane['done'], $lane['total'], $lane['note']);
    }

    /**
     * A finished lane of several passes as its row shows it: the count of its first pass, which
     * read the titles the scan found, and a note naming what each pass read, as in `Sonarr read
     * 938 titles, then 197 titles not yet answered.`, or null for a lane that counted in fewer
     * than two passes.
     *
     * @param LaneState $lane
     * @return array{done: int, total: int, note: string}|null
     */
    private static function passesRow(ScanPhase $phase, array $lane): ?array
    {
        $byPass = $phase->showsUnitCount() ? self::countsByPass($lane) : '';
        if ($byPass === '') {
            return null;
        }
        ksort($lane['passCounts']);
        $first = reset($lane['passCounts']);
        if ($first === false) {
            return null;
        }
        [$done, $total] = $first;

        return ['done' => $done, 'total' => $total, 'note' => $phase->laneLabel() . ' read ' . $byPass . '.'];
    }

    /**
     * What a finished lane counted, pass by pass, as in `7,100 titles found by the file scan,
     * then 8 titles not yet answered`, or '' when fewer than two passes counted. The counts are
     * not summed, because an owed read pass can read titles an earlier pass already counted.
     *
     * @param LaneState $lane
     */
    private static function countsByPass(array $lane): string
    {
        if (count($lane['passCounts']) < 2) {
            return '';
        }
        ksort($lane['passCounts']);
        $parts = [];
        foreach ($lane['passCounts'] as $number => [$done, $total]) {
            $name = $lane['passNames'][$number] ?? '';
            $count = $done >= $total
                ? CountFormatter::format($total)
                : CountFormatter::format($done) . ' of ' . CountFormatter::format($total);
            $parts[] = $count . ' ' . (self::COUNTED_IN[$name] ?? ($name !== '' ? $name : 'titles'));
        }

        return implode(', then ', $parts);
    }

    /**
     * A lane's row while the group is open, as [done, total, note, figure].
     *
     * @return array{0: ?int, 1: ?int, 2: string, 3: string}
     */
    public function rowOf(ScanPhase $phase): array
    {
        $lane = $this->lanes[$phase->value];
        // A finished lane of several passes counts its first pass, and its note says what each pass read.
        $byPass = $lane['closed'] ? self::passesRow($phase, $lane) : null;
        if ($byPass !== null) {
            return [$byPass['done'], $byPass['total'], $byPass['note'], ''];
        }
        $counted = $lane['total'] > 0 && $phase->showsUnitCount();
        // A media server's walk inside one library shows its count in the count cell.
        if (!$counted && !$lane['closed'] && $lane['walk'] !== null) {
            return [null, null, self::laneNote($lane['pass'], $lane['walk']->label), $lane['walk']->figure()];
        }
        $read = $lane['closed'] && !$counted ? $this->host()->step($phase)->readFigure() : '';

        return [
            $counted ? $lane['done'] : null,
            $counted ? $lane['total'] : null,
            // The figure replaces the walk's last note and keeps the pass that read it.
            $read !== '' ? $lane['pass'] : self::laneNote($lane['pass'], $lane['note']),
            $read,
        ];
    }

    /**
     * A lane's note, led by its pass `$pass` when it has several, as in
     * `pass 2 of 3: music, Music: 30,500 of 59,200 tracks`.
     */
    private static function laneNote(string $pass, string $note): string
    {
        if ($pass === '') {
            return $note;
        }

        return $note === '' ? $pass : $pass . ', ' . $note;
    }

    /**
     * One segment per lane, so all of them are visible at once, working lanes first, because the
     * dashboard chip shows roughly the first forty-five characters of the line. `$interlude` is
     * the running interlude's segment, which the own lane's step waits for when it waits for
     * interludes.
     */
    public function body(string $interlude): string
    {
        $working = [];
        $finished = [];
        // The group's own tail leads the line, because when it is set every lane has closed.
        $tail = $this->tailText();
        if ($tail !== '') {
            $working[] = $tail;
        }
        $running = $this->host()->runningInterlude();
        if ($interlude !== '') {
            $working[] = $interlude;
        }
        foreach ($this->members as $phase) {
            $lane = $this->lanes[$phase->value];
            $label = $phase->laneLabel();
            if ($lane['closed']) {
                $finished[] = $label . ' done';
                continue;
            }
            $note = $running !== null && $this->host()->step($phase)->waitsForInterludes() ? $running->waitNote : self::laneNote($lane['pass'], $lane['note']);
            if ($lane['total'] > 0 && $phase->showsUnitCount()) {
                $segment = $label . ' ' . CountFormatter::format($lane['done']) . '/' . CountFormatter::format($lane['total']);
                $working[] = $note !== '' ? $segment . ' ' . $note : $segment;
                continue;
            }
            $working[] = $note !== '' ? $label . ' ' . $note : $label . ' working…';
        }

        return implode('; ', array_merge($working, $finished));
    }

    /**
     * What the line says once the group ends, as a member's step names it, or "Matching done".
     */
    public function completionBody(): string
    {
        foreach ($this->members as $member) {
            $body = $this->host()->step($member)->groupCompletionBody();
            if ($body !== null) {
                return $body;
            }
        }

        return 'Matching done';
    }

    /**
     * The open group's time earned so far and its whole time, in seconds.
     *
     * The group's time is wave 1, which lasts as long as its slowest member, then each held lane's
     * wave-2 passes in turn. Wave 1 is sized by the own lane's step when it opens wave 1, and a
     * held lane by its held albums. A lane's wave-1 pass runs beside the own lane and adds no time
     * of its own. On a large library's first scan wave 1 is 6 h 28 min and wave 2 about 1 h 40 min, and
     * the bar spends the group's band in that proportion.
     *
     * On a scan spent by time wave 1 is the time it has run plus its estimate for what is left,
     * and its progress is the own lane's, so a wave 1 slower than its estimate grows as it goes and
     * one that is over counts what it took. A wave-2 lane that has run
     * {@see ScanStep::paceEvidence()} seconds is sized by its own pace instead, and the lanes still
     * to come by their estimates scaled by how far the lanes so far missed theirs, because a slow
     * server slows every lane that talks to it. With no estimate at all, wave 1 and each held lane
     * weigh one unit each.
     *
     * @return array{float, float}
     */
    public function groupTime(bool $spendsByTime): array
    {
        $own = $this->host()->step($this->ownLane);
        $waveOneSeconds = $own->waveOneSeconds();
        $firstPass = 1.0;
        $ownPass = null;
        $held = [];
        $spent = 0.0;
        $expected = 0.0;
        $countedPass = $own->waveOneProgress();
        foreach ($this->lanes as $key => $lane) {
            $isOwn = $key === $this->ownLane->value;
            $pass = $isOwn && !$lane['firstDone'] && $countedPass !== null
                ? $countedPass
                : self::firstPassProgress($lane);
            $firstPass = min($firstPass, $pass);
            if ($isOwn) {
                $ownPass = $pass;
            }
            if ($lane['firstSpan'] >= 1.0) {
                continue;
            }
            $progress = self::heldPassProgress($lane);
            $elapsed = $this->heldElapsed($lane);
            $held[] = [$lane['heldSeconds'], $progress, $elapsed];
            if ($lane['heldSeconds'] > 0.0 && $progress > 0.0 && $elapsed > 0.0) {
                $spent += $elapsed;
                $expected += $lane['heldSeconds'] * $progress;
            }
        }

        $pace = $expected > 0.0 ? $spent / $expected : 1.0;
        $heldSeconds = 0.0;
        $heldEarned = 0.0;
        $heldProgress = 0.0;
        $heldRuns = [];
        foreach ($held as [$estimate, $progress, $elapsed]) {
            $seconds = $estimate * $pace;
            $earned = $seconds * $progress;
            if ($elapsed > 0.0 && $progress > 0.0) {
                $seconds = $elapsed / $progress;
                $earned = $elapsed;
            } elseif ($elapsed > 0.0) {
                $seconds = max($seconds, $elapsed);
            }
            $heldSeconds += $seconds;
            $heldEarned += $earned;
            $heldProgress += $progress;
            $heldRuns[] = $seconds;
        }
        // Lanes wave 2 runs side by side take as long as the slowest run of them.
        $sideBySide = self::longestRun($heldRuns, $this->waveTwoAtOnce);
        if ($sideBySide < $heldSeconds && $heldSeconds > 0.0) {
            $heldEarned *= $sideBySide / $heldSeconds;
            $heldSeconds = $sideBySide;
        }

        if ($spendsByTime) {
            // Wave 1 is sized by the own lane and the forced lanes' first passes, so its progress
            // is the one with the most time left.
            $waveOnePass = $ownPass ?? $firstPass;
            if ($this->waveOneEndedAt !== null) {
                $waveOneTime = $this->waveOneEndedAt - $this->startedAt;
                $earned = $waveOneTime;
            } else {
                $elapsed = max(0.0, $this->host()->now() - $this->startedAt);
                [$done, $left] = $own->waveOneWork($waveOnePass, $waveOneSeconds, $elapsed);
                $pacedLeft = $own->pacedLeft($ownPass, $elapsed);
                if ($pacedLeft > $left) {
                    [$done, $left] = [$elapsed, $pacedLeft];
                }
                $laneLeft = $this->forcedLanesLeft($elapsed);
                if ($laneLeft > $left) {
                    [$done, $left] = [$elapsed, $laneLeft];
                }
                $waveOneTime = $elapsed + $left;
                $earned = $done + $left > 0.0 ? $waveOneTime * $done / ($done + $left) : 0.0;
            }

            return [$earned + $heldEarned, $waveOneTime + $heldSeconds];
        }

        if ($waveOneSeconds + $heldSeconds <= 0.0) {
            return [$firstPass + $heldProgress, 1.0 + count($held)];
        }

        return [$waveOneSeconds * $firstPass + $heldEarned, $waveOneSeconds + $heldSeconds];
    }

    /**
     * The seconds the slowest forced lane still running its first pass has left, or 0. A lane has
     * its estimate's unearned share left until it has done {@see ScanStep::PACE_AFTER_SHARE} of
     * its pass, and from then what its own pace says, because a remote server answers at its own
     * speed whatever its type's cost says.
     */
    private function forcedLanesLeft(float $elapsed): float
    {
        $left = 0.0;
        foreach ($this->host()->steps() as $step) {
            $seconds = $step->firstPassSeconds();
            $lane = $this->lanes[$step->phase->value] ?? null;
            if ($seconds === null || $lane === null || $lane['firstDone']) {
                continue;
            }
            $progress = self::firstPassProgress($lane);
            $left = max($left, $progress >= ScanStep::PACE_AFTER_SHARE && $elapsed >= SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS
                ? $elapsed * (1.0 - $progress) / $progress
                : (1.0 - $progress) * $seconds);
        }

        return $left;
    }

    /**
     * How long `$seconds` take when `$atOnce` of them run side by side, each taken in turn from the
     * longest by the run that is free first.
     *
     * @param list<float> $seconds
     */
    private static function longestRun(array $seconds, int $atOnce): float
    {
        if ($atOnce <= 1 || count($seconds) < 2) {
            return array_sum($seconds);
        }
        rsort($seconds);
        $runs = array_fill(0, min($atOnce, count($seconds)), 0.0);
        foreach ($seconds as $one) {
            $free = array_keys($runs, min($runs), true)[0];
            $runs[$free] += $one;
        }

        return max($runs);
    }

    /**
     * How long a held lane's wave-2 passes have run, or 0 until that is long enough to say
     * anything about its pace.
     *
     * @param LaneState $lane
     */
    private function heldElapsed(array $lane): float
    {
        if ($lane['heldSince'] === null) {
            return 0.0;
        }
        $elapsed = ($lane['heldUntil'] ?? $this->host()->now()) - $lane['heldSince'];

        return $elapsed >= SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS ? $elapsed : 0.0;
    }

    /** @param LaneState $lane */
    private static function firstPassProgress(array $lane): float
    {
        if ($lane['firstDone']) {
            return 1.0;
        }

        return $lane['firstSpan'] > 0.0 ? min(1.0, $lane['fraction'] / $lane['firstSpan']) : 0.0;
    }

    /** @param LaneState $lane */
    private static function heldPassProgress(array $lane): float
    {
        if ($lane['closed'] || $lane['firstSpan'] >= 1.0) {
            return 1.0;
        }

        return min(1.0, max(0.0, ($lane['fraction'] - $lane['firstSpan']) / (1.0 - $lane['firstSpan'])));
    }
}

<?php

declare(strict_types=1);

/**
 * Finds the first confirmed failure of a run while the run goes on, which ends it.
 *
 * A test that fails runs again in a process of its own beside the rest. When it fails twice there,
 * the rest is ended and it runs alone, with nothing beside it. An analyzer or a linter says the
 * same each time, so what it said of the target branch decides at once, and without that it is asked
 * alone. When nothing is confirmed, the processes that were ended start again, and the end of the run
 * asks every failure that has no answer.
 *
 * A landing lets the phase of a confirmed failure finish, so its rejection names every failure of that
 * phase. That is the quick part for a failure in it, and else the whole first phase. The processes of
 * the phase that were ended start again, no other failure is asked, and the run ends once every unit
 * of the phase is done.
 */
final class GateEarly
{
    /** How often a test must fail again beside the rest before the rest is ended for it. */
    private const int BESIDE = 2;
    /** How many run again beside the rest at once. */
    private const int AT_ONCE = 3;
    /** How often the rest is ended and started again, because each time costs what had run. */
    private const int ENDINGS = 3;
    /** The seconds between two looks at what the processes reported. */
    private const float LOOK_SECONDS = 0.25;

    /** @var array<string,true> the failures it knows */
    private array $seen = [];
    /** @var list<GateFailure> */
    private array $waiting = [];
    /** @var list<array{failure: GateFailure, unit: GateUnit, failed: int}> */
    private array $asked = [];
    /** @var array<string,int> how much of each report it has read, by working folder */
    private array $read = [];
    private int $judged = 0;
    private int $endings = 0;
    private float $looked = 0.0;
    /** Whether a failure is confirmed, and the run waits only for its first phase to end. */
    private bool $finishing = false;
    /** @var array<string,int> the tier each failure came from, by its name */
    private array $tiers = [];

    /**
     * @param GateRunner $beside runs what is asked again beside the rest
     * @param Closure(GateFailure): bool $isTheBranchs says whether a failure that fails alone ends the run
     * @param Closure(GateFailure): bool $isKnown says whether the target branch is known to fail it
     * @param (Closure(): void)|null $restore puts the tree as the run found it, after processes were ended
     * @param Closure(GateFailure): bool $isOwn says whether a test that fails only beside the rest is one the run ends with
     * @param Closure(GateFailure): ?bool $onRecord says of a tool's failure whether it is the branch's, or null when only asking tells
     * @param bool $finishesFirstPhase whether a confirmed failure lets the first phase run to its end, as a landing's does
     */
    public function __construct(
        private readonly GateCheck $check,
        private readonly GateRunner $beside,
        private readonly Closure $isTheBranchs,
        private readonly Closure $isKnown,
        private readonly ?Closure $restore,
        private readonly Closure $onRecord,
        private readonly Closure $isOwn,
        private readonly bool $finishesFirstPhase = false,
    ) {}

    /** Looks at what a run has reported, and says whether it ends here. */
    public function look(GateRunner $runner, GateOutcome $outcome): bool
    {
        if ($this->finishing) {
            return !self::remains($runner, $outcome->endedAfter);
        }
        if ($this->endings >= self::ENDINGS) {
            return false;
        }
        if (microtime(true) - $this->looked >= self::LOOK_SECONDS) {
            $this->looked = microtime(true);
            $this->find($runner);
        }
        while ($this->waiting !== [] && count($this->asked) < self::AT_ONCE) {
            $failure = array_shift($this->waiting);
            if ($failure->tool === null || $failure->tool === GateTools::VITEST) {
                $this->ask($failure, 0);
                continue;
            }
            $isTheBranchs = ($this->onRecord)($failure);
            if ($isTheBranchs === null && ($this->isKnown)($failure)) {
                continue;
            }
            if ($isTheBranchs === null) {
                return $this->settle($failure, $runner, $outcome);
            }
            $outcome->failures[] = $failure;
            if ($isTheBranchs) {
                return $this->end($failure, $runner, $outcome, false);
            }
        }
        $this->beside->step();
        foreach ($this->asked as $key => ['failure' => $failure, 'unit' => $unit, 'failed' => $failed]) {
            if (!in_array($unit, $this->beside->done, true)) {
                continue;
            }
            unset($this->asked[$key]);
            // One that passes here, or cannot be asked, waits for the end of the run.
            if ($this->check->answerOf($unit, $failure) !== GateAnswer::Failed) {
                continue;
            }
            if ($failed + 1 >= self::BESIDE) {
                return $this->settle($failure, $runner, $outcome);
            }
            $this->ask($failure, $failed + 1);
        }

        return false;
    }

    public function stop(): void
    {
        $this->beside->stop();
        $this->asked = [];
    }

    /** Takes the failures the processes have reported since the last look. */
    private function find(GateRunner $runner): void
    {
        foreach ($runner->running() as $unit) {
            foreach ($this->reported($unit) as $id => $message) {
                $this->suspect($this->check->failureIn($unit, (string) $id, $message), $unit->tier);
            }
        }
        for (; $this->judged < count($runner->done); $this->judged++) {
            $unit = $runner->done[$this->judged];
            foreach ($unit->name === GateTests::LIST ? [] : $this->check->failuresIn($unit) as $failure) {
                $this->suspect($failure, $unit->tier);
            }
        }
    }

    /** @return array<string,string> the defects a running test process has reported since it was last read */
    private function reported(GateUnit $unit): array
    {
        $from = $this->read[$unit->work] ?? 0;
        $size = $unit->reported();
        $report = $size > $from ? @fopen($unit->work . '/report.jsonl', 'r') : false;
        if ($report === false) {
            return [];
        }
        fseek($report, $from);
        $text = (string) stream_get_contents($report, $size - $from);
        fclose($report);
        $end = strrpos($text, "\n");
        if ($end === false) {
            return [];
        }
        $this->read[$unit->work] = $from + $end + 1;
        $found = [];
        foreach (explode("\n", substr($text, 0, $end)) as $line) {
            $entry = str_starts_with($line, '["x"') ? json_decode($line, true) : null;
            if (is_array($entry) && is_string($entry[1] ?? null) && $entry[1] !== '') {
                $found[$entry[1]] ??= (string) ($entry[3] ?? '');
            }
        }

        return $found;
    }

    /** A failure that names a test or a tool, met no limit, and is not known of the target branch is asked again. */
    private function suspect(GateFailure $failure, int $tier): void
    {
        $named = $failure->test !== null || ($failure->tool !== null && $failure->problems !== []);
        if (isset($this->seen[$failure->name]) || !$named || $failure->limited) {
            return;
        }
        $this->seen[$failure->name] = true;
        $this->tiers[$failure->name] = $tier;
        // What the target branch is known to fail of a tool may hold a problem that is the branch's own.
        if (($failure->tool !== null && $failure->tool !== GateTools::VITEST) || !($this->isKnown)($failure)) {
            $this->waiting[] = $failure;
        }
    }

    private function ask(GateFailure $failure, int $failed): void
    {
        $unit = ($failure->again)($this->check);
        if ($unit !== null) {
            $this->beside->add($unit);
            $this->asked[] = ['failure' => $failure, 'unit' => $unit, 'failed' => $failed];
        }
    }

    /** Ends the rest and asks a failure alone. Says whether the run ends with it, and else starts the rest again. */
    private function settle(GateFailure $failure, GateRunner $runner, GateOutcome $outcome): bool
    {
        $this->endings++;
        $runner->halt();
        $this->beside->stop();
        $this->read = [];
        $this->waiting = [...array_column($this->asked, 'failure'), ...$this->waiting];
        $this->asked = [];
        $message = $failure->message;
        $this->restore?->__invoke();
        $failure->alone = $this->check->askAlone($failure);
        if ($failure->alone === GateAnswer::Failed && ($this->isTheBranchs)($failure)) {
            $outcome->failures[] = $failure;

            return $this->end($failure, $runner, $outcome, true);
        }
        if ($failure->alone === GateAnswer::Passed && $failure->files !== [] && ($this->isOwn)($failure)) {
            $failure->message = 'It failed ' . (self::BESIDE + 1) . " times beside the other tests and passed alone. The branch adds or edits its file.\n" . $message;
            $outcome->failures[] = $failure;

            return $this->end($failure, $runner, $outcome, true);
        }
        match ($failure->alone) {
            GateAnswer::Passed => $outcome->flaky[] = $failure,
            GateAnswer::Failed => $outcome->failures[] = $failure,
            default => $failure->alone = null,
        };
        $failure->message = $failure->alone === GateAnswer::Failed ? $failure->message : $message;
        $this->restore?->__invoke();

        return false;
    }

    /**
     * Takes a confirmed failure as the one the run ends at, and says whether it ends now.
     *
     * While a unit of the failure's phase has not run to its end, a landing lets the processes of the
     * phase that were ended start again and asks nothing more, so its end names every failure in it.
     *
     * @param bool $halted whether the processes were ended to ask it, which put the target branch's commit in the tree
     */
    private function end(GateFailure $failure, GateRunner $runner, GateOutcome $outcome, bool $halted): bool
    {
        $outcome->ended = $failure;
        $outcome->endedAfter = min(GateUnit::FIRST, $this->tiers[$failure->name] ?? GateUnit::FIRST);
        if (!$this->finishesFirstPhase || !self::remains($runner, $outcome->endedAfter)) {
            return true;
        }
        $this->finishing = true;
        $runner->finishOnly($outcome->endedAfter);
        $this->beside->stop();
        $this->asked = [];
        $this->waiting = [];
        if ($halted) {
            $this->restore?->__invoke();
        }

        return false;
    }

    /** Whether a unit of a tier, or of one before it, waits or runs. */
    private static function remains(GateRunner $runner, int $tier): bool
    {
        return array_any([...$runner->waiting(), ...$runner->running()], static fn(GateUnit $unit): bool => $unit->tier <= $tier);
    }
}

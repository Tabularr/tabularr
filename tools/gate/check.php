<?php

declare(strict_types=1);

/** What a commit answered when one failure was asked alone. */
enum GateAnswer
{
    case Passed;
    case Failed;
    /** It met the gate's limit, so it may be slow or may never end. */
    case Hung;
    /** It could not be run, so nothing is known. */
    case Unfinished;
    /** The commit has no such test, or skips it. */
    case Absent;
}

/** Something a run found wrong, and how to ask again. */
final class GateFailure
{
    /** What the merge answered alone. */
    public ?GateAnswer $alone = null;
    /** What the target branch answered alone. */
    public ?GateAnswer $base = null;

    /**
     * @param Closure(GateCheck): ?GateUnit $again builds the process that asks it alone, or null when the tree has no such test
     * @param string|null $test the id of the test or class that failed, as PHPUnit reports it
     * @param string|null $tool the tool that failed
     * @param array<string,int> $problems what a tool named, with how often
     * @param list<string> $files the test files it speaks for
     * @param bool $limited whether it met a limit or could not start, and so has not failed yet
     * @param bool $allRan whether every test of its process ran
     */
    public function __construct(
        public readonly string $name,
        public string $message,
        public readonly Closure $again,
        public readonly ?string $test = null,
        public readonly ?string $tool = null,
        public array $problems = [],
        public readonly array $files = [],
        public readonly bool $limited = false,
        private readonly bool $allRan = false,
        /** Whether every problem it names is in a file. */
        public bool $placed = true,
        /** Whether the tool ran out of memory. */
        public bool $starved = false,
    ) {}

    /** The merge fails it, and the target branch passes it or does not have it. */
    public function isTheBranchs(): bool
    {
        return $this->alone === GateAnswer::Failed && ($this->base === GateAnswer::Passed || $this->base === GateAnswer::Absent);
    }

    /** The target branch does the same. A tool that answers neither time says nothing of either. */
    public function isTheTargets(): bool
    {
        return $this->base === $this->alone && ($this->alone === GateAnswer::Failed || ($this->alone === GateAnswer::Hung && ($this->test !== null || $this->allRan)));
    }
}

/** What a run did. */
final class GateOutcome
{
    /** @var list<GateFailure> */
    public array $failures = [];
    /** @var list<GateFailure> what failed beside other work and passed alone */
    public array $flaky = [];
    /** @var array<string,list<string>> the tests PHPUnit lists, by the file that had to run */
    public array $listed = [];
    /** @var array<string,true> the tests that ended, and the files PHPUnit skipped whole */
    public array $ran = [];
    public int $tests = 0;
    public int $total = 0;
    public int $skipped = 0;
    /** @var list<string> the slow files */
    public array $slow = [];
    public float $seconds = 0.0;
    public float $workerSeconds = 0.0;
    /** @var list<array{string, float}> */
    public array $longest = [];
    /** @var list<string> */
    public array $tools = [];
    /** @var list<GateUnit> the processes that ran */
    public array $units = [];
    /** The confirmed failure the run ended at, before everything had run. */
    public ?GateFailure $ended = null;
    /** The last tier that ran to its end before the run ended there. */
    public int $endedAfter = GateUnit::FIRST;
    /** What had not run by then. */
    public string $notRun = '';
    /** @var list<string> the runs under another PHP this machine does not set up, each as a sentence */
    public array $notSetUp = [];

    /**
     * The tests that had to run, did not, and are no failure of their own, by file.
     *
     * @return array<string,list<string>>
     */
    public function missing(): array
    {
        $known = [];
        foreach ($this->failures as $failure) {
            $known[(string) $failure->test] = true;
        }
        $missing = [];
        foreach ($this->listed as $file => $ids) {
            if (isset($this->ran[$file])) {
                continue;
            }
            foreach ($ids as $id) {
                if (!isset($this->ran[$id]) && !isset($known[$id]) && !isset($known[explode('::', $id, 2)[0]])) {
                    $missing[$file][] = $id;
                }
            }
        }

        return $missing;
    }
}

/**
 * Runs the checks on one checked out tree.
 *
 * A landing runs every test and every tool. A session's check names the test files and the tools.
 */
final class GateCheck
{
    public readonly GateTests $tests;
    public readonly GateTools $tools;

    /** @var array<string,GateUnit> the runs of JavaScript test files that asked failures alone */
    private array $asked = [];

    /**
     * @param (Closure(string, array<string,mixed>): void)|null $progress
     * @param (Closure(): int)|null $room how many processes may run now
     */
    public function __construct(
        public readonly string $tree,
        public readonly string $work,
        string $state,
        private readonly int $slots,
        private readonly ?Closure $progress = null,
        private readonly ?Closure $room = null,
    ) {
        @mkdir($work, 0777, true);
        $this->tests = new GateTests($tree, $work, $state);
        $this->tools = new GateTools($tree, $work, $state);
    }

    /** How many processes run at once, one for each logical processor, because half the slow tests wait. */
    public static function processors(): int
    {
        $count = (int) getenv('NUMBER_OF_PROCESSORS');
        if ($count === 0) {
            $count = (int) trim((string) @shell_exec('nproc 2>/dev/null'));
        }

        return max(2, $count);
    }

    /**
     * Runs every test, or the test files named, and the tools.
     *
     * @param array<string,string> $changes the paths the run is about, whose test files start first
     * @param list<string>|null $only the test files of a session's own check
     * @param (Closure(int): void)|null $counted called with the number of tests, and a refusal ends the run at once
     * @param (Closure(GateFailure): bool)|null $isTheBranchs asked about a failure that fails alone, and ends the run when it says yes
     * @param (Closure(GateFailure): bool)|null $isKnown whether the target branch is known to fail it
     * @param (Closure(): void)|null $restore puts the tree as the run found it, after processes were ended
     * @param (Closure(GateFailure): bool)|null $isOwn whether a test that fails three times beside the rest, and passes alone, ends the run
     * @param (Closure(GateFailure): ?bool)|null $onRecord says of a tool's failure whether it is the branch's, when that is known without asking
     * @param list<GateUnit>|null $tools the tools to run in place of a landing's, on files a session changed
     * @param bool $finishesFirstPhase whether a confirmed failure lets the first phase run to its end, so the run names every failure of it
     */
    public function run(
        array $changes,
        ?array $only = null,
        ?Closure $counted = null,
        ?Closure $isTheBranchs = null,
        ?Closure $isKnown = null,
        ?Closure $restore = null,
        ?Closure $onRecord = null,
        ?Closure $isOwn = null,
        ?array $tools = null,
        bool $finishesFirstPhase = false,
    ): GateOutcome {
        $outcome = new GateOutcome();
        $began = microtime(true);
        $this->say('reading the test files', []);
        $files = $only ?? $this->tests->files();
        $wide = array_fill_keys(self::repositoryWide(), true);
        /** @var GateRunner|null $beside */
        $beside = null;
        $runner = new GateRunner($this->tree, $this->slots, $this->progress === null ? null : function (GateRunner $runner): void {
            ($this->progress)('checks', $runner->state());
        }, $this->room === null ? null : function () use (&$beside): int {
            return ($this->room)() - ($beside === null ? 0 : $beside->taken() + count($beside->waiting()));
        });

        $fast = [];
        $slow = [];
        foreach ($files as $file) {
            $seconds = $this->tests->seconds($file);
            if ($seconds !== null && $seconds < GateTests::SLOW_SECONDS) {
                $fast[] = $file;
                continue;
            }
            // A class with no time is new. A slow one that walks folders is not first for that alone,
            // because hundreds only clean up after themselves so, and the first phase took minutes.
            $slow[$file] = isset($changes[$file]) || isset($wide[$file]) || $seconds === null || $this->tests->rejectedLately($file) ? GateUnit::FIRST : GateUnit::REST;
        }
        $outcome->slow = array_keys($slow);

        $listed = [];
        $tries = 0;
        $asks = $tools === null ? null : $files;
        $read = function (GateUnit $unit) use ($runner, $slow, $counted, $asks, &$listed, &$tries, &$read): void {
            if ($unit->exit !== 0 && $tries++ === 0) {
                $runner->add($this->tests->lister($read, $asks));

                return;
            }
            $listed = $unit->exit === 0 ? $this->tests->listed() : [];
            if ($counted !== null && $listed !== []) {
                $counted(array_sum(array_map(count(...), $listed)));
            }
            foreach ($slow as $file => $tier) {
                $ids = $listed[$file] ?? [];
                $runner->add(...$this->tests->slow($file, preg_grep(GateTests::UNFILTERABLE, $ids) === [] ? $ids : [], tier: $tier));
            }
        };
        if ($files !== [] || $tools === null) {
            $runner->add($this->tests->lister($read, $asks));
        }
        $runner->add(...$this->tests->fast($fast, $changes, $tools === null ? null : $this->slots));
        $asked = array_values(array_filter([
            ...($tools ?? [
                $this->tools->phpstan(),
                ...$this->tools->vitest(null),
                $this->tools->eslint(),
                $this->tools->stylelint(),
            ]),
            $this->tools->longPaths($files),
            $this->tools->packagePhp($files),
        ]));
        $runner->add(...$asked);
        $outcome->tools = array_values(array_unique(array_map(static fn(GateUnit $unit): string => $unit->name, $asked)));
        $outcome->notSetUp = $this->tools->notSetUp($files);
        // What runs again beside the rest of a check counts as one of its processes.
        $beside = new GateRunner($this->tree, $this->slots, null, $this->room === null ? null : fn(): int => ($this->room)() - $runner->taken());
        $early = $isTheBranchs === null ? null : new GateEarly(
            $this,
            $beside,
            $isTheBranchs,
            $isKnown ?? static fn(GateFailure $failure): bool => false,
            $restore,
            $onRecord ?? static fn(GateFailure $failure): ?bool => null,
            $isOwn ?? static fn(GateFailure $failure): bool => false,
            $finishesFirstPhase,
        );
        try {
            $runner->run($early === null ? null : static fn(): bool => $early->look($runner, $outcome));
            if ($outcome->ended !== null) {
                $outcome->notRun = self::left($runner, $outcome->slow);
            }
        } finally {
            $early?->stop();
            $runner->stop();
        }

        $this->judge($runner, $outcome, array_flip($fast), $slow, $listed);
        $outcome->seconds = microtime(true) - $began;
        foreach ($runner->done as $unit) {
            $outcome->workerSeconds += $unit->seconds;
            $outcome->longest[] = [$unit->name, round($unit->seconds, 1)];
        }
        usort($outcome->longest, static fn(array $a, array $b): int => $b[1] <=> $a[1]);
        $outcome->longest = array_slice($outcome->longest, 0, 25);
        $outcome->units = $runner->done;

        return $outcome;
    }

    /**
     * Asks the failures again with nothing beside them, until `$enough` of them have failed again.
     *
     * One that met a limit has not failed yet, so it is asked whatever else failed. What passes
     * moves to the outcome's flaky list. A test that did not run, because its process ended before
     * it, runs here.
     */
    public function confirm(GateOutcome $outcome, int $enough = 3): void
    {
        $failed = 0;
        $hung = 0;
        $index = 0;
        do {
            // A process that now runs to its end can name failures of its own, so the list can grow.
            for (; $index < count($outcome->failures); $index++) {
                $failure = $outcome->failures[$index];
                if ($failure->alone !== null || ($failure->limited ? $hung : $failed) >= $enough) {
                    continue;
                }
                $this->say('running again alone: ' . $failure->name, ['of' => count($outcome->failures), 'at' => $index + 1]);
                $answer = $this->ask($failure, $outcome);
                // A test that cannot be asked alone stands as it failed.
                $failure->alone = $answer === GateAnswer::Absent ? GateAnswer::Failed : $answer;
                $failed += $failure->alone === GateAnswer::Failed ? 1 : 0;
                $hung += $failure->alone === GateAnswer::Hung ? 1 : 0;
                if ($failure->alone === GateAnswer::Passed) {
                    $outcome->flaky[] = $failure;
                    $this->passedAlone($failure);
                }
            }
        } while ($this->runMissing($outcome));
        $outcome->failures = array_values(array_filter($outcome->failures, static fn(GateFailure $failure): bool => $failure->alone !== GateAnswer::Passed));
    }

    /** Keeps a JavaScript test file apart that failed beside others and passed alone. */
    private function passedAlone(GateFailure $failure): void
    {
        foreach ($failure->tool === GateTools::VITEST && !$failure->limited ? $failure->files : [] as $file) {
            $this->tools->keepApart($file);
        }
    }

    /**
     * Asks a failure once with nothing beside it, while the rest of the run waits to start again.
     *
     * It has failed beside the rest more than once by then, or is a tool's, which says the same each time.
     */
    public function askAlone(GateFailure $failure): GateAnswer
    {
        $this->say('running again alone: ' . $failure->name, []);
        $answer = $this->ask($failure, null, 1);
        if ($answer === GateAnswer::Passed) {
            $this->passedAlone($failure);
        }

        return $answer;
    }

    /**
     * What a process that has ended found.
     *
     * @return list<GateFailure>
     */
    public function failuresIn(GateUnit $unit): array
    {
        $found = new GateOutcome();
        $unit->isTests() ? $this->take($unit, $found) : $this->judgeTool($unit, $found);

        return $found->failures;
    }

    /** A test that a running process reports as failed. */
    public function failureIn(GateUnit $unit, string $id, string $message): GateFailure
    {
        return $this->testFailure($unit, $id, $message);
    }

    /** What a process that asked one failure again says of it. */
    public function answerOf(GateUnit $unit, GateFailure $failure): GateAnswer
    {
        return $failure->tool !== null ? $this->toolAnswer($unit, $failure, null) : $this->testAnswer($unit, $failure, null);
    }

    /**
     * What a run that ended early did not run to its end.
     *
     * @param list<string> $slow the slow classes it had to run
     */
    private static function left(GateRunner $runner, array $slow): string
    {
        $left = [];
        $fast = 0;
        $open = [];
        foreach ($runner->waiting() as $unit) {
            if (!$unit->isTests() || GateTools::runsUnderAnotherPhp($unit->name)) {
                $left[$unit->name] = $unit->name;
            } elseif (!$unit->slow) {
                $fast++;
            } else {
                $open[$unit->files[0]] = true;
            }
        }
        $ended = [];
        $groups = $fast;
        foreach ($runner->done as $unit) {
            $groups += $unit->isTests() && !$unit->slow && !GateTools::runsUnderAnotherPhp($unit->name) ? 1 : 0;
            $ended += $unit->slow ? [$unit->files[0] => true] : [];
        }
        $slowLeft = count(array_diff_key(array_flip($slow), array_diff_key($ended, $open)));
        $left[] = $fast . ' of ' . $groups . ' processes of fast tests';
        $left[] = $slowLeft . ' of ' . count($slow) . ' slow classes';

        return implode(', ', $left);
    }

    /**
     * Runs the tests that had to run and did not, and says whether there is more to ask.
     */
    private function runMissing(GateOutcome $outcome): bool
    {
        $missing = $outcome->missing();
        if ($missing === []) {
            return false;
        }
        $left = array_sum(array_map(count(...), $missing));
        $this->say('running what did not run: ' . $left . ' tests', []);
        $plain = array_filter($missing, static fn(array $ids): bool => preg_grep(GateTests::UNFILTERABLE, $ids) === []);
        $units = $plain === [] ? [] : [$this->tests->unit('tests that did not run', array_map(strval(...), array_keys($plain)), 60, array_merge(...array_values($plain)))];
        foreach (array_keys(array_diff_key($missing, $plain)) as $file) {
            $units[] = $this->tests->unit((string) $file, [(string) $file], 60);
        }
        foreach ($units as $unit) {
            $this->alone($unit);
            $this->take($unit, $outcome);
            $outcome->tests += $unit->tests;
        }
        $still = $outcome->missing();
        if (array_sum(array_map(count(...), $still)) < $left) {
            return true;
        }
        // One of them ends the process before any test, so each file has its own.
        foreach ($still as $file => $ids) {
            $unit = $this->tests->unit((string) $file, [(string) $file], 60, preg_grep(GateTests::UNFILTERABLE, $ids) === [] ? $ids : []);
            $this->alone($unit);
            $this->take($unit, $outcome);
        }
        $still = $outcome->missing();
        if (array_sum(array_map(count(...), $still)) === $left) {
            $first = array_merge(...array_values($still));
            $failure = new GateFailure(
                count($first) . ' tests that did not run',
                'PHPUnit lists them, and no process ran them: ' . implode(', ', array_slice($first, 0, 10)),
                static fn(GateCheck $on): ?GateUnit => null,
                files: array_map(strval(...), array_keys($still)),
            );
            $failure->alone = GateAnswer::Unfinished;
            $outcome->failures[] = $failure;
            $outcome->ran += array_fill_keys($first, true);
        }

        return true;
    }

    /**
     * Asks failures on another commit, which this check's tree must be on.
     *
     * @param list<GateFailure> $failures
     */
    public function onBase(array $failures): void
    {
        foreach ($failures as $failure) {
            $this->say('asking the target branch: ' . $failure->name, []);
            $message = $failure->message;
            if ($failure->tool === null || ($failure->tool === GateTools::VITEST && $failure->problems !== [])) {
                $failure->base = $this->ask($failure, null);
                $failure->message = $message;
                continue;
            }
            self::compare($failure, $this->askTool($failure), $message);
        }
    }

    /** Judges a tool's failure by what the tool says of the target branch's commit. */
    public static function compare(GateFailure $failure, GateFindings $there, string $message): void
    {
        $new = new GateFindings($failure->problems)->beyond($there);
        $failure->base = match (true) {
            !$there->answered => GateAnswer::Unfinished,
            $failure->problems === [] => $there->broken === null ? GateAnswer::Passed : GateAnswer::Failed,
            default => $new === [] ? GateAnswer::Failed : GateAnswer::Passed,
        };
        $failure->message = $new === [] ? $message : implode("\n", $new);
    }

    /**
     * Asks one failure alone, and once more when it fails, because a busy machine can fail a test alone too.
     *
     * @param GateOutcome|null $outcome takes what else the process finds, on the merge
     */
    private function ask(GateFailure $failure, ?GateOutcome $outcome, int $tries = 2): GateAnswer
    {
        $answer = GateAnswer::Absent;
        for ($try = 0; $try < $tries; $try++) {
            $unit = $this->again($failure, $try);
            if ($unit === null) {
                return GateAnswer::Absent;
            }
            $answer = $failure->tool !== null ? $this->toolAnswer($unit, $failure, $outcome) : $this->testAnswer($unit, $failure, $outcome);
            if ($answer !== GateAnswer::Failed) {
                return $answer;
            }
        }

        return $answer;
    }

    /** Runs what asks a failure alone. One run of a JavaScript test file answers for each of its tests. */
    private function again(GateFailure $failure, int $try): ?GateUnit
    {
        $key = $failure->tool === GateTools::VITEST && $failure->problems !== [] ? $failure->files[0] . ' ' . $try : null;
        if ($key !== null && isset($this->asked[$key])) {
            return $this->asked[$key];
        }
        $unit = ($failure->again)($this);
        if ($unit !== null) {
            $this->alone($unit);
            if ($key !== null) {
                $this->asked[$key] = $unit;
            }
        }

        return $unit;
    }

    private function alone(GateUnit $unit): void
    {
        $runner = new GateRunner($this->tree, $this->slots, null, $this->room);
        $runner->add($unit);
        $runner->run();
    }

    /** Reads what a test process says of one failure, and keeps its words on the failure. */
    private function testAnswer(GateUnit $unit, GateFailure $failure, ?GateOutcome $outcome): GateAnswer
    {
        if ($unit->name === GateTests::LIST || self::skippedAll($unit)) {
            $failure->message = $unit->exit === 0 ? $failure->message : self::end($unit);

            return match (true) {
                self::skippedAll($unit) => GateAnswer::Unfinished,
                $unit->exit === 0 => GateAnswer::Passed,
                default => self::cutAnswer($unit) ?? GateAnswer::Failed,
            };
        }
        if ($outcome !== null) {
            $this->take($unit, $outcome, $failure);
        }
        $named = self::named($unit);
        $test = $failure->test;
        if ($test === null) {
            // A process that failed and named no test.
            $failure->message = self::end($unit);

            return self::cutAnswer($unit) ?? (self::failsUnnamed($unit) || !$unit->finished ? GateAnswer::Failed : GateAnswer::Passed);
        }
        if (isset($named[$test])) {
            $failure->message = $named[$test];

            return GateAnswer::Failed;
        }
        if (!$unit->finished) {
            $failure->message = self::end($unit);

            return self::cutAnswer($unit) ?? GateAnswer::Failed;
        }
        $ran = str_contains($test, '::') ? isset($unit->ended[$test]) && !isset($unit->skips[$test]) : $unit->tests > $unit->skipped;

        return $ran ? GateAnswer::Passed : GateAnswer::Absent;
    }

    /** Reads what a tool says of one failure. */
    private function toolAnswer(GateUnit $unit, GateFailure $failure, ?GateOutcome $outcome): GateAnswer
    {
        $findings = $this->tools->findings($unit);
        if ($failure->tool === GateTools::VITEST) {
            foreach ($outcome === null ? [] : array_keys($findings->problems) as $problem) {
                if (!self::holds($outcome, (string) $problem)) {
                    $outcome->failures[] = $this->vitestFailure($unit, (string) $problem, isset($findings->late[$problem]));
                }
            }
            if ($failure->problems !== [] && isset($findings->problems[$failure->name])) {
                $failure->message = $unit->tail(40);

                return isset($findings->late[$failure->name]) ? GateAnswer::Hung : GateAnswer::Failed;
            }
        } elseif ($findings->problems !== []) {
            $failure->problems = $findings->problems;
            $failure->placed = $findings->placed;
            $failure->message = implode("\n", array_map(strval(...), array_keys($findings->problems)));

            return GateAnswer::Failed;
        }
        $cut = self::cutAnswer($unit);
        if ($cut !== null) {
            $failure->message = self::end($unit);

            return $cut;
        }
        if ($findings->broken !== null) {
            $failure->message = $findings->broken;
            $failure->starved = $findings->starved;

            return GateAnswer::Failed;
        }

        return GateAnswer::Passed;
    }

    /** What a tool says of this tree. It is asked twice when it does not answer. */
    private function askTool(GateFailure $failure): GateFindings
    {
        $findings = new GateFindings([]);
        for ($try = 0; $try < 2; $try++) {
            $unit = ($failure->again)($this);
            if ($unit === null) {
                return new GateFindings([]);
            }
            $this->alone($unit);
            $findings = $this->tools->findings($unit);
            if ($findings->answered && $unit->cut === null) {
                return $findings;
            }
        }

        return new GateFindings([], $findings->broken, answered: false);
    }

    /** What a process answers that the gate ended or that Windows did not run, or null. */
    private static function cutAnswer(GateUnit $unit): ?GateAnswer
    {
        return $unit->cut === null ? null : ($unit->hung ? GateAnswer::Hung : GateAnswer::Unfinished);
    }

    /** A run under another PHP that skipped every test checked nothing under that PHP. */
    private static function skippedAll(GateUnit $unit): bool
    {
        return GateTools::runsUnderAnotherPhp($unit->name) && $unit->finished && $unit->tests <= $unit->skipped;
    }

    /** Whether a process that ran every test failed in a way that is no test's. */
    private static function failsUnnamed(GateUnit $unit): bool
    {
        $named = self::named($unit);
        $unnamed = count(array_filter($unit->defects, static fn(array $defect): bool => $defect['id'] === ''));

        return $unit->finished && $unit->exit !== 0 && ($unnamed > 0 || $named === []);
    }

    /** How a process ended, with its last output. */
    private static function end(GateUnit $unit): string
    {
        $during = $unit->running === '' ? '' : ', during ' . $unit->running;

        return match (true) {
            $unit->cut !== null => $unit->cut . ($unit->running === '' ? '' : ' It was in ' . $unit->running . '.'),
            !$unit->isTests() => 'It ended with exit code ' . $unit->exit . '.',
            $unit->finished => 'It ended with exit code ' . $unit->exit . ' and a failure that is no test\'s.',
            default => 'It ended with exit code ' . $unit->exit . ' before every test ran' . $during . '.',
        } . "\n" . $unit->tail();
    }

    /** @return array<string,string> what each test or class of a process failed with */
    private static function named(GateUnit $unit): array
    {
        $named = [];
        foreach ($unit->defects as $defect) {
            if ($defect['id'] !== '') {
                $named[$defect['id']] = trim(($named[$defect['id']] ?? '') . "\n" . $defect['message']);
            }
        }

        return $named;
    }

    private static function holds(GateOutcome $outcome, string $name): bool
    {
        foreach ([...$outcome->failures, ...$outcome->flaky] as $failure) {
            if ($failure->test === $name || $failure->name === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turns what the processes left into failures.
     *
     * @param array<string,int> $fast
     * @param array<string,int> $slow
     * @param array<string,list<string>> $listed
     */
    private function judge(GateRunner $runner, GateOutcome $outcome, array $fast, array $slow, array $listed): void
    {
        $outcome->total = array_sum(array_map(count(...), $listed));
        foreach ($listed as $file => $ids) {
            if (isset($slow[$file]) || isset($fast[$file])) {
                $outcome->listed[$file] = $ids;
            }
        }
        foreach ($runner->done as $unit) {
            if ($unit->name === GateTests::LIST) {
                if ($listed === [] && !self::holds($outcome, GateTests::LIST)) {
                    $outcome->failures[] = new GateFailure(
                        'the list of tests',
                        self::end($unit),
                        static fn(GateCheck $on): GateUnit => $on->tests->lister(null),
                        GateTests::LIST,
                        limited: $unit->cut !== null,
                    );
                }
                continue;
            }
            if (!$unit->isTests()) {
                $this->judgeTool($unit, $outcome);
                continue;
            }
            $outcome->tests += $unit->tests;
            $outcome->skipped += $unit->skipped;
            $this->take($unit, $outcome);
        }
    }

    /**
     * Takes what a test process ran, and adds the failures it names that are not known.
     *
     * @param GateFailure|null $asked the failure the process asked, which it speaks for already
     */
    private function take(GateUnit $unit, GateOutcome $outcome, ?GateFailure $asked = null): void
    {
        if (!GateTools::runsUnderAnotherPhp($unit->name)) {
            $outcome->ran += $unit->ended + array_fill_keys(array_map(fn(string $path): string => substr($path, strlen($this->tree) + 1), $unit->skippedFiles), true);
        }
        $add = static function (GateFailure $failure) use ($outcome): void {
            if (!self::holds($outcome, $failure->test ?? $failure->name)) {
                $outcome->failures[] = $failure;
            }
        };
        foreach (self::named($unit) as $id => $message) {
            $add($this->testFailure($unit, (string) $id, $message));
        }
        if (!$unit->finished) {
            // The test it was in ended it. Without one, a process of one file is ended by its class.
            $culprit = $unit->running !== '' ? $unit->running : (count($unit->files) === 1 ? self::classOf($unit->files[0]) : null);
            if ($culprit !== null && !GateTools::runsUnderAnotherPhp($unit->name)) {
                $add($this->testFailure($unit, $culprit, self::end($unit), $unit->cut !== null));
            }
        }
        $unnamed = GateTools::runsUnderAnotherPhp($unit->name) ? !$unit->finished || self::skippedAll($unit) : false;
        if ($asked === null && ($unnamed || self::failsUnnamed($unit) || ($unit->finished && $unit->cut !== null))) {
            $add($this->processFailure($unit));
        }
    }

    /** A process that failed in a way that is no test's. */
    private function processFailure(GateUnit $unit): GateFailure
    {
        $name = $unit->name;
        $files = $unit->files;
        $ids = $unit->ids;

        return new GateFailure(
            $name,
            self::skippedAll($unit) ? GateTools::skippedAllBecause($name) : self::end($unit),
            static function (GateCheck $on) use ($name, $files, $ids): ?GateUnit {
                if (GateTools::runsUnderAnotherPhp($name)) {
                    return $on->tools->underAnotherPhp($name, $on->tests->files());
                }
                $there = array_values(array_filter($files, static fn(string $file): bool => is_file($on->tree . '/' . $file)));

                return $there === [] ? null : $on->tests->unit($name, $there, 60, $ids);
            },
            files: $files,
            limited: $unit->cut !== null,
            allRan: $unit->finished,
        );
    }

    /** A test or a class that failed in a process, or that the process ended in. */
    private function testFailure(GateUnit $unit, string $id, string $message, bool $limited = false): GateFailure
    {
        $file = GateTests::fileOf($id);
        $alone = str_contains($id, '::') && preg_match(GateTests::UNFILTERABLE, $id) !== 1 ? [$id] : [];
        $name = $unit->name;
        $again = GateTools::runsUnderAnotherPhp($name)
            ? static fn(GateCheck $on): ?GateUnit => $on->tools->underAnotherPhp($name, $on->tests->files(), $alone)
            : static fn(GateCheck $on): ?GateUnit => is_file($on->tree . '/' . $file) ? $on->tests->unit($id, [$file], 60, $alone) : null;

        return new GateFailure($id, $message, $again, $id, files: [$file], limited: $limited);
    }

    private function judgeTool(GateUnit $unit, GateOutcome $outcome): void
    {
        $findings = $this->tools->findings($unit);
        $tool = $unit->name;
        $again = static function (GateCheck $on) use ($tool, $unit): ?GateUnit {
            $there = array_values(array_filter($unit->scripts, static fn(string $file): bool => is_file($on->tree . '/' . $file)));

            return $unit->repeat !== null ? ($unit->repeat)($on->tools) : match ($tool) {
                GateTools::PHPSTAN => $on->tools->phpstan(),
                GateTools::ESLINT => $on->tools->eslint(),
                GateTools::STYLELINT => $on->tools->stylelint(),
                default => $there === [] ? null : $on->tools->vitestOn($there, $unit->slots, $unit->shared),
            };
        };
        $add = static function (GateFailure $failure) use ($outcome): void {
            if (!self::holds($outcome, $failure->name)) {
                $outcome->failures[] = $failure;
            }
        };
        if ($findings->broken !== null && ($findings->problems === [] || $tool === GateTools::VITEST)) {
            // Two processes of one tool can break, and each is asked.
            $outcome->failures[] = new GateFailure($tool, $unit->cut ?? $findings->broken, $again, tool: $tool, limited: $unit->cut !== null, starved: $findings->starved);
        }
        if ($findings->problems === []) {
            return;
        }
        if ($tool === GateTools::VITEST) {
            foreach (array_keys($findings->problems) as $problem) {
                $add($this->vitestFailure($unit, (string) $problem, isset($findings->late[$problem])));
            }

            return;
        }
        $problems = array_map(strval(...), array_keys($findings->problems));
        $add(new GateFailure(
            $tool . ': ' . count($problems) . (count($problems) === 1 ? ' problem' : ' problems'),
            implode("\n", $problems),
            $again,
            tool: $tool,
            problems: $findings->problems,
            placed: $findings->placed,
        ));
    }

    private function vitestFailure(GateUnit $unit, string $problem, bool $late): GateFailure
    {
        $file = GateTools::vitestFileOf($problem);

        return new GateFailure(
            $problem,
            $unit->tail(60),
            static fn(GateCheck $on): ?GateUnit => is_file($on->tree . '/' . $file) ? $on->tools->vitestOn([$file]) : null,
            tool: GateTools::VITEST,
            problems: [$problem => 1],
            files: [$file],
            limited: $late,
        );
    }

    /** The class a test file holds, as PHPUnit names it. */
    private static function classOf(string $file): string
    {
        return 'Tests\\' . str_replace('/', '\\', substr($file, strlen('tests/'), -strlen('.php')));
    }

    /** @return list<string> the test files that read the whole tree, which every check runs */
    public static function repositoryWide(): array
    {
        $files = [];
        foreach (file(__DIR__ . '/repository-wide.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (!str_starts_with($line, '#')) {
                $files[] = trim($line);
            }
        }

        return $files;
    }

    /** @param array<string,mixed> $details */
    private function say(string $phase, array $details): void
    {
        if ($this->progress !== null) {
            ($this->progress)($phase, $details);
        }
    }
}

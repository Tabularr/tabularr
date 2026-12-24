<?php

declare(strict_types=1);

/** One program of a run: a group of tests, or a tool. */
final class GateUnit
{
    /**
     * The tiers, in the order they start. The quick part is every fast class, the JavaScript tests,
     * the linters, and the list of tests, which find half of what rejects a branch in a minute or
     * two. PHPStan and the slow classes that fail most often follow, and with the quick part they
     * are the first phase. The rest is the longest first.
     */
    public const int QUICK = 0;
    public const int FIRST = 1;
    public const int REST = 2;

    /** A tool says nothing until it is done. PHPStan takes 67 s without its cache, and alone. */
    public const float LIMIT_SECONDS = 600.0;

    /** What Windows ends a program with that it had no memory or desktop to start. */
    private const array NOT_RUN = [0xC0000017, 0xC000009A, 0xC000012D, 0xC0000142];

    /** @var list<array{id: string, kind: string, message: string}> */
    public array $defects = [];
    public ?int $exit = null;
    public float $seconds = 0.0;
    /** The processor seconds of it and of everything it started, or null when the system did not say. */
    public ?float $processor = null;
    public bool $finished = false;
    /** Why it could not be run to its end, when that was not its own doing. */
    public ?string $cut = null;
    /** Whether the gate ended it at its limit. */
    public bool $hung = false;
    public string $running = '';
    public int $tests = 0;
    public int $skipped = 0;
    /** @var array<string,float> */
    public array $classes = [];
    /** @var array<string,true> the tests that ended */
    public array $ended = [];
    /** @var array<string,true> the tests that skipped */
    public array $skips = [];
    /** @var list<string> the test files PHPUnit skipped whole */
    public array $skippedFiles = [];

    /**
     * @param list<string> $command
     * @param list<string> $files the test files a PHPUnit unit runs, relative to the tree
     * @param list<string> $ids the tests of them it runs, or none for all
     * @param array<string,string> $environment
     * @param (Closure(GateUnit): void)|null $whenDone
     */
    public function __construct(
        public readonly string $name,
        public readonly array $command,
        public readonly string $work,
        public readonly array $files = [],
        public readonly float $expected = 1.0,
        public readonly int $slots = 1,
        public readonly array $environment = [],
        /** How long it may go without a sign of life. A test process gives one with each test. */
        public readonly float $limit = self::LIMIT_SECONDS,
        public readonly ?Closure $whenDone = null,
        /** The output of a tool that writes its report to stdout, apart from its errors. */
        public readonly bool $splitOutput = false,
        public readonly array $ids = [],
        /** @var list<string> the JavaScript test files it runs */
        public readonly array $scripts = [],
        /** Whether its JavaScript tests share processes. */
        public readonly bool $shared = false,
        /** What starts before it: every unit of a lower tier that has room. */
        public readonly int $tier = self::REST,
        /** Whether it runs one slow class, or a part of one. */
        public readonly bool $slow = false,
        /** @var (Closure(GateTools): ?GateUnit)|null builds it again for a tree, when it does not run on the whole one */
        public readonly ?Closure $repeat = null,
        /** What starts before the others of its tier: the higher number. For a test it is how often its classes rejected a landing. */
        public readonly int $rank = 0,
    ) {}

    /** Removes what a run of it left that was ended, so the next run is judged by its own. */
    public function clear(): void
    {
        foreach ([$this->work . '/report.jsonl', $this->work . '/vitest.json', $this->work . '/tests.xml'] as $path) {
            for ($try = 0; is_file($path) && !@unlink($path); $try++) {
                // Windows keeps a file of an ended process for an instant.
                if ($try >= 100) {
                    throw new GateRefusal('could not remove ' . $path . '.');
                }
                usleep(50_000);
                clearstatcache(true, $path);
            }
        }
    }

    public function isTests(): bool
    {
        return $this->files !== [];
    }

    public function output(): string
    {
        return $this->work . '/output.txt';
    }

    /** How much a test process has reported. A handle knows the size of a file that is still written. */
    public function reported(): int
    {
        $report = $this->isTests() ? @fopen($this->work . '/report.jsonl', 'r') : false;
        if ($report === false) {
            return 0;
        }
        $size = (int) (fstat($report)['size'] ?? 0);
        fclose($report);

        return $size;
    }

    /** The last lines of what it printed. */
    public function tail(int $lines = 30): string
    {
        $text = (string) @file_get_contents($this->output()) . ($this->splitOutput ? (string) @file_get_contents($this->work . '/errors.txt') : '');
        $text = (string) preg_replace('/\e\[[0-9;]*m/', '', $text);

        return implode("\n", array_slice(preg_split('/\R/', rtrim($text)) ?: [], -$lines));
    }

    /** Reads what a PHPUnit process reported. */
    public function readReport(): void
    {
        $started = [];
        foreach (is_file($this->work . '/report.jsonl') ? file($this->work . '/report.jsonl', FILE_IGNORE_NEW_LINES) ?: [] : [] as $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry)) {
                continue;
            }
            $id = is_string($entry[1] ?? null) ? $entry[1] : '';
            switch ($entry[0] ?? '') {
                case 's':
                    $started[$id] = true;
                    break;
                case 'e':
                    unset($started[$id]);
                    $this->ended[$id] = true;
                    $this->tests++;
                    break;
                case 'k':
                    unset($started[$id]);
                    $this->ended[$id] = true;
                    $this->skips[$id] = true;
                    $this->skipped++;
                    break;
                case 'x':
                    $this->defects[] = ['id' => $id, 'kind' => (string) ($entry[2] ?? ''), 'message' => (string) ($entry[3] ?? '')];
                    break;
                case 'c':
                    $this->classes[str_replace('\\', '/', $id)] = (float) ($entry[2] ?? 0);
                    break;
                case 'g':
                    $this->skippedFiles[] = str_replace('\\', '/', $id);
                    break;
                case 'z':
                    $this->finished = true;
            }
        }
        $this->running = (string) (array_key_last($started) ?? '');
    }

    /** Takes the end of its process. */
    public function close(int $exit, float $seconds, ?float $processor = null): void
    {
        $this->exit = $exit;
        $this->seconds = $seconds;
        $this->processor = $processor;
        if ($this->isTests()) {
            $this->readReport();
        }
        if (in_array($exit & 0xFFFFFFFF, self::NOT_RUN, true)) {
            $this->cut ??= sprintf('Windows could not run it, exit code 0x%08X.', $exit & 0xFFFFFFFF);
        }
    }
}

/**
 * Runs units side by side, at most `$slots` at once, the lowest tier first, and in it the highest rank and then the longest.
 *
 * `$room` is asked before a start for how many may run now, and units wait while it says none.
 */
final class GateRunner
{
    /** @var list<GateUnit> */
    private array $waiting = [];

    /** @var array<int,array{unit: GateUnit, process: GateProcess, size: int, moved: float}> */
    private array $running = [];

    /** @var list<GateUnit> */
    public array $done = [];

    private int $next = 0;
    /** The last tier that still starts, once {@see finishOnly()} named one. */
    private int $last = GateUnit::REST;

    private readonly GateClock $clock;
    private float $looked = 0.0;

    /**
     * @param (Closure(self): void)|null $progress called about once a second
     * @param (Closure(): int)|null $room
     */
    public function __construct(
        private readonly string $tree,
        private readonly int $slots,
        private readonly ?Closure $progress = null,
        private readonly ?Closure $room = null,
    ) {
        $this->clock = new GateClock();
    }

    public function add(GateUnit ...$units): void
    {
        array_push($this->waiting, ...array_values($units));
        usort($this->waiting, static fn(GateUnit $a, GateUnit $b): int => [$a->tier, $b->rank, $b->expected] <=> [$b->tier, $a->rank, $a->expected]);
    }

    /** @param (Closure(): bool)|null $ends called with each turn of the loop, and ends the run when it says so */
    public function run(?Closure $ends = null): void
    {
        $said = microtime(true);
        while ($this->step()) {
            if ($ends !== null && $ends()) {
                return;
            }
            if ($this->progress !== null && microtime(true) - $said >= 1.0) {
                ($this->progress)($this);
                $said = microtime(true);
            }
            usleep(20_000);
        }
    }

    /** Takes what has ended, starts what has room, and says whether anything is left. */
    public function step(): bool
    {
        if ($this->waiting === [] && $this->running === []) {
            return false;
        }
        $this->collect();
        $this->fill($this->room === null ? $this->slots : min($this->slots, ($this->room)()));

        return true;
    }

    /** Ends everything that runs and forgets what waits. */
    public function stop(): void
    {
        GateProcess::killAll(array_values(array_column($this->running, 'process')));
        $this->running = [];
        $this->waiting = [];
    }

    /** Ends everything that runs, which then waits to start again. */
    public function halt(): void
    {
        $ended = $this->running();
        $waiting = $this->waiting;
        $this->stop();
        foreach ($ended as $unit) {
            $unit->clear();
        }
        $this->add(...$waiting, ...$ended);
    }

    /** Starts nothing any more of a tier after this one, though it still counts as waiting. */
    public function finishOnly(int $tier): void
    {
        $this->last = $tier;
    }

    /** @return list<GateUnit> */
    public function running(): array
    {
        return array_column($this->running, 'unit');
    }

    /** How many processes run. */
    public function taken(): int
    {
        return array_sum(array_map(static fn(GateUnit $unit): int => $unit->slots, $this->running()));
    }

    /** @return list<GateUnit> */
    public function waiting(): array
    {
        return $this->waiting;
    }

    /** @return array{waiting: int, running: list<string>, done: int} */
    public function state(): array
    {
        return [
            'waiting' => count($this->waiting),
            'running' => array_values(array_map(static fn(array $entry): string => $entry['unit']->name, $this->running)),
            'done' => count($this->done),
        ];
    }

    private function fill(int $slots): void
    {
        $free = $slots - $this->taken();
        foreach ($this->waiting as $index => $unit) {
            // One that waits for room gets it before what comes after it.
            if ($unit->tier > $this->last || $free <= 0 || ($unit->slots > $free && $this->running !== [])) {
                return;
            }
            unset($this->waiting[$index]);
            $this->waiting = array_values($this->waiting);
            @mkdir($unit->work, 0777, true);
            $this->running[$this->next++] = [
                'unit' => $unit,
                'process' => GateProcess::start(
                    $unit->command,
                    $this->tree,
                    $unit->output(),
                    $unit->environment,
                    $unit->splitOutput ? $unit->work . '/errors.txt' : null,
                ),
                'size' => 0,
                'moved' => $this->clock->tick(),
            ];
            $this->fill($slots);

            return;
        }
    }

    private function collect(): void
    {
        $now = $this->clock->tick();
        $look = $now - $this->looked >= 1.0;
        if ($look) {
            $this->looked = $now;
        }
        foreach ($this->running as $key => ['unit' => $unit, 'process' => $process]) {
            $exit = $process->exit();
            if ($exit === null && $look) {
                $size = $unit->reported();
                if ($size !== $this->running[$key]['size']) {
                    $this->running[$key]['size'] = $size;
                    $this->running[$key]['moved'] = $now;
                } elseif ($now - $this->running[$key]['moved'] > $unit->limit * ($size === 0 && $unit->isTests() ? 2 : 1)) {
                    // PHPUnit loads the files of a process before its first test.
                    $process->kill();
                    $exit = $process->exit();
                    $unit->hung = true;
                    $unit->cut = 'The gate ended it, because ' . ($unit->isTests() ? 'no test started or ended for ' : 'it did not end within ') . gate_seconds($unit->limit) . '.';
                }
            }
            if ($exit === null) {
                continue;
            }
            unset($this->running[$key]);
            $unit->close($exit, $process->seconds(), $process->processor());
            $this->done[] = $unit;
            if ($unit->whenDone !== null) {
                ($unit->whenDone)($unit);
            }
        }
    }
}

/** Builds the PHPUnit processes of a run. */
final class GateTests
{
    /** A class this long or longer runs in a process of its own. */
    public const float SLOW_SECONDS = 1.0;
    public const string LIST = 'list of tests';
    private const string TIMES = 'quiet-times.json';
    /** A changed class that took less than this before may be a fast one now, so it is measured in a group. */
    private const float GROUPED_SECONDS = 3.0;
    /** What a class counts as at most while it is being measured. */
    private const float MEASURED_SECONDS = 0.9;
    /** What a process of its own takes to load the source, at most. A group loads it once for all. */
    private const float LOADING_SECONDS = 2.0;
    /** A class shorter than this says little of how slow a run was. */
    private const float TELLING_SECONDS = 0.1;
    /** The part of the classes that a run slowed by no more than its slowness. */
    private const float SLOWED_LESS = 0.95;
    /** A test id that a file of ids, one on a line, does not hold. */
    public const string UNFILTERABLE = '/[\r\n]|^\s|\s$/';
    /** A class longer than this is split over several processes. */
    private const float SPLIT_SECONDS = 40.0;
    private const float SPLIT_INTO_SECONDS = 25.0;
    /** How many tests of a first run wait for another process to finish, at most. */
    private const int FAST_GROUPS = 40;
    /** In how many processes the guards among them run, before the others. */
    private const int GUARD_GROUPS = 10;
    private const string WALKS = '/RecursiveDirectoryIterator|\bls-files\b|\bglob\(|\bscandir\(/';
    /** The longest single test takes about 25 s alone, and more beside the rest of a landing. */
    private const float QUIET_SECONDS = 300.0;
    /** Compiled PHP older than this is emptied at the start of a landing or a check, so a tree's copy holds only what its recent runs compiled. */
    public const int COMPILED_SECONDS = 7 * 86_400;
    /** Compiled PHP larger than this is emptied at the start of a landing or a check, because nothing else bounds it. */
    public const int COMPILED_BYTES = 300 * 1024 * 1024;
    /** The file in the folder of compiled PHP that holds the time it was last emptied, which OPcache passes by. */
    private const string COMPILED_STAMP = 'emptied-at';

    private int $count = 0;
    /** @var array<string,float> what each class takes on a quiet machine, or the least it took in the last run while it is measured */
    private array $times = [];
    /** @var array<string,float> the shortest run of each class that is being measured */
    private array $shortest = [];
    /** @var array<string,int>|null */
    private ?array $rejected = null;
    /** @var array<string,bool>|null the test files whose text walks folders or asks git for the tree */
    private ?array $walks = null;

    public function __construct(
        private readonly string $tree,
        private readonly string $work,
        private readonly string $state,
    ) {
        $kept = is_file($state . '/' . self::TIMES) ? self::TIMES : 'class-times.json';
        foreach (GateFile::read($state . '/' . $kept) as $file => $seconds) {
            if (is_array($seconds)) {
                $this->shortest[(string) $file] = self::number($seconds[1] ?? null);
                $seconds = $seconds[0] ?? null;
            }
            $this->times[(string) $file] = self::number($seconds);
        }
    }

    private static function number(mixed $value): float
    {
        return is_int($value) || is_float($value) ? (float) $value : 0.0;
    }

    /**
     * Every test file of the tree PHPUnit would run.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $files = [];
        $this->walks = [];
        foreach (['tests/Unit', 'tests/Integration'] as $folder) {
            if (!is_dir($this->tree . '/' . $folder)) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tree . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = str_replace('\\', '/', (string) $file);
                $text = str_ends_with($path, 'Test.php') ? (string) file_get_contents($path) : '';
                if ($text !== '' && preg_match('/^abstract class ' . basename($path, '.php') . '(?![A-Za-z0-9_])/m', $text) !== 1) {
                    $files[] = substr($path, strlen($this->tree) + 1);
                    $this->walks[end($files)] = preg_match(self::WALKS, $text) === 1;
                }
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Whether a class reads much of the tree or rejected a landing before, so that it runs early.
     *
     * It decides only the order.
     */
    public function isGuard(string $file): bool
    {
        if ($this->walks === null) {
            $this->files();
        }

        return ($this->walks[$file] ?? false) || isset($this->rejected()[$file]);
    }

    /**
     * Whether a class rejected one of the last landings. A check runs such a class however long it
     * takes, because what failed for one branch fails for the next one soonest.
     */
    public function rejectedLately(string $file): bool
    {
        return isset($this->rejected()[$file]);
    }

    /** @return array<string,int> the test files that rejected a landing lately, with how many each rejected */
    private function rejected(): array
    {
        if ($this->rejected === null) {
            $this->rejected = [];
            foreach (GateFile::tail($this->state . '/history.jsonl', 400) as $entry) {
                if (($entry['result'] ?? null) === 'rejected' && preg_match_all('/^Tests\\\\[\w\\\\]+/m', (string) ($entry['text'] ?? ''), $match) > 0) {
                    foreach (array_unique(array_map(self::fileOf(...), $match[0])) as $file) {
                        $this->rejected[$file] = ($this->rejected[$file] ?? 0) + 1;
                    }
                }
            }
        }

        return $this->rejected;
    }

    /** How long a class takes, or null when that is not known. One that is being measured counts as fast. */
    public function seconds(string $file): ?float
    {
        $seconds = $this->times[$file] ?? null;

        return isset($this->shortest[$file]) ? min($seconds ?? 0.0, self::MEASURED_SECONDS) : $seconds;
    }

    /**
     * Keeps how long each class of a passing run took.
     *
     * A kept time only falls, because load makes a class longer and never shorter. A class that is
     * new, or whose own test file changed, is measured. It takes no more than it took in this run,
     * and at least that divided by how slow the run was. It is fast once the first figure says so,
     * and slow once the second does in two runs after another. Until then the next runs measure it
     * too, in a group of fast ones. A run that skipped a test says nothing of the first.
     *
     * @param list<GateUnit> $units
     * @param array<string,string> $changed the paths the run is about
     */
    public function keepTimes(array $units, array $changed = []): void
    {
        $took = [];
        $left = [];
        $grouped = [];
        $skipped = [];
        foreach ($units as $unit) {
            if (!$unit->isTests() || GateTools::runsUnderAnotherPhp($unit->name)) {
                continue;
            }
            $grouped += count($unit->files) > 1 ? array_fill_keys($unit->files, true) : [];
            // A class that failed or did not end says nothing of how long it takes.
            $left += $unit->finished && ($unit->exit === 0 || $unit->defects !== []) ? [] : array_fill_keys($unit->files, true);
            foreach ($unit->defects as $defect) {
                $left[self::fileOf($defect['id'])] = true;
            }
            foreach (array_keys($unit->skips) as $id) {
                $skipped[self::fileOf((string) $id)] = true;
            }
            foreach ($unit->classes as $path => $seconds) {
                $file = substr($path, strlen($this->tree) + 1);
                $took[$file] = ($took[$file] ?? 0.0) + $seconds;
            }
        }
        $took = array_diff_key($took, $left);
        $slowness = $this->slowness(array_intersect_key($took, $grouped), $changed) ?? 1.0;
        $alone = $this->slowness(array_diff_key($took, $grouped), $changed) ?? $slowness;
        foreach ($took as $file => $seconds) {
            $known = $this->times[$file] ?? null;
            if ($known === null || isset($changed[$file]) || isset($this->shortest[$file])) {
                $least = isset($grouped[$file]) ? $seconds / $slowness : max(0.0, $seconds / $alone - self::LOADING_SECONDS);
                $this->measure($file, $least, $seconds, isset($skipped[$file]), isset($changed[$file]));
            } elseif (!isset($skipped[$file])) {
                $this->times[$file] = min($known, $seconds);
            }
        }
        $kept = [];
        foreach ($this->times as $file => $seconds) {
            $kept[$file] = isset($this->shortest[$file]) ? [round($seconds, 4), round($this->shortest[$file], 4)] : round($seconds, 4);
        }
        ksort($kept);
        GateFile::write($this->state . '/' . self::TIMES, $kept);
    }

    /**
     * Takes one run of a class that is new, changed, or being measured.
     *
     * @param float $least what the class takes at least
     * @param float $took what it took
     * @param bool $skipped whether it skipped a test, so that it may take more
     */
    private function measure(string $file, float $least, float $took, bool $skipped, bool $changed): void
    {
        $known = $this->times[$file] ?? null;
        $shortest = $this->shortest[$file] ?? null;
        $measuring = $shortest !== null && !$changed;
        unset($this->shortest[$file]);
        $most = min($skipped ? INF : $took, $measuring ? $shortest : INF);
        $least = min($least, $most);
        $wasSlow = $shortest === null && $known !== null && $known >= self::SLOW_SECONDS;
        if ($most < self::SLOW_SECONDS) {
            $this->times[$file] = min($known ?? $most, $most);
        } elseif ($least >= self::SLOW_SECONDS && $wasSlow) {
            $this->times[$file] = max($least, min($known, $most));
        } elseif ($least >= self::SLOW_SECONDS && $measuring && $known >= self::SLOW_SECONDS) {
            $this->times[$file] = min($least, $known);
        } elseif ($wasSlow && $known >= self::GROUPED_SECONDS) {
            $this->times[$file] = min($known, $most);
        } else {
            $this->times[$file] = $least;
            $this->shortest[$file] = is_finite($most) ? $most : max($took, self::SLOW_SECONDS);
        }
    }

    /**
     * How many times its kept time a run made a class take at most, or null when too few classes say.
     *
     * Load slows a class that starts processes or uses a database much more than it slows most, so
     * this is what nearly every class stayed under.
     *
     * @param array<string,float> $took
     * @param array<string,string> $changed
     */
    private function slowness(array $took, array $changed): ?float
    {
        $ratios = [];
        foreach ($took as $file => $seconds) {
            $known = $this->times[$file] ?? 0.0;
            if ($known >= self::TELLING_SECONDS && !isset($changed[$file]) && !isset($this->shortest[$file])) {
                $ratios[] = $seconds / $known;
            }
        }
        sort($ratios);

        // A few classes say nothing of the machine.
        return count($ratios) < 20 ? null : max(1.0, $ratios[(int) (count($ratios) * self::SLOWED_LESS)]);
    }

    /** The test file a test id or a class name belongs to. */
    public static function fileOf(string $id): string
    {
        return 'tests/' . str_replace('\\', '/', substr(explode('::', $id, 2)[0], strlen('Tests\\'))) . '.php';
    }

    /** How long a class is expected to take in a run. */
    private function expected(string $file): float
    {
        $seconds = $this->times[$file] ?? 0.1;

        return isset($this->shortest[$file]) ? sqrt(max(0.05, $seconds) * $this->shortest[$file]) : $seconds;
    }

    /**
     * The fast classes as processes, those of the guards and of what changed first.
     *
     * All of them are in the quick part, because together they take less than some slow classes do.
     *
     * @param list<string> $files
     * @param array<string,string> $changed
     * @param int|null $groups how many processes the guards run in, and the rest too, or null for a landing's
     * @return list<GateUnit>
     */
    public function fast(array $files, array $changed = [], ?int $groups = null): array
    {
        $guards = array_values(array_filter($files, fn(string $file): bool => isset($changed[$file]) || $this->isGuard($file)));
        $first = $this->groups($guards, $groups ?? self::GUARD_GROUPS, 'fast guards', GateUnit::QUICK, 1);

        return [...$first, ...$this->groups(array_values(array_diff($files, $guards)), $groups ?? self::FAST_GROUPS - count($first), tier: GateUnit::QUICK)];
    }

    /**
     * Fast classes in groups of about the same length, each one process.
     *
     * The classes that rejected most landings come first in their group.
     *
     * @param list<string> $files
     * @return list<GateUnit>
     */
    public function groups(array $files, int $groups = self::FAST_GROUPS, string $name = 'fast tests', int $tier = GateUnit::REST, int $rank = 0): array
    {
        usort($files, fn(string $a, string $b): int => [$this->rejected()[$b] ?? 0, $this->expected($b)] <=> [$this->rejected()[$a] ?? 0, $this->expected($a)]);
        $groups = max(1, min($groups, count($files)));
        $lists = array_fill(0, $groups, []);
        $lengths = array_fill(0, $groups, 0.0);
        foreach ($files as $file) {
            $shortest = (int) array_search(min($lengths), $lengths, true);
            $lists[$shortest][] = $file;
            $lengths[$shortest] += $this->expected($file) + 0.03;
        }
        $units = [];
        foreach ($lists as $index => $list) {
            if ($list !== []) {
                $units[] = $this->unit($name . ' ' . ($index + 1), $list, $lengths[$index] + 0.4, cached: true, tier: $tier, rank: $rank);
            }
        }

        return $units;
    }

    /**
     * One slow class as one process or split over several.
     *
     * @param list<string> $ids the class's tests, when they are known
     * @return list<GateUnit>
     */
    public function slow(string $file, array $ids, int $tier = GateUnit::REST): array
    {
        $seconds = $this->times[$file] ?? 5.0;
        $name = basename($file, '.php');
        $rank = $this->rejected()[$file] ?? 0;
        $source = (string) file_get_contents($this->tree . '/' . $file);
        $parts = $seconds > self::SPLIT_SECONDS && count($ids) > 1 && !str_contains($source, '#[Depends') && !str_contains($source, '@depends')
            ? min(count($ids), (int) ceil($seconds / self::SPLIT_INTO_SECONDS))
            : 1;
        if ($parts === 1) {
            return [$this->unit($name, [$file], $seconds, tier: $tier, slow: true, rank: $rank)];
        }
        $units = [];
        for ($part = 0; $part < $parts; $part++) {
            $mine = [];
            foreach ($ids as $index => $id) {
                if ($index % $parts === $part) {
                    $mine[] = $id;
                }
            }
            $units[] = $this->unit($name . ' (' . ($part + 1) . ' of ' . $parts . ')', [$file], $seconds / $parts, $mine, tier: $tier, slow: true, rank: $rank);
        }

        return $units;
    }

    /**
     * One PHPUnit process over test files, or over the tests of them named.
     *
     * @param list<string> $files
     * @param list<string> $ids
     */
    public function unit(string $name, array $files, float $expected, array $ids = [], bool $cached = false, int $tier = GateUnit::REST, bool $slow = false, int $rank = 0): GateUnit
    {
        $work = $this->work . '/unit-' . (++$this->count);
        @mkdir($work, 0777, true);
        $this->writePaths($work . '/files.txt', $files);
        $command = [
            PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/record/prepend.php', ...($cached ? $this->compiled() : []), 'vendor/bin/phpunit',
            '--extension', 'GateReport', '--no-progress', '--colors=never', '--cache-directory', $work . '/cache',
            '--fail-on-risky', '--fail-on-deprecation', '--fail-on-incomplete',
            '--test-files-file', $work . '/files.txt',
        ];
        if ($ids !== []) {
            file_put_contents($work . '/ids.txt', implode("\n", $ids) . "\n");
            array_push($command, '--test-id-filter-file', $work . '/ids.txt');
        }
        $environment = [
            'TABULARR_GATE_REPORT' => $work . '/report.jsonl',
            'TABULARR_QUEUED_RUN' => '1',
            'XDEBUG_MODE' => 'off',
        ];

        return new GateUnit(
            $name,
            $command,
            $work,
            $files,
            $expected,
            environment: $environment,
            limit: $this->quietLimit(),
            ids: $ids,
            tier: $tier,
            slow: $slow,
            rank: $rank,
        );
    }

    /** @param list<string> $files */
    private function writePaths(string $path, array $files): void
    {
        file_put_contents($path, implode("\n", array_map(fn(string $file): string => str_replace('/', DIRECTORY_SEPARATOR, $this->tree . '/' . $file), $files)) . "\n");
    }

    /** A test of the gate sets its own in `limits.json`. */
    private function quietLimit(): float
    {
        $limit = GateFile::read($this->state . '/limits.json')['quiet'] ?? null;

        return is_int($limit) || is_float($limit) ? (float) $limit : self::QUIET_SECONDS;
    }

    /**
     * Keeps compiled PHP on disk for processes that load most of the source, which saves a sixth of their time.
     *
     * Each process loads the compiled files into shared memory of its own, named by a cache ID no
     * other process has, so two processes never share one. With the file cache alone PHP keeps a
     * loaded copy of a file for every include until the process ends, about 32 KB for each include
     * of a view that calls functions, and a class that draws a view thousands of times then runs
     * out of memory among the fast classes while it passes alone. The memory is sized for a group:
     * one of 97 classes filled PHP's default 128 MB and 8 MB of strings with 4,713 files, and a full
     * segment caches nothing more, so each file after it was kept for every include again.
     *
     * @return list<string>
     */
    private function compiled(): array
    {
        $folder = self::makeCompiledFolder($this->tree);

        return is_dir($folder) && extension_loaded('Zend OPcache') ? [
            '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_cache=' . $folder, '-d', 'opcache.file_cache_only=0',
            '-d', 'opcache.cache_id=gate-' . bin2hex(random_bytes(6)), '-d', 'opcache.memory_consumption=384',
            '-d', 'opcache.interned_strings_buffer=32', '-d', 'opcache.max_accelerated_files=20000', '-d', 'opcache.validate_timestamps=1',
            '-d', 'opcache.revalidate_freq=0', '-d', 'opcache.jit=disable',
        ] : [];
    }

    /** Where the test processes of a tree keep their compiled PHP, which later processes of the tree read. */
    public static function compiledFolder(string $tree): string
    {
        return rtrim(str_replace('\\', '/', $tree), '/') . '/var/local/opcache';
    }

    /**
     * Empties the tree's compiled PHP when it was last emptied over a week ago or holds more than
     * its limit, and says why, or returns null when it is kept.
     *
     * OPcache adds a file for each source file a test process compiles and never removes one, so
     * the folder grows with every version of the source a tree has run. A folder without the
     * stamp of its last emptying is of unknown age and is emptied, which also starts its week. A
     * file another process still holds stays, and OPcache compiles again what it misses.
     */
    public static function boundCompiled(string $tree, ?int $now = null, int $limit = self::COMPILED_BYTES): ?string
    {
        $now ??= time();
        $folder = self::compiledFolder($tree);
        $stamp = $folder . '/' . self::COMPILED_STAMP;
        if (!is_dir($folder)) {
            // Made only by the first test process that needs it, because a landing's tree may not
            // be checked out yet, and the gate refuses a folder in the place of its worktree.
            return null;
        }
        $emptied = is_file($stamp) ? trim((string) @file_get_contents($stamp)) : '';
        $bytes = self::bytesIn($folder);
        if ($emptied === '' || !ctype_digit($emptied)) {
            $why = 'it had no record of when it was last emptied';
        } elseif ($now - (int) $emptied > self::COMPILED_SECONDS) {
            $why = 'it was older than ' . intdiv(self::COMPILED_SECONDS, 86_400) . ' days';
        } elseif ($bytes > $limit) {
            $why = 'it was larger than ' . self::megabytes($limit);
        } else {
            return null;
        }
        foreach (scandir($folder) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                GateFile::removeTree($folder . '/' . $name);
            }
        }
        @file_put_contents($stamp, (string) $now);

        return 'emptied the compiled PHP in ' . $folder . ', ' . self::megabytes($bytes) . ', because ' . $why . '.';
    }

    /** Makes the tree's folder of compiled PHP when it is missing, with the stamp that starts its week, and returns it. */
    public static function makeCompiledFolder(string $tree, ?int $now = null): string
    {
        $folder = self::compiledFolder($tree);
        if (!is_dir($folder) && @mkdir($folder, 0777, true)) {
            @file_put_contents($folder . '/' . self::COMPILED_STAMP, (string) ($now ?? time()));
        }

        return $folder;
    }

    /** The bytes of the files under a folder, which a file that goes while it is read leaves out. */
    private static function bytesIn(string $folder): int
    {
        $bytes = 0;
        foreach (scandir($folder) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $folder . '/' . $name;
            $bytes += is_dir($path) && !is_link($path) ? self::bytesIn($path) : (int) @filesize($path);
        }

        return $bytes;
    }

    private static function megabytes(int $bytes): string
    {
        return round($bytes / 1024 / 1024) . ' MB';
    }

    /**
     * Lists the tests of the tree by file, with PHPUnit's own discovery.
     *
     * @param list<string>|null $only the test files to list, or null for all of them
     */
    public function lister(?Closure $whenDone, ?array $only = null): GateUnit
    {
        $work = $this->work . '/list';
        @unlink($work . '/tests.xml');
        if ($only !== null) {
            @mkdir($work, 0777, true);
            $this->writePaths($work . '/files.txt', $only);
        }

        return new GateUnit(
            self::LIST,
            [PHP_BINARY, 'vendor/bin/phpunit', '--list-tests-xml', $work . '/tests.xml', ...($only === null ? [] : ['--test-files-file', $work . '/files.txt'])],
            $work,
            expected: 100,
            environment: ['XDEBUG_MODE' => 'off', 'TABULARR_QUEUED_RUN' => '1'],
            whenDone: $whenDone,
            tier: GateUnit::QUICK,
            // Every slow class waits for it.
            rank: PHP_INT_MAX,
        );
    }

    /**
     * Reads what `lister()` wrote.
     *
     * @return array<string,list<string>> test ids by file
     */
    public function listed(): array
    {
        $tests = [];
        $file = '';
        $list = @fopen($this->work . '/list/tests.xml', 'r');
        while ($list !== false && ($line = fgets($list)) !== false) {
            if (preg_match('/<testClass name="[^"]*" file="([^"]*)"/', $line, $match) === 1) {
                $file = substr(str_replace('\\', '/', self::decode($match[1])), strlen($this->tree) + 1);
            } elseif (preg_match('/<testMethod id="([^"]*)"/', $line, $match) === 1) {
                $tests[$file][] = self::decode($match[1]);
            }
        }

        return $tests;
    }

    private static function decode(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_XML1);
    }
}

<?php

declare(strict_types=1);

/** One of the gate's own worktrees, with the dependencies of the commit it is on. */
final class GateTree
{
    private const string RECORD = 'var/local/gate-dependencies.json';
    private const array INSTALLERS = [
        'composer' => ['args' => ['install', '--no-interaction', '--no-progress', '--quiet'], 'inputs' => ['composer.json', 'composer.lock', 'tools/patches'], 'marker' => 'composer.lock', 'installed' => 'vendor/autoload.php'],
        'npm' => ['args' => ['ci', '--no-audit', '--no-fund', '--silent'], 'inputs' => ['package.json', 'package-lock.json', 'tools/lint/package.json', 'tools/lint/package-lock.json'], 'marker' => 'package-lock.json', 'installed' => 'node_modules/.package-lock.json'],
    ];

    public function __construct(private readonly GateRepository $repository, public readonly string $path) {}

    /**
     * Puts the worktree on a commit, whatever an ended run left in it.
     */
    public function checkOut(string $commit): void
    {
        $this->make($commit);
        $gitDirectory = GateGit::out($this->path, ['rev-parse', '--absolute-git-dir']);
        foreach (['index.lock', 'HEAD.lock'] as $lock) {
            @unlink($gitDirectory . '/' . $lock);
        }
        GateGit::out($this->path, ['checkout', '-q', '-f', '--detach', $commit]);
        GateGit::out($this->path, ['clean', '-fdq']);
        $this->install($commit);
    }

    private function make(string $commit): void
    {
        $listed = GateGit::out($this->repository->common, ['worktree', 'list', '--porcelain']);
        $known = false;
        foreach (preg_split('/\R/', $listed) ?: [] as $line) {
            $known = $known || (str_starts_with($line, 'worktree ') && strcasecmp(str_replace('\\', '/', substr($line, 9)), $this->path) === 0);
        }
        if ($known && is_file($this->path . '/.git')) {
            return;
        }
        if ($known) {
            GateGit::run($this->repository->common, ['worktree', 'unlock', $this->path]);
            GateGit::run($this->repository->common, ['worktree', 'prune']);
        } elseif (file_exists($this->path)) {
            throw new GateRefusal($this->path . ' exists and is no worktree of this repository. The gate tests there, so move it away.');
        }
        echo 'gate: creating ' . $this->path . ", which installs its own dependencies once.\n";
        GateGit::out($this->repository->common, ['worktree', 'add', '--detach', '--lock', '--reason', 'the merge gate tests here', $this->path, $commit]);
    }

    private function install(string $commit): void
    {
        $record = GateFile::read($this->path . '/' . self::RECORD);
        foreach (self::INSTALLERS as $tool => $how) {
            if (!is_file($this->path . '/' . $how['marker'])) {
                continue;
            }
            $inputs = md5(GateGit::out($this->path, ['ls-tree', '-r', $commit, '--', ...$how['inputs']]));
            if (($record[$tool] ?? null) === $inputs && file_exists($this->path . '/' . $how['installed'])) {
                continue;
            }
            // Without its entry, an install that stops part way is repeated by the next run.
            unset($record[$tool], $record['classes']);
            @mkdir($this->path . '/var/local', 0777, true);
            GateFile::write($this->path . '/' . self::RECORD, $record);
            echo 'gate: installing ' . $tool . " dependencies.\n";
            $this->program([$tool, ...$how['args']]);
            $record[$tool] = $inputs;
            if ($tool === 'composer') {
                $record['classes'] = $this->classFiles($commit);
                GateCompiled::forget($this->path);
            }
            GateFile::write($this->path . '/' . self::RECORD, $record);
        }
        // An optimized class map lists file paths, so a file that came or went rebuilds it.
        $classes = $this->classFiles($commit);
        if (isset($record['composer']) && ($record['classes'] ?? null) !== $classes) {
            $this->program(['composer', 'dump-autoload', '--no-interaction', '--quiet']);
            $record['classes'] = $classes;
            GateFile::write($this->path . '/' . self::RECORD, $record);
        }
    }

    private function classFiles(string $commit): string
    {
        $paths = explode("\n", GateGit::out($this->path, ['ls-tree', '-r', '--name-only', $commit, '--', 'src', 'tests', 'site/src', 'presets/src', 'feedback/src']));

        return md5(implode("\n", array_filter($paths, static fn(string $path): bool => str_ends_with($path, '.php'))));
    }

    /** @param list<string> $command */
    private function program(array $command): void
    {
        $output = $this->path . '/var/local/' . $command[0] . '.txt';
        @mkdir(dirname($output), 0777, true);
        if (GateProcess::runToEnd($command, $this->path, $output, 900, ['XDEBUG_MODE' => 'off']) !== 0) {
            throw new GateRefusal(implode(' ', $command) . ' failed in ' . $this->path . ":\n" . substr((string) @file_get_contents($output), -2000));
        }
    }
}

/**
 * Lands one branch: builds the merge, tests it, and moves the target branch to it.
 */
final class GateLanding
{
    public const string WORKTREE = 'gate';
    private const string RECORD = 'landing.json';
    /** Names the landing `stop` ended last. */
    public const string STOPPED = 'stopped.json';
    /**
     * What a landing says of itself each second.
     *
     * It is not in the gate's folder itself. A program that watches a Git directory sees the files
     * of its folders, and starts a hundred git processes each time one of them changes.
     */
    public const string RUN = 'queue/run.json';
    /** How many processes a landing runs at once. */
    private const int PROCESSES = 20;
    /** What the tools found on the commits that landed. */
    private const string FINDINGS = 'findings.json';
    /** What the target branch fails, until a landing passes it. */
    private const string RED = 'red.json';
    /** What failed before it did so beside an older gate's load, and says nothing of a landing now. */
    private const string FLAKY_SINCE = '2026-11-24T15:59:00+00:00';
    /** A branch with this many failures of its own is rejected before the rest run again. */
    private const int ENOUGH = 3;

    /** @var array<string,mixed> */
    private array $run = [];
    private string $work = '';
    private ?GateMeter $meter = null;
    /** @var list<GateUnit> the processes that ran, which say what each part cost */
    private array $units = [];
    /** The checkout whose gate lands it, when that is not the target branch's own. */
    private ?string $gate = null;

    /**
     * @param array{branch: string, tip: string, message: string, no_verify: bool, docs_reviewed: list<string>, fewer_tests: int|null} $request
     * @param string $ticket the place in the line it lands from, which another process may hold
     */
    public function __construct(
        private readonly GateRepository $repository,
        private readonly array $request,
        private readonly string $ticket = '',
    ) {}

    /**
     * Builds the merge commit of a tip on a head without touching a working tree.
     *
     * When the head already holds a schema step number the tip's new steps take, the merge brings
     * a commit on the tip that renumbers them to the next free numbers, and its message names each
     * one, as {@see GateRenumber} describes. A clash it cannot renumber safely is rejected with the
     * reason. A section of the changelog that the merge holds twice is joined, as
     * {@see GateChangelog} describes.
     *
     * @return array{commit: string, tree: string, renumbered: list<string>, sections: list<string>}
     */
    public static function merge(GateRepository $repository, string $head, string $tip, string $message, bool $changelog, string $branch = ''): array
    {
        $renumbered = GateRenumber::merge($repository->common, $head, $tip, $branch === '' ? substr($tip, 0, 9) : $branch, $repository->target);
        if ($renumbered !== null) {
            $tree = $renumbered['tree'] ?? throw new GateRefusal('the renumbered merge has no tree.');
            $second = $renumbered['commit'];
            $renumbering = GateRenumber::lines($renumbered['renamed'], $renumbered['joined']);
            $message = self::withTrailers($message, $renumbering);
        } else {
            $merged = GateGit::run($repository->common, ['--attr-source=' . $head, 'merge-tree', '--write-tree', '--name-only', '--no-messages', $head, $tip]);
            $lines = preg_split('/\R/', trim($merged['out'])) ?: [];
            if ($merged['exit'] === 1) {
                throw new GateRefusal(
                    'it conflicts with ' . $repository->target . ' ' . substr($head, 0, 9) . " in\n  " . implode("\n  ", array_values(array_unique(array_filter(array_slice($lines, 1)))))
                    . "\nMerge " . $repository->target . ' into the branch and submit it again.',
                    GateRefusal::REJECTED,
                );
            }
            if ($merged['exit'] !== 0 || preg_match('/^[0-9a-f]{40,64}$/', $lines[0]) !== 1) {
                throw new GateRefusal('git merge-tree failed: ' . trim($merged['err'] . ' ' . $merged['out']));
            }
            $tree = $lines[0];
            $second = $tip;
            $renumbering = [];
        }
        ['tree' => $tree, 'sections' => $sections] = GateChangelog::inTree($repository->common, $tree);
        $message = self::withTrailers($message, array_map(static fn(string $section): string => 'Joined-section: ' . $section, $sections));
        if ($changelog && GateGit::run($repository->common, ['diff', '--quiet', $head, $tree, '--', 'CHANGELOG.md'])['exit'] === 0) {
            throw new GateRefusal(
                'it does not change CHANGELOG.md. Add its entry under [Unreleased] in the branch, or pass --no-verify when the change has '
                . 'nothing to tell a user. docs/VERSIONING.md has the rule.',
                GateRefusal::REJECTED,
            );
        }

        return ['commit' => GateGit::out($repository->common, ['commit-tree', $tree, '-p', $head, '-p', $second, '-F', '-'], [], $message . "\n"), 'tree' => $tree, 'renumbered' => $renumbering, 'sections' => $sections];
    }

    /**
     * A message with more trailer lines, in its trailer block when it has one.
     *
     * @param list<string> $lines
     */
    public static function withTrailers(string $message, array $lines): string
    {
        if ($lines === []) {
            return $message;
        }
        $paragraphs = explode("\n\n", rtrim($message));
        $last = explode("\n", end($paragraphs));
        $isTrailer = count($paragraphs) > 1 && array_all($last, static fn(string $line): bool => preg_match('/^[A-Z][\w-]*: /', $line) === 1);

        return rtrim($message) . ($isTrailer ? "\n" : "\n\n") . implode("\n", $lines);
    }

    /**
     * Runs the landing. The caller holds the turn.
     */
    public function land(): int
    {
        $began = microtime(true);
        $job = GateJob::enter();
        $this->meter = new GateMeter();
        $this->gate = GateCode::checkout($this->repository);
        if ($this->gate !== null) {
            echo 'gate: this landing runs the gate of ', $this->gate, ', and not the one of ', $this->repository->target, ".\n";
        }
        $this->run = [
            'branch' => $this->request['branch'],
            'tip' => $this->request['tip'],
            'pid' => getmypid(),
            'ticket' => $this->ticket,
            'job' => $job['name'],
            'priority' => $job['priority'],
            'started_at' => time(),
        ];
        self::repair($this->repository);
        $this->phase('preparing');
        self::prune($this->repository);
        $this->work = $this->repository->state('work') . '/' . date('Ymd-His') . '-' . getmypid();
        @mkdir($this->work, 0777, true);
        try {
            $outcome = $this->attempt();
        } catch (GateRefusal $refusal) {
            $this->settle($refusal->exit === GateRefusal::REJECTED ? 'rejected' : 'failed', $refusal->getMessage(), microtime(true) - $began, null);
            throw $refusal;
        } catch (Throwable $fault) {
            $text = 'the gate itself failed, so nothing is known about the branch. ' . $fault;
            $this->settle('failed', $text, microtime(true) - $began, null);
            throw new GateRefusal($text);
        }
        $landings = self::history($this->repository);
        $this->settle('landed', $outcome['summary'], microtime(true) - $began, $outcome['commit']);
        echo "\n", $outcome['summary'], "\n";
        $dearer = GateCost::says(GateFile::tail($this->repository->state('history.jsonl'), 1)[0] ?? [], $landings);
        echo $dearer === '' ? '' : 'gate: ' . $dearer . "\n";

        return 0;
    }

    /** @return array{summary: string, commit: string} */
    private function attempt(): array
    {
        $repository = $this->repository;
        $began = microtime(true);
        $head = $repository->head();
        $now = GateGit::commit($repository->common, 'refs/heads/' . $this->request['branch']);
        if ($now !== $this->request['tip']) {
            throw new GateRefusal('the branch moved while it waited. Submit it again.');
        }
        if (GateGit::isAncestor($repository->common, $this->request['tip'], $head)) {
            throw new GateRefusal($repository->target . ' already holds it.');
        }
        $merge = self::merge($repository, $head, $this->request['tip'], $this->message(), !$this->request['no_verify'], $this->request['branch']);
        $candidate = $merge['commit'];
        $changes = GateGit::changes($repository->common, $head, $candidate);
        foreach ($merge['renumbered'] as $line) {
            echo 'gate: ', str_starts_with($line, 'Joined: ')
                ? 'both ' . $repository->target . ' and the branch add lines at the same place of a schema file, so the merge puts ' . $repository->target . '\'s first and then the branch\'s. '
                : $repository->target . ' already holds the number, so the merge brings a commit that renumbers the step. ', $line, ".\n";
        }
        if ($merge['sections'] !== []) {
            echo 'gate: the merge held ', implode(' and ', array_map(static fn(string $section): string => '`### ' . $section . '`', $merge['sections'])), ' more than once in ', GateChangelog::PATH, ", so it brings their entries under one heading each. No entry is lost.\n";
        }
        echo 'gate: testing ', substr($candidate, 0, 9), ', the merge of ', $this->request['branch'], ' into ', $repository->target, ' ', substr($head, 0, 9), ', ', count($changes), " files changed.\n";

        $tree = new GateTree($repository, $repository->worktree(self::WORKTREE));
        $known = GateFile::read($repository->state('counts.json'));
        $before = $known[$head] ?? null;
        if (!is_int($before)) {
            $this->phase('counting the tests of ' . $repository->target);
            $tree->checkOut($head);
            $before = $this->count($tree->path);
        }
        $this->phase('checking out the merge');
        $tree->checkOut($candidate);
        // After the checkout, because the gate makes its worktree there and refuses a folder in its place.
        $emptied = GateCompiled::prune($tree->path);
        if ($emptied !== null) {
            echo 'gate: ', $emptied, "\n";
        }
        $check = $this->check($tree->path);
        $check->tools->restorePhpstanCache();
        $prepared = microtime(true) - $began;
        $outcome = $check->run(
            $changes,
            counted: fn(int $after) => $this->judgeCount($before, $after),
            isTheBranchs: fn(GateFailure $failure): bool => $this->isTheBranchs($failure, $tree, $head),
            isKnown: self::known($repository),
            restore: fn() => $this->restore($tree, $candidate),
            onRecord: fn(GateFailure $failure): ?bool => $this->onRecord($failure, $head),
            isOwn: fn(GateFailure $failure): bool => $this->isOwn($failure, $changes),
            finishesFirstPhase: true,
        );
        $this->units = $outcome->units;
        $this->reportRun($outcome, $prepared);

        if ($outcome->ended !== null) {
            $this->endEarly($outcome, $head, $candidate);
        }
        if ($outcome->failures !== [] || $outcome->missing() !== []) {
            $this->decide($check, $tree, $head, $candidate, $outcome);
        } else {
            $this->keepFlaky($outcome, $candidate);
        }
        if ($outcome->total === 0) {
            throw new GateRefusal('the tests of the merge could not be counted, so nothing is known about the branch. Submit it again.');
        }
        $known[$candidate] = $outcome->total;
        GateFile::write($repository->state('counts.json'), array_slice($known, -40));
        $this->phase('moving ' . $repository->target);
        self::move($repository, $head, $candidate, 'gate: land ' . $this->request['branch']);
        // Only a landing says how long a class takes. A rejected branch's class is not the target branch's.
        try {
            $check->tests->keepTimes($outcome->units, $changes);
        } catch (GateRefusal $refusal) {
            echo 'gate: the times of the test classes were not kept: ', $refusal->getMessage(), "\n";
        }

        $memory = $check->tools->keepPhpstanCache($outcome->units);
        try {
            $this->keepFindings($check, $outcome, $candidate);
            self::keepPassed($repository, $outcome);
        } catch (GateRefusal $refusal) {
            echo 'gate: what ', $repository->target, ' fails was not kept: ', $refusal->getMessage(), "\n";
        }
        $red = self::red($repository);

        return [
            'commit' => $candidate,
            'summary' => sprintf(
                '%s is now %s, the merge of %s, after %s: %d tests, %d slow classes, %s%s.%s%s%s',
                $repository->target,
                substr($candidate, 0, 9),
                $this->request['branch'],
                gate_seconds(microtime(true) - $began),
                $outcome->tests,
                count($outcome->slow),
                implode(', ', $outcome->tools),
                $this->used(', and '),
                $merge['renumbered'] === [] ? '' : "\nIt renumbered the steps whose numbers " . $repository->target . ' already held'
                    . (preg_grep('/^Joined: /', $merge['renumbered']) === [] ? '' : ', and joined the schema files both sides added to') . ":\n  " . implode("\n  ", $merge['renumbered']),
                $red === [] ? '' : "\n" . $repository->target . " still fails these, which are no branch's:\n  " . implode("\n  ", $red),
                ($memory === null ? '' : "\n" . $memory) . ($outcome->notSetUp === [] ? '' : "\n" . implode("\n", $outcome->notSetUp)),
            ),
        ];
    }

    /**
     * Forgets what the target branch failed and a landing passed.
     */
    private static function keepPassed(GateRepository $repository, GateOutcome $outcome): void
    {
        $failed = array_fill_keys(array_map(static fn(GateFailure $failure): string => $failure->name, $outcome->failures), true);
        $red = GateFile::read($repository->state(self::RED));
        $still = [];
        foreach ($red as $name => $seen) {
            if (isset($failed[$name])) {
                $still[$name] = $seen;
            }
        }
        if ($still !== $red) {
            GateFile::write($repository->state(self::RED), $still);
        }
    }

    /**
     * What the target branch fails, with how often and since when.
     *
     * @return list<string>
     */
    public static function red(GateRepository $repository): array
    {
        $lines = [];
        foreach (GateFile::read($repository->state(self::RED)) as $name => $seen) {
            $times = (int) (is_array($seen) ? $seen['times'] ?? 0 : 0);
            $lines[] = $name . ', ' . $times . ($times === 1 ? ' time' : ' times') . ' since ' . (is_array($seen) ? $seen['since'] ?? '' : '');
        }

        return $lines;
    }

    /**
     * What failed beside other work and passed alone, with how often and since when, the most frequent first.
     *
     * @return list<string>
     */
    public static function flaky(GateRepository $repository): array
    {
        $seen = [];
        foreach (GateFile::tail($repository->state('flaky.jsonl'), 2000) as $entry) {
            $at = (string) ($entry['at'] ?? '');
            if (strtotime($at) >= strtotime(self::FLAKY_SINCE)) {
                $name = (string) ($entry['name'] ?? '');
                $seen[$name] = ['times' => ($seen[$name]['times'] ?? 0) + 1, 'since' => $seen[$name]['since'] ?? $at];
            }
        }
        uasort($seen, static fn(array $a, array $b): int => [$b['times'], $b['since']] <=> [$a['times'], $a['since']]);
        $lines = [];
        foreach ($seen as $name => ['times' => $times, 'since' => $since]) {
            $lines[] = $name . ', ' . $times . ($times === 1 ? ' time, at ' : ' times since ') . $since;
        }

        return $lines;
    }

    /** What the landing used of the processors so far, beside all that used them, or nothing when that is not known. */
    private function used(string $before): string
    {
        $used = $this->meter?->used();

        return $used === null ? '' : sprintf('%s%.1f of %d processors where the whole machine used %.1f', $before, $used['job'], $used['processors'], $used['machine']);
    }

    /**
     * Keeps what the tools found on the commit that landed, where each made a whole report.
     *
     * A problem that came and went says nothing, and one that is in no file may be the machine's.
     */
    private function keepFindings(GateCheck $check, GateOutcome $outcome, string $candidate): void
    {
        $found = [];
        foreach ($outcome->units as $unit) {
            if (!in_array($unit->name, [GateTools::PHPSTAN, GateTools::ESLINT, GateTools::STYLELINT], true)) {
                continue;
            }
            $findings = $check->tools->findings($unit);
            if ($findings->answered && $findings->broken === null && $findings->placed && $unit->cut === null) {
                $found[$unit->name] = $findings->problems;
            }
        }
        foreach ($outcome->flaky as $failure) {
            unset($found[(string) $failure->tool]);
        }
        $kept = GateFile::read($this->repository->state(self::FINDINGS));
        $kept[$candidate] = $found;
        GateFile::write($this->repository->state(self::FINDINGS), array_slice($kept, -20));
    }

    /**
     * Whether a tool's failure is the branch's, by what the tool said when the target branch's commit landed.
     *
     * The tools say the same each time, so nothing is asked. Null when there is no word of it, or when
     * a problem is in no file.
     */
    private function onRecord(GateFailure $failure, string $head): ?bool
    {
        $there = GateFile::read($this->repository->state(self::FINDINGS))[$head][(string) $failure->tool] ?? null;
        if (!is_array($there) || $failure->tool === GateTools::VITEST || $failure->problems === [] || !$failure->placed) {
            return null;
        }
        $failure->alone = GateAnswer::Failed;
        GateCheck::compare($failure, new GateFindings(array_map(intval(...), $there)), $failure->message);

        return $failure->isTheBranchs();
    }

    /**
     * Whether a test that fails only beside others comes with the branch, which adds or edits its file.
     *
     * One that another branch met before was there without this one.
     *
     * @param array<string,string> $changes
     */
    private function isOwn(GateFailure $failure, array $changes): bool
    {
        return array_intersect_key(array_flip($failure->files), $changes) !== [] && !array_any(
            GateFile::tail($this->repository->state('flaky.jsonl'), 2000),
            fn(array $entry): bool => ($entry['name'] ?? null) === $failure->name && ($entry['branch'] ?? null) !== $this->request['branch'],
        );
    }

    /**
     * Asks the target branch about one failure that fails alone, in the middle of a run whose rest has been ended.
     */
    private function isTheBranchs(GateFailure $failure, GateTree $tree, string $head): bool
    {
        $known = $this->onRecord($failure, $head);
        if ($known !== null) {
            return $known;
        }
        $this->phase('asking ' . $this->repository->target . ' about ' . $failure->name);
        $tree->checkOut($head);
        $this->check($tree->path, '/' . $this->repository->target . '-' . bin2hex(random_bytes(3)))->onBase([$failure]);

        return $failure->isTheBranchs();
    }

    /** Checks the merge out again after processes were ended, and waits for the files they still hold. */
    private function restore(GateTree $tree, string $candidate): void
    {
        $this->phase('checking out the merge');
        for ($try = 1; ; $try++) {
            try {
                $tree->checkOut($candidate);

                return;
            } catch (GateRefusal $refusal) {
                if ($try >= 5) {
                    throw $refusal;
                }
                sleep(1);
            }
        }
    }

    /**
     * Whether the target branch is on record to fail something, which the end of the run then asks about.
     *
     * @return Closure(GateFailure): bool
     */
    private static function known(GateRepository $repository): Closure
    {
        $names = array_map(strval(...), array_keys(GateFile::read($repository->state(self::RED))));

        return static fn(GateFailure $failure): bool => array_filter(
            $names,
            static fn(string $name): bool => $name === $failure->name || ($failure->tool !== null && str_starts_with($name, $failure->tool . ': ')),
        ) !== [];
    }

    /**
     * Rejects the branch at the first failure that is confirmed as its own.
     *
     * The failure's phase ran to its end, so every failure in it is named with its output, and with
     * whether the target branch is on record to fail it. What failed in the rest is named only.
     */
    private function endEarly(GateOutcome $outcome, string $head, string $candidate): never
    {
        $this->keepFlaky($outcome, $candidate);
        $ended = $outcome->ended;
        $theirs = array_values(array_filter($outcome->failures, static fn(GateFailure $failure): bool => $failure->isTheTargets()));
        if ($theirs !== []) {
            self::keepRed($this->repository, $head, $theirs);
        }
        $others = array_values(array_filter($outcome->failures, static fn(GateFailure $failure): bool => $failure !== $ended && !$failure->isTheTargets()));
        $first = self::firstPhase($outcome);
        $inFirst = array_values(array_filter($others, static fn(GateFailure $failure): bool => isset($first[(string) $failure->tool]) || array_intersect_key(array_flip($failure->files), $first) !== []));
        $open = array_values(array_filter($others, static fn(GateFailure $failure): bool => !in_array($failure, $inFirst, true)));
        $isKnown = self::known($this->repository);
        $target = $this->repository->target;
        $known = array_map(static fn(GateFailure $failure): string => $target . ($isKnown($failure) ? ' is known to fail it.' : ' is not known to fail it.'), $inFirst);
        throw new GateRefusal(
            self::describe($ended === null ? [] : [$ended])
            . ($inFirst === [] ? '' : "\n\nThese also failed in " . ($outcome->endedAfter === GateUnit::QUICK ? 'the quick part of the first phase' : 'the first phase') . ", which ran to its end, and did not run again alone:" . self::details($inFirst, $known))
            . "\n\nThe landing ended there. These had not run to their end: " . $outcome->notRun . '.'
            . ($open === [] ? '' : "\n\n" . count($open) . ' more failed beside the other work and did not run again: ' . self::names($open)),
            GateRefusal::REJECTED,
        );
    }

    /**
     * The test files and the tools of the phase that a landing let run to its end.
     *
     * @return array<string,true>
     */
    private static function firstPhase(GateOutcome $outcome): array
    {
        $first = [];
        foreach ($outcome->units as $unit) {
            if ($unit->tier <= $outcome->endedAfter) {
                $first += array_fill_keys([...$unit->files, ...$unit->scripts], true) + ($unit->isTests() ? [] : [$unit->name => true]);
            }
        }

        return $first;
    }

    /**
     * Finds out whose each failure is, and refuses the landing when one is the branch's.
     *
     * A round asks some failures alone on the merge and then on the target branch. Rounds go on
     * until three failures are the branch's, three cannot be finished, or every one has an answer.
     * So a failure the target branch has too takes no other failure's second run.
     */
    private function decide(GateCheck $check, GateTree $tree, string $head, string $candidate, GateOutcome $outcome): void
    {
        $target = $this->repository->target;
        $missing = array_sum(array_map(count(...), $outcome->missing()));
        echo 'gate: ', count($outcome->failures), ' failed or did not end beside the other work', $missing === 0 ? '' : ', and ' . $missing . ' tests did not run', ". Running them again alone.\n";
        $mine = [];
        for ($enough = self::ENOUGH; ; $enough *= 4) {
            array_map(fn(GateFailure $failure): ?bool => $failure->alone === null ? $this->onRecord($failure, $head) : null, $outcome->failures);
            $check->confirm($outcome, $enough);
            // One that was in no file beside the rest may be in one now.
            $asked = array_values(array_filter(
                $outcome->failures,
                fn(GateFailure $failure): bool => $failure->alone !== null && $failure->base === null && ($failure->alone !== GateAnswer::Failed || $this->onRecord($failure, $head) === null),
            ));
            if ($asked !== []) {
                $this->phase('asking ' . $target . ' about the failures');
                $tree->checkOut($head);
                $this->check($tree->path, '/' . $target . '-' . $enough)->onBase($asked);
            }
            $mine = array_values(array_filter($outcome->failures, static fn(GateFailure $failure): bool => $failure->isTheBranchs()));
            $open = array_values(array_filter($outcome->failures, static fn(GateFailure $failure): bool => $failure->alone === null));
            $unknown = array_filter($outcome->failures, static fn(GateFailure $failure): bool => $failure->alone !== null && !$failure->isTheBranchs() && !$failure->isTheTargets());
            if ($open === [] || count($mine) >= self::ENOUGH || count($unknown) >= self::ENOUGH) {
                break;
            }
            $this->phase('checking out the merge');
            $tree->checkOut($candidate);
        }
        $this->keepFlaky($outcome, $candidate);
        $theirs = array_values(array_filter($outcome->failures, static fn(GateFailure $failure): bool => $failure->isTheTargets()));
        if ($theirs !== []) {
            self::keepRed($this->repository, $head, $theirs);
            echo 'gate: ', $target, ' fails these too, so they are not this branch\'s: ', self::names($theirs), "\n";
        }
        if ($mine !== []) {
            throw new GateRefusal(self::describe($mine) . ($open === [] ? '' : "\n\n" . count($open) . ' more failed beside the other work and did not run again: ' . self::names($open)), GateRefusal::REJECTED);
        }
        $unknown = array_values(array_filter($outcome->failures, static fn(GateFailure $failure): bool => !$failure->isTheTargets()));
        $starved = array_values(array_filter($unknown, static fn(GateFailure $failure): bool => $failure->starved));
        if ($starved !== []) {
            throw new GateRefusal(
                self::names($starved) . ' ran out of memory on the merge, and said nothing of ' . $target . ', so nothing is known about the branch. '
                . 'Submitting it or another branch again will not help. It needs more memory, which `tools/gate/tools.php` gives PHPStan.' . self::details($unknown),
            );
        }
        if ($unknown !== []) {
            throw new GateRefusal('could not finish ' . self::names($unknown) . ', so nothing is known about the branch. Submit it again. One that never ends hangs.' . self::details($unknown));
        }
    }

    /**
     * Moves the target branch from one commit to another, and brings its checkout along.
     *
     * The record names both while it works, and `repair()` finishes what a killed run left.
     */
    public static function move(GateRepository $repository, string $from, string $to, string $why): void
    {
        GateFile::write($repository->state(self::RECORD), ['from' => $from, 'to' => $to, 'at' => time()]);
        $moved = GateGit::run($repository->common, ['update-ref', '-m', $why, 'refs/heads/' . $repository->target, $to, $from]);
        if ($moved['exit'] !== 0) {
            @unlink($repository->state(self::RECORD));
            throw new GateRefusal($repository->target . ' moved while the run tested its merge, so it did not land. Submit it again. ' . trim($moved['err']));
        }
        self::bringCheckout($repository, $from, $to);
        @unlink($repository->state(self::RECORD));
    }

    /**
     * What the landing at work says of itself, or nothing when `stop` ended it.
     *
     * @return array<array-key,mixed>
     */
    public static function atWork(GateRepository $repository): array
    {
        $run = GateFile::read($repository->state(self::RUN));
        $stopped = GateFile::read($repository->state(self::STOPPED));

        return ($stopped['pid'] ?? null) === ($run['pid'] ?? 0) && ($stopped['started_at'] ?? null) === ($run['started_at'] ?? null) ? [] : $run;
    }

    /**
     * Finishes what a killed run left. The caller holds the turn, or no landing runs.
     */
    public static function repair(GateRepository $repository): void
    {
        foreach (['refs/heads/' . $repository->target . '.lock', 'packed-refs.lock'] as $lock) {
            $path = $repository->common . '/' . $lock;
            $left = is_file($repository->state(self::RECORD)) || (int) @filemtime($path) < time() - 5;
            if (is_file($path) && $left && @unlink($path)) {
                echo 'gate: removed ', $lock, ", which a killed run left.\n";
            }
        }
        $run = GateFile::read($repository->state(self::RUN));
        if (isset($run['branch'], $run['pid']) && $run['pid'] !== getmypid()) {
            // Its process ended without a word, so its end is told here, unless `stop` tells it.
            self::atWork($repository) === [] || GateFile::append($repository->state('history.jsonl'), [
                'at' => date('c'), 'branch' => $run['branch'], 'tip' => $run['tip'] ?? '', 'result' => 'ended', 'seconds' => (int) ($run['said_at'] ?? $run['phase_at'] ?? 0) - (int) ($run['started_at'] ?? 0),
                'commit' => null, 'text' => 'The process of this landing was killed or crashed during: ' . ($run['phase'] ?? ''), 'work' => '',
            ]);
            @unlink($repository->state(self::RUN));
        }
        $record = GateFile::read($repository->state(self::RECORD));
        $from = $record['from'] ?? null;
        $to = $record['to'] ?? null;
        if (!is_string($from) || !is_string($to)) {
            return;
        }
        $head = $repository->head();
        if ($head === $to) {
            echo 'gate: the last run was ended after it moved ', $repository->target, '. Bringing the checkout to ', substr($to, 0, 9), ".\n";
            self::bringCheckout($repository, $from, $to);
        }
        @unlink($repository->state(self::RECORD));
    }

    /**
     * Brings the target branch's checkout from one commit to the next.
     *
     * The checkout is the one that holds the branch now, which can differ from the one that held
     * it when the landing started.
     *
     * Only the paths that differ are touched. What stands in the way of one, an edit or a file git
     * does not know, is moved to the gate's `stray` folder and named. What cannot be replaced, such
     * as a file another program holds open, is left for the next landing and never fails this one.
     */
    public static function bringCheckout(GateRepository $repository, string $from, string $to): void
    {
        $checkout = $repository->checkoutNow();
        if ($checkout === null) {
            return;
        }
        // What an earlier landing could not replace is still the commit before it.
        $behind = $repository->state('checkout-behind.json');
        $left = GateFile::read($behind)['from'] ?? null;
        $from = is_string($left) && GateGit::commit($checkout, $left) !== null ? $left : $from;
        $gitDirectory = GateGit::out($checkout, ['rev-parse', '--absolute-git-dir']);
        $lock = $gitDirectory . '/index.lock';
        if (is_file($lock) && (int) @filemtime($lock) < time() - 5) {
            @unlink($lock);
        }
        $old = GateGit::blobs($checkout, $from);
        $new = GateGit::blobs($checkout, $to);
        $paths = [];
        foreach ($old + $new as $path => $_) {
            $path = (string) $path;
            if (($old[$path] ?? null) !== ($new[$path] ?? null)) {
                $paths[] = $path;
            }
        }
        $there = array_values(array_filter($paths, static fn(string $path): bool => is_file($checkout . '/' . $path)));
        $hashes = $there === [] ? [] : (preg_split('/\R/', GateGit::out($checkout, ['hash-object', '--stdin-paths'], [], implode("\n", $there) . "\n")) ?: []);
        $stray = $repository->state('stray') . '/' . date('Ymd-His');
        $moved = [];
        foreach ($there as $index => $path) {
            $hash = $hashes[$index] ?? '';
            if ($hash !== ($old[$path] ?? null) && $hash !== ($new[$path] ?? null)) {
                @mkdir(dirname($stray . '/' . $path), 0777, true);
                if (@rename($checkout . '/' . $path, $stray . '/' . $path) || @copy($checkout . '/' . $path, $stray . '/' . $path)) {
                    $moved[] = $path;
                }
            }
        }
        // A folder where the merge has a file, or a file where it has a folder.
        foreach ($paths as $path) {
            if (isset($new[$path]) && is_dir($checkout . '/' . $path)) {
                @mkdir(dirname($stray . '/' . $path), 0777, true);
                if (@rename($checkout . '/' . $path, $stray . '/' . $path)) {
                    $moved[] = $path . '/';
                }
            }
            for ($parent = dirname($path); isset($new[$path]) && $parent !== '.'; $parent = dirname($parent)) {
                if (is_file($checkout . '/' . $parent)) {
                    @mkdir(dirname($stray . '/' . $parent), 0777, true);
                    if (@rename($checkout . '/' . $parent, $stray . '/' . $parent)) {
                        $moved[] = $parent;
                    }
                }
            }
        }
        if ($moved !== []) {
            echo 'gate: these files of ', $checkout, ' stood in the way and are now in ', $stray, ': ', implode(', ', $moved), "\n";
            GateFile::append($repository->state('stray.jsonl'), ['at' => date('c'), 'commit' => $to, 'folder' => $stray, 'files' => $moved]);
        }
        $written = array_values(array_filter($paths, static fn(string $path): bool => isset($new[$path])));
        $removed = array_values(array_diff($paths, $written));
        $problems = [];
        if ($written !== []) {
            $result = GateGit::run($checkout, ['checkout', '-q', '-f', $to, '--pathspec-from-file=-', '--pathspec-file-nul'], ['GIT_LITERAL_PATHSPECS' => '1'], implode("\0", $written));
            $problems[] = trim($result['err']);
        }
        if ($removed !== []) {
            $result = GateGit::run($checkout, ['rm', '-q', '-f', '--ignore-unmatch', '--pathspec-from-file=-', '--pathspec-file-nul'], ['GIT_LITERAL_PATHSPECS' => '1'], implode("\0", $removed));
            $problems[] = trim($result['err']);
        }
        $problems = array_values(array_filter($problems));
        @unlink($behind);
        if ($problems !== []) {
            GateFile::write($behind, ['from' => $from]);
            echo 'gate: ', $checkout, ' could not be brought to ', substr($to, 0, 9), ' whole: ', implode(' ', $problems), "\n";
            echo '      It landed all the same, and the next landing tries again. `git -C "', $checkout, "\" status` shows what is left.\n";
        }
        $stamp = $checkout . '/deploy/git-hooks/write-commit-stamp.sh';
        if (is_file($stamp)) {
            GateProcess::runToEnd([self::shell(), $stamp], $checkout, $repository->state('stamp.txt'), 20);
        }
    }

    private static function shell(): string
    {
        $git = DIRECTORY_SEPARATOR === '\\' ? GateEnvironment::git(GateEnvironment::value('PATH')) : null;

        return $git === null ? 'sh' : $git . '/bin/sh.exe';
    }

    /** @param list<GateFailure> $failures */
    public static function describe(array $failures): string
    {
        return count($failures) . (count($failures) === 1 ? ' failure' : ' failures') . ' the target branch does not have:' . self::details($failures);
    }

    /**
     * @param list<GateFailure> $failures
     * @param list<string> $notes a line for each failure, between its name and its output
     */
    private static function details(array $failures, array $notes = []): string
    {
        $text = '';
        foreach (array_slice($failures, 0, 10) as $index => $failure) {
            $text .= "\n\n" . $failure->name . "\n" . (isset($notes[$index]) ? $notes[$index] . "\n" : '') . implode("\n", array_slice(explode("\n", $failure->message), 0, 40));
        }
        $rest = count($failures) - 10;

        return $text . ($rest > 0 ? "\n\nand " . $rest . ' more: ' . self::names(array_slice($failures, 10)) : '');
    }

    /** @param list<GateFailure> $failures */
    private static function names(array $failures): string
    {
        return implode(', ', array_map(static fn(GateFailure $failure): string => $failure->name, $failures));
    }

    /** @param list<GateFailure> $failures */
    public static function keepRed(GateRepository $repository, string $commit, array $failures): void
    {
        $red = GateFile::read($repository->state(self::RED));
        foreach ($failures as $failure) {
            $seen = is_array($red[$failure->name] ?? null) ? $red[$failure->name] : [];
            $red[$failure->name] = ['since' => $seen['since'] ?? date('c'), 'times' => (int) ($seen['times'] ?? 0) + 1];
            GateFile::append($repository->state('red.jsonl'), ['at' => date('c'), 'commit' => $commit, 'name' => $failure->name, 'file' => $failure->files[0] ?? null, 'message' => substr($failure->message, 0, 4000)]);
        }
        GateFile::write($repository->state(self::RED), $red);
    }

    private function message(): string
    {
        $lines = array_map(static fn(string $doc): string => 'Docs-reviewed: ' . $doc, $this->request['docs_reviewed']);
        if ($this->request['fewer_tests'] !== null) {
            $lines[] = 'Fewer-tests: ' . $this->request['fewer_tests'];
        }

        return $this->request['message'] . ($lines === [] ? '' : "\n\n" . implode("\n", $lines));
    }

    private function check(string $tree, string $work = ''): GateCheck
    {
        return new GateCheck(
            $tree,
            $this->work . $work,
            $this->repository->state(),
            min(self::PROCESSES, GateCheck::processors()),
            fn(string $phase, array $details) => $this->phase($phase, $details),
        );
    }

    private function count(string $tree): int
    {
        $tests = new GateTests($tree, $this->work . '/count', $this->repository->state());
        for ($try = 0; $try < 2; $try++) {
            $unit = $tests->lister(null);
            $runner = new GateRunner($tree, 1);
            $runner->add($unit);
            $runner->run();
            $count = array_sum(array_map(count(...), $tests->listed()));
            if ($unit->exit === 0 && $count > 0) {
                return $count;
            }
        }
        throw new GateRefusal('the tests of ' . $this->repository->target . ' could not be counted.');
    }

    private function judgeCount(int $before, int $after): void
    {
        $fewer = $before - $after;
        $declared = $this->request['fewer_tests'];
        if ($fewer > 0 && $declared !== $fewer) {
            throw new GateRefusal(
                sprintf('the merge has %d tests and %s has %d, which is %d fewer. ', $after, $this->repository->target, $before, $fewer)
                . ($declared === null ? 'Pass --fewer-tests=' . $fewer . ' when the branch means to remove them.' : '--fewer-tests declared ' . $declared . '.'),
                GateRefusal::REJECTED,
            );
        }
        if ($declared !== null && $fewer !== $declared) {
            throw new GateRefusal(sprintf('--fewer-tests declared %d, and the merge has %d tests where %s has %d.', $declared, $after, $this->repository->target, $before), GateRefusal::REJECTED);
        }
    }

    private function reportRun(GateOutcome $outcome, float $prepared): void
    {
        echo sprintf(
            "gate: prepared in %s, ran %d tests in %s with %d worker seconds. %d slow classes ran.\n",
            gate_seconds($prepared),
            $outcome->tests,
            gate_seconds($outcome->seconds),
            (int) $outcome->workerSeconds,
            count($outcome->slow),
        );
        GateFile::write($this->work . '/outcome.json', [
            'branch' => $this->request['branch'],
            'prepared' => round($prepared, 1),
            'seconds' => round($outcome->seconds, 1),
            'worker_seconds' => round($outcome->workerSeconds),
            'processor_seconds' => GateJob::used(),
            'processors' => $this->meter?->used(),
            'tests' => $outcome->tests,
            'skipped' => $outcome->skipped,
            'total' => $outcome->total,
            'tools' => $outcome->tools,
            'slow' => $outcome->slow,
            'longest' => $outcome->longest,
            'failures' => array_map(static fn(GateFailure $failure): array => ['name' => $failure->name, 'message' => $failure->message], $outcome->failures),
            'ended' => $outcome->ended?->name,
            'not_run' => $outcome->notRun,
        ]);
    }

    private function keepFlaky(GateOutcome $outcome, string $commit): void
    {
        foreach ($outcome->flaky as $failure) {
            echo 'gate: ', $failure->name, $failure->limited ? ' did not end' : ' failed', " beside the other work and passed alone. It is recorded and rejects nobody.\n";
            GateFile::append($this->repository->state('flaky.jsonl'), [
                'at' => date('c'), 'branch' => $this->request['branch'], 'commit' => $commit, 'name' => $failure->name, 'message' => substr($failure->message, 0, 8000),
            ]);
        }
    }

    /**
     * Writes down what the landing does now, which the checks say again each second. When that is
     * something else than before, the command says so with how long is left.
     *
     * @param array<string,mixed> $details
     */
    private function phase(string $phase, array $details = []): void
    {
        $now = time();
        $begins = ($this->run['phase'] ?? null) !== $phase;
        if ($begins) {
            $this->run = ['steps' => GateProgress::spent($this->run, $now), 'phase' => $phase, 'phase_at' => $now] + $this->run;
        }
        $this->run = ['details' => $details, 'said_at' => $now] + $this->run;
        GateFile::write($this->repository->state(self::RUN), $this->run);
        if ($begins) {
            $says = GateProgress::of($this->run, self::history($this->repository), $now)['says'];
            echo 'gate: ', $phase, $says === '' ? '' : ', ' . $says, ".\n";
        }
    }

    /**
     * The landings on record that say how long one takes, the newest last.
     *
     * @return list<array<array-key,mixed>>
     */
    public static function history(GateRepository $repository): array
    {
        return GateFile::tail($repository->state('history.jsonl'), 400);
    }

    private function settle(string $result, string $text, float $seconds, ?string $commit): void
    {
        GateFile::append($this->repository->state('history.jsonl'), [
            'at' => date('c'), 'branch' => $this->request['branch'], 'tip' => $this->request['tip'], 'result' => $result,
            'seconds' => round($seconds, 1), 'commit' => $commit, 'text' => substr($text, 0, 12000), 'work' => $this->work,
            'processors' => $this->used(''),
            ...(($cost = GateCost::of($this->meter?->used(), $this->units)) === [] ? [] : ['cost' => $cost]),
            'steps' => array_map(static fn(float $spent): float => round($spent, 1), GateProgress::spent($this->run, time())),
            ...($this->gate === null ? [] : ['gate' => $this->gate]),
        ]);
        @unlink($this->repository->state(self::RUN));
    }

    /** Keeps the working files of the newest runs. */
    private static function prune(GateRepository $repository): void
    {
        $folders = glob($repository->state('work') . '/*', GLOB_ONLYDIR) ?: [];
        sort($folders);
        foreach (array_slice($folders, 0, -30) as $folder) {
            GateFile::removeTree($folder);
        }
    }
}

<?php

declare(strict_types=1);

/** The gate's commands, as `tools/gate.php` runs them. */
final class GateCommands
{
    private const string USAGE = <<<'TEXT'
        Usage: php tools/gate.php <command>

          land <branch> --message="Merge branch '<branch>' — <Category>: <what landed>"
               [--no-verify] [--docs-reviewed=<page>]... [--fewer-tests=<n>] [--into=master]
                       queue the branch, test its merge and move develop to it,
                       or master with --into=master
          status       what runs, what waits, and why the last failure happened
          stop [<branch>]
                       end the landing of this worktree's branch, or of the branch named,
                       or take that one out of the line
          check [--keep-going] [<test file>]...
                       run what this worktree's change affects, or the test files named,
                       to the first failure, or to the end with --keep-going
          renumber [--into=master]
                       merge develop into this worktree's branch, or master with --into=master,
                       and give the branch's new schema steps the numbers after develop's

        docs/MERGE_GATES.md describes them.
        TEXT;

    /** @param list<string> $args */
    public static function main(array $args, string $sourceTree): int
    {
        $command = array_shift($args) ?? '';
        GateEnvironment::settle();
        try {
            $repository = GateRepository::of($sourceTree, in_array($command, ['land', 'renumber'], true) ? self::into($args) : GateRepository::TARGET);

            return match ($command) {
                'land' => self::land($repository, $sourceTree, $args),
                'status' => self::status($repository),
                'stop' => self::stop($repository, $sourceTree, $args[0] ?? null),
                'check' => GateSession::check($repository, $sourceTree, $args),
                'renumber' => GateSession::renumber($repository, $sourceTree, $args),
                'turn' => self::turn($repository, $args[0] ?? ''),
                default => self::usage(),
            };
        } catch (GateRefusal $refusal) {
            fwrite(STDERR, "\ngate: " . $refusal->getMessage() . "\n");

            return $refusal->exit;
        } catch (Throwable $fault) {
            fwrite(STDERR, "\ngate: " . $fault . "\n");

            return GateRefusal::INCOMPLETE;
        }
    }

    /**
     * The trunk a landing moves: `develop`, or the trunk `--into` names.
     *
     * @param list<string> $args
     */
    private static function into(array $args): string
    {
        $into = GateRepository::TARGET;
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--into=')) {
                $into = substr($arg, 7);
            }
        }
        if (!in_array($into, GateRepository::TRUNKS, true)) {
            throw new GateRefusal('--into takes ' . implode(' or ', GateRepository::TRUNKS) . ', and not ' . $into . ".\n\n" . self::USAGE, 2);
        }

        return $into;
    }

    private static function usage(): int
    {
        fwrite(STDERR, self::USAGE . "\n");

        return 2;
    }

    /**
     * @param list<string> $args
     */
    private static function land(GateRepository $repository, string $sourceTree, array $args): int
    {
        $request = self::request($repository, $args);
        if (GateGit::isAncestor($repository->common, $request['tip'], $repository->head())) {
            throw new GateRefusal($repository->target . ' already holds ' . $request['branch'] . '.');
        }
        $request['docs_reviewed'] = self::reviewDocs($repository, $sourceTree, $request);
        $unread = GateChecked::unread($repository, $request['branch'], $request['tip']);
        if ($unread !== null) {
            echo $unread, "\n";
        }

        return self::inTurn($repository, $request);
    }

    /**
     * Queues a request and lands it on its turn.
     *
     * A branch that already waits in the line keeps its place: its details take the new request,
     * and the command that took the place lands it. That command reads the request again on its
     * turn, so it lands the tip submitted last.
     *
     * @param array{branch: string, tip: string, message: string, no_verify: bool, docs_reviewed: list<string>, fewer_tests: int|null} $request
     */
    public static function inTurn(GateRepository $repository, array $request, string $lane = GateQueue::ORDINARY): int
    {
        $head = $repository->head();
        // A conflict or a missing changelog entry is known at once, so it waits in no line.
        $trial = GateLanding::merge($repository, $head, $request['tip'], 'trial', !$request['no_verify'], $request['branch']);
        if ($trial['renumbered'] !== []) {
            echo 'gate: ', $repository->target, ' already holds a number the branch\'s steps take, so its landing renumbers them at its turn, as of now so:', "\n  ", implode("\n  ", $trial['renumbered']), "\n";
        }

        $folder = $repository->state('queue');
        foreach (GateQueue::schemaClaims($repository->common, $request['branch'], $request['tip'], $head, GateQueue::live($folder)) as $line) {
            echo $line, "\n";
        }
        $details = ['branch' => $request['branch'], 'tip' => $request['tip'], 'request' => $request, 'into' => $repository->target];
        if (GateQueue::renew($folder, $details, $lane) !== null) {
            echo 'gate: the place of ', $request['branch'], ' in the line now lands ', substr($request['tip'], 0, 9), ". The command that took the place lands it and says how it went.\n";

            return 0;
        }
        $ticket = GateQueue::join($folder, $details, $lane);
        try {
            $ahead = [];
            foreach (GateQueue::live($folder) as $waiting) {
                if (strcmp((string) $waiting['id'], $ticket->id) < 0) {
                    $ahead[] = (string) ($waiting['branch'] ?? $waiting['id']);
                }
            }
            if ($ahead !== []) {
                echo 'gate: waiting behind ', count($ahead), ': ', implode(', ', $ahead), ". `php tools/gate.php status` shows the line.\n";
            }
            $waited = microtime(true);
            $ticket->wait();
            if ($ahead !== []) {
                echo 'gate: its turn came after ', gate_seconds(microtime(true) - $waited), ".\n";
            }
            $taken = self::requestOf($ticket->take()) ?? $request;
            if ($taken['tip'] !== $request['tip']) {
                echo 'gate: ', $request['branch'], ' was submitted again while it waited, so this place lands ', substr($taken['tip'], 0, 9), ".\n";
            }

            return self::onTurn($repository, $taken, $ticket);
        } finally {
            $ticket->leave();
        }
    }

    /**
     * Lands a request whose turn it is, with the gate the target branch has now.
     *
     * A landing may have changed the gate while this one waited. Its code then runs the whole
     * landing in a process of its own, and this one keeps the place in the line and hands the
     * result on.
     *
     * @param array{branch: string, tip: string, message: string, no_verify: bool, docs_reviewed: list<string>, fewer_tests: int|null} $request
     */
    private static function onTurn(GateRepository $repository, array $request, GateQueue $ticket): int
    {
        try {
            GateLanding::repair($repository);
            $newer = GateCode::newer($repository);
        } catch (GateRefusal $refusal) {
            throw self::refusedOnTurn($repository, $request, $refusal->getMessage());
        }
        if ($newer === null) {
            return new GateLanding($repository, $request, $ticket->id)->land();
        }
        if (!str_contains((string) @file_get_contents($newer . '/commands.php'), "'turn' => self::turn(")) {
            throw self::refusedOnTurn($repository, $request, $repository->target . ' now has a gate that takes no waiting landing over. Submit the branch again.');
        }
        echo 'gate: ', $repository->target, " has another version of the gate since this landing was submitted, which lands it.\n";
        // The job ends the process with this one, so a session that is closed leaves no landing behind.
        // Off Windows that process enters a group of its own, and nice adds up.
        if (DIRECTORY_SEPARATOR === '\\') {
            GateJob::enter();
        }
        $ticket->giveTurn();
        // STDOUT itself would put the child at the start of a file this process has written to.
        $streams = [STDIN, fopen('php://stdout', 'w'), fopen('php://stderr', 'w')];
        $process = proc_open([PHP_BINARY, $newer . '/main.php', $repository->main, 'turn', $ticket->id], $streams, $pipes);
        if (!is_resource($process)) {
            throw self::refusedOnTurn($repository, $request, 'the gate of ' . $repository->target . ' could not be started. Submit the branch again.');
        }

        return proc_close($process);
    }

    /**
     * A refusal of a landing that had not begun, which `status` shows as one that failed.
     *
     * @param array{branch: string, tip: string, message: string, no_verify: bool, docs_reviewed: list<string>, fewer_tests: int|null} $request
     */
    private static function refusedOnTurn(GateRepository $repository, array $request, string $text): GateRefusal
    {
        GateFile::append($repository->state('history.jsonl'), [
            'at' => date('c'), 'branch' => $request['branch'], 'tip' => $request['tip'], 'result' => 'failed', 'seconds' => 0, 'commit' => null, 'text' => $text, 'work' => '',
        ]);

        return new GateRefusal($text);
    }

    /** Lands the request of a place in the line that the process which started this one holds. */
    private static function turn(GateRepository $repository, string $id): int
    {
        $folder = $repository->state('queue');
        $place = preg_match('/^\d-\d+-\d+$/', $id) === 1 ? GateFile::read($folder . '/' . $id . '.json') : [];
        if (self::requestOf($place) === null) {
            throw new GateRefusal('there is no landing ' . $id . ' in the line.');
        }
        // A place in the line from a gate without `--into` names no trunk, and moved the one it knew.
        $into = $place['into'] ?? GateRepository::TARGET;
        if (is_string($into) && $into !== $repository->target && in_array($into, GateRepository::TRUNKS, true)) {
            $repository = GateRepository::of($repository->main, $into);
        }
        $ticket = GateQueue::inPlaceOf($folder, $id);
        try {
            // The process that holds the place took the request before it handed the turn on, so it is final.
            $request = self::requestOf($ticket->take()) ?? throw new GateRefusal('there is no landing ' . $id . ' in the line.');

            return self::onTurn($repository, $request, $ticket);
        } finally {
            $ticket->leave();
        }
    }

    /**
     * The request a place in the line holds, as `inTurn()` wrote it, or null when it holds none.
     *
     * A place written by an earlier gate holds the same keys, and one without `fewer_tests` lands with none.
     *
     * @param array<array-key,mixed> $place
     * @return array{branch: string, tip: string, message: string, no_verify: bool, docs_reviewed: list<string>, fewer_tests: int|null}|null
     */
    private static function requestOf(array $place): ?array
    {
        $request = $place['request'] ?? null;
        if (!is_array($request) || !isset($request['branch'], $request['tip'], $request['message'], $request['no_verify'], $request['docs_reviewed'])) {
            return null;
        }

        return [
            'branch' => (string) $request['branch'],
            'tip' => (string) $request['tip'],
            'message' => (string) $request['message'],
            'no_verify' => $request['no_verify'] === true,
            'docs_reviewed' => array_map(strval(...), array_values((array) $request['docs_reviewed'])),
            'fewer_tests' => is_int($request['fewer_tests'] ?? null) ? $request['fewer_tests'] : null,
        ];
    }

    /**
     * @param list<string> $args
     * @return array{branch: string, tip: string, message: string, no_verify: bool, docs_reviewed: list<string>, fewer_tests: int|null}
     */
    private static function request(GateRepository $repository, array $args): array
    {
        $branch = null;
        $message = '';
        $noVerify = false;
        $reviewed = [];
        $fewer = null;
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--message=')) {
                $message = trim(substr($arg, 10));
            } elseif ($arg === '--no-verify') {
                $noVerify = true;
            } elseif (str_starts_with($arg, '--docs-reviewed=')) {
                $reviewed[] = substr($arg, 16);
            } elseif (preg_match('/^--fewer-tests=([1-9]\d*)$/', $arg, $match) === 1) {
                $fewer = (int) $match[1];
            } elseif (str_starts_with($arg, '--into=')) {
                // `main()` read it already, because it decides the repository's target.
            } elseif (str_starts_with($arg, '-') || $branch !== null) {
                throw new GateRefusal('land does not take ' . $arg . ".\n\n" . self::USAGE, 2);
            } else {
                $branch = $arg;
            }
        }
        if ($branch === null || $message === '') {
            throw new GateRefusal("land takes a branch and --message.\n\n" . self::USAGE, 2);
        }
        if (in_array($branch, GateRepository::TRUNKS, true)) {
            throw new GateRefusal($branch . ' is what branches land on.', 2);
        }
        $tip = GateGit::commit($repository->common, 'refs/heads/' . $branch);
        if ($tip === null) {
            throw new GateRefusal('there is no branch ' . $branch . '.', 2);
        }

        return ['branch' => $branch, 'tip' => $tip, 'message' => $message, 'no_verify' => $noVerify, 'docs_reviewed' => $reviewed, 'fewer_tests' => $fewer];
    }

    /**
     * Refuses a change to what a page covers until the page is edited or named as still true.
     *
     * @param array{branch: string, tip: string, message: string, no_verify: bool, docs_reviewed: list<string>, fewer_tests: int|null} $request
     * @return list<string>
     */
    private static function reviewDocs(GateRepository $repository, string $sourceTree, array $request): array
    {
        $tool = $sourceTree . '/tools/docs-affected.php';
        if (!is_file($tool)) {
            return [];
        }
        $work = $repository->state('docs');
        $output = $work . '/' . getmypid() . '.json';
        $exit = GateProcess::runToEnd(
            [PHP_BINARY, $tool, 'refs/heads/' . $repository->target, $request['tip'], '--json'],
            $sourceTree,
            $output,
            600,
            ['XDEBUG_MODE' => 'off'],
            $output . '.err',
        );
        $list = GateFile::read($output);
        $error = (string) @file_get_contents($output . '.err');
        @unlink($output);
        @unlink($output . '.err');
        if ($exit !== 0 || !is_array($list['affected'] ?? null)) {
            throw new GateRefusal('the pages the change covers could not be listed. ' . trim($error));
        }
        $listed = [];
        $unread = [];
        foreach ($list['affected'] as $doc) {
            $name = (string) ($doc['doc'] ?? '');
            $listed[] = $name;
            if (($doc['edited'] ?? false) !== true && !in_array($name, $request['docs_reviewed'], true)) {
                $unread[] = $name . ', through ' . implode(', ', array_map(strval(...), (array) ($doc['because'] ?? [])));
            }
        }
        $unknown = array_diff($request['docs_reviewed'], $listed);
        if ($unknown !== []) {
            throw new GateRefusal('--docs-reviewed names a page the change does not cover: ' . implode(', ', $unknown) . '.', GateRefusal::REJECTED);
        }
        if ($unread !== []) {
            throw new GateRefusal(
                "the change covers pages the branch did not edit. Read each one, and pass --docs-reviewed=<page> for each that still reads true:\n  " . implode("\n  ", $unread),
                GateRefusal::REJECTED,
            );
        }

        return array_values(array_unique($request['docs_reviewed']));
    }

    private static function status(GateRepository $repository): int
    {
        $folder = $repository->state('queue');
        $live = GateQueue::live($folder);
        $working = GateQueue::isHeld($folder . '/turn.lock');
        $run = GateLanding::atWork($repository);
        echo $repository->target, ' is ', substr($repository->head(), 0, 9), "\n\n";
        if ($working && isset($run['branch'])) {
            echo 'Landing  ', $run['branch'], ', for ', gate_seconds(time() - (int) $run['started_at']), ': ', $run['phase'], ', ', gate_seconds(time() - (int) $run['phase_at']), "\n";
            $history = GateLanding::history($repository);
            $progress = GateProgress::of($run, $history, time());
            echo $progress['says'] === '' ? '' : '         ' . $progress['says'] . "\n";
            $details = (array) ($run['details'] ?? []);
            if (isset($details['done'])) {
                $running = count((array) $details['running']);
                echo '         ', $details['done'], ' of ', (int) $details['done'] + $running + (int) $details['waiting'], ' parts done, ', $running, " running\n";
                echo '         ', implode(', ', array_slice(array_map(strval(...), (array) $details['running']), 0, 8)), "\n";
            }
        } else {
            echo "Landing  none\n";
        }
        $waiting = array_values(array_filter($live, static fn(array $ticket): bool => !$working || !self::isOf($ticket, $run)));
        echo 'Waiting  ', count($waiting), "\n";
        // Nobody knows when a landing that may be stuck ends, so no turn after it is guessed at.
        $turn = $progress['left'] ?? null;
        $whole = GateProgress::whole($history ?? []);
        foreach ($waiting as $index => $ticket) {
            echo '  ', $index + 1, '. ', $ticket['branch'] ?? $ticket['id'], ', ', gate_seconds(time() - (int) ($ticket['queued_at'] ?? time())), ', process ', $ticket['pid'] ?? '?',
            $turn === null ? '' : ', its turn in ' . GateProgress::roughly($turn), "\n";
            $turn = $turn === null || $whole === null ? null : $turn + $whole;
        }
        self::checks($repository);
        $history = GateFile::tail($repository->state('history.jsonl'), 200);
        echo "\nLast landings\n";
        foreach (array_reverse(array_slice($history, -8)) as $entry) {
            echo '  ', substr((string) $entry['at'], 11, 8), '  ', str_pad((string) $entry['result'], 9), gate_seconds((float) $entry['seconds']), '  ', $entry['branch'], ($entry['processors'] ?? '') === '' ? '' : ', ' . $entry['processors'], "\n";
            if (isset($entry['gate'])) {
                echo '            by the gate of ', $entry['gate'], "\n";
            }
        }
        $landed = array_keys(array_filter($history, static fn(array $entry): bool => $entry['result'] === 'landed'));
        $dearer = $landed === [] ? '' : GateCost::says($history[end($landed)], array_slice($history, 0, end($landed)));
        echo $dearer === '' ? '' : "\nCost\n  " . $dearer . "\n";
        $failed = array_values(array_filter($history, static fn(array $entry): bool => $entry['result'] !== 'landed'));
        if ($failed !== []) {
            $last = end($failed);
            echo "\nLast failure: ", $last['branch'], ' at ', $last['at'], ', ', $last['result'], "\n  ", str_replace("\n", "\n  ", (string) $last['text']), "\n";
            if (($last['work'] ?? '') !== '') {
                echo '  Its files: ', $last['work'], "\n";
            }
        }
        $red = GateLanding::red($repository);
        if ($red !== []) {
            echo "\nFails on ", $repository->target, ", and rejects nobody\n  ", implode("\n  ", $red), "\n";
        }
        $flaky = GateLanding::flaky($repository);
        if ($flaky !== []) {
            echo "\nFailed beside other work and passed alone\n  ", implode("\n  ", $flaky), "\n";
        }
        $memory = GateTools::memoryNote($repository->state());
        if ($memory !== null) {
            echo "\nMemory\n  ", $memory, "\n";
        }

        return 0;
    }

    /** Shows the checks of the sessions, which take turns. */
    private static function checks(GateRepository $repository): void
    {
        $checks = GateQueue::live($repository->state('checks'));
        $started = array_filter($checks, static fn(array $check): bool => isset($check['started_at']));
        echo "\nChecks   ", count($started), ' at work, ', count($checks) - count($started), " waiting\n";
        foreach ($checks as $check) {
            $name = ($check['branch'] ?? $check['id']) . ', process ' . ($check['pid'] ?? '?') . ', ';
            if (isset($check['started_at'])) {
                echo '  ', $name, 'at work for ', gate_seconds(time() - (int) $check['started_at']), ': ', $check['doing'] ?? 'starting', "\n";
            } else {
                echo '  ', $name, 'waiting for ', gate_seconds(time() - (int) ($check['queued_at'] ?? time())), "\n";
            }
        }
    }

    /**
     * Whether a ticket is the place the landing at work lands from.
     *
     * @param array<array-key,mixed> $ticket
     * @param array<array-key,mixed> $run
     */
    private static function isOf(array $ticket, array $run): bool
    {
        return ($run['ticket'] ?? '') !== '' ? ($ticket['id'] ?? null) === $run['ticket'] : ($ticket['pid'] ?? 0) === ($run['pid'] ?? null);
    }

    /**
     * Ends the landing at work, or takes a waiting one out of the line.
     *
     * Without a branch it ends only the landing of the branch that the caller's worktree is on,
     * because any other may be the work of another session.
     */
    private static function stop(GateRepository $repository, string $sourceTree, ?string $branch): int
    {
        $folder = $repository->state('queue');
        $run = GateLanding::atWork($repository);
        $working = GateQueue::isHeld($folder . '/turn.lock') && isset($run['pid']);
        if ($working && $branch === null && !self::isOn($sourceTree, (string) $run['branch'])) {
            throw self::refusedStop($repository, $sourceTree, $run);
        }
        if ($working && ($branch === null || $branch === $run['branch'])) {
            $pid = (int) $run['pid'];
            // A file of its own, because the landing writes `run.json` every second until it has ended.
            GateFile::write($repository->state(GateLanding::STOPPED), ['pid' => $pid, 'started_at' => $run['started_at'] ?? null]);
            if (!GateJob::end((string) ($run['job'] ?? ''))) {
                self::kill($pid);
            }
            $left = microtime(true) + 60;
            while (self::holds($folder, $run) && microtime(true) < $left) {
                usleep(50_000);
            }
            if (self::holds($folder, $run)) {
                @unlink($repository->state(GateLanding::STOPPED));
                throw new GateRefusal('the landing of ' . $run['branch'] . ' did not end. Run this again.');
            }
            GateFile::append($repository->state('history.jsonl'), [
                'at' => date('c'), 'branch' => $run['branch'], 'tip' => $run['tip'], 'result' => 'stopped',
                'seconds' => time() - (int) $run['started_at'], 'commit' => null, 'text' => 'Stopped during: ' . $run['phase'], 'work' => '',
            ]);
            foreach (glob($repository->state('work') . '/*-' . $pid) ?: [] as $work) {
                GateFile::removeTree($work);
            }
            GateQueue::live($folder);
            // The next landing may be at work already. It has repaired, and `run.json` is its own.
            GateQueue::betweenLandings($folder, static fn() => GateLanding::repair($repository));
            echo 'Stopped the landing of ', $run['branch'], ', during: ', $run['phase'], ".\n";

            return 0;
        }
        foreach (GateQueue::live($folder) as $ticket) {
            if ($branch !== null && ($ticket['branch'] ?? null) === $branch) {
                self::kill((int) $ticket['pid']);
                usleep(300_000);
                GateQueue::live($folder);
                echo 'Took ', $branch, " out of the line.\n";

                return 0;
            }
        }
        echo $branch === null ? "Nothing is landing.\n" : $branch . " is neither landing nor waiting.\n";

        return 0;
    }

    private static function isOn(string $worktree, string $branch): bool
    {
        return trim(GateGit::run($worktree, ['symbolic-ref', '-q', 'HEAD'])['out']) === 'refs/heads/' . $branch;
    }

    /**
     * Says whose landing a `stop` without a branch left at work.
     *
     * @param array<array-key,mixed> $run
     */
    private static function refusedStop(GateRepository $repository, string $sourceTree, array $run): GateRefusal
    {
        $branch = (string) $run['branch'];
        $worktree = trim(GateGit::run($repository->common, ['for-each-ref', '--format=%(worktreepath)', 'refs/heads/' . $branch])['out']);
        $text = "the landing at work is {$branch}'s, " . ($worktree === '' ? 'which no worktree is on' : 'the branch of ' . $worktree)
            . ', and not the one of ' . $sourceTree . '. `php tools/gate.php stop ' . $branch . '` ends it.';
        foreach (GateQueue::live($repository->state('queue')) as $ticket) {
            $waiting = (string) ($ticket['branch'] ?? '');
            if (!self::isOf($ticket, $run) && self::isOn($sourceTree, $waiting)) {
                $text .= ' ' . $waiting . ' waits, and `php tools/gate.php stop ' . $waiting . '` takes it out of the line.';
            }
        }

        return new GateRefusal($text, 2);
    }

    /** @param array<array-key,mixed> $run */
    private static function holds(string $folder, array $run): bool
    {
        foreach (GateQueue::live($folder) as $ticket) {
            if (self::isOf($ticket, $run)) {
                return true;
            }
        }

        return false;
    }

    private static function kill(int $pid): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            exec('taskkill /F /T /PID ' . $pid . ' >NUL 2>&1');
        } elseif (function_exists('posix_kill')) {
            posix_kill($pid, 9);
        }
    }
}

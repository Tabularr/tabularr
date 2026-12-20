<?php

declare(strict_types=1);

/** The check a session runs on its own worktree before it lands a branch. */
final class GateSession
{
    /** How many checks run at once. */
    private const int AT_ONCE = 2;
    /** How many processes a check runs at once. */
    private const int PROCESSES = 4;
    /** A change that more test files name than this runs only those that name it most closely, see {@see closest()}. */
    private const int NAMED_FILES = 200;
    /** How long those may take together on a quiet machine, which is a minute in the processes of a check. */
    private const float CLOSEST_SECONDS = 60.0 * self::PROCESSES;
    /** What a class counts as whose time is not known. */
    private const float UNKNOWN_SECONDS = 0.5;
    /** A query that lists every table of a database, and not one table by its name. */
    private const string LISTS_TABLES = "/sqlite_master\"?\\s+WHERE\\s+type\\s*=\\s*'table'(?!\\s+AND\\s+name\\s*=)/i";
    /** Its tests start one fixer process for each processor, over the whole tree. The check asks the fixer itself. */
    private const string STYLE_TEST = 'tests/Unit/Meta/CodeStyleTest.php';
    /** A check that waits longer than this says so, and again each time this has passed. */
    private const int WAIT_SECONDS = 1800;

    /**
     * Merges the trunk into the branch of a worktree and gives the branch's new schema steps the
     * numbers after the trunk's, as a landing does on its turn, so the branch has its final numbers
     * before it lands. It writes the renumbering commit and the merge on the branch and moves the
     * worktree to them, and it changes nothing when the trunk holds none of the branch's numbers.
     *
     * @param list<string> $args
     */
    public static function renumber(GateRepository $repository, string $tree, array $args): int
    {
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '--into=')) {
                throw new GateRefusal('renumber does not take ' . $arg . '.', 2);
            }
        }
        $tree = rtrim(str_replace('\\', '/', $tree), '/');
        $branch = trim(GateGit::run($tree, ['symbolic-ref', '--short', '-q', 'HEAD'])['out']);
        if ($branch === '' || in_array($branch, GateRepository::TRUNKS, true)) {
            throw new GateRefusal('renumber works on the branch of a worktree, and ' . $tree . ' is ' . ($branch === '' ? 'on no branch' : 'on ' . $branch) . '.', 2);
        }
        if (GateGit::run($tree, ['rev-parse', '-q', '--verify', 'MERGE_HEAD'])['exit'] === 0) {
            throw new GateRefusal('a merge is in progress in ' . $tree . '. End it with `git merge --abort`, and run renumber, which merges ' . $repository->target . ' itself.', 2);
        }
        if (trim(GateGit::out($tree, ['status', '--porcelain', '--untracked-files=no'])) !== '') {
            throw new GateRefusal('the worktree has changes that are not committed. Commit them and run renumber again.', 2);
        }
        $tip = GateGit::out($tree, ['rev-parse', 'HEAD']);
        $head = $repository->head();
        if (GateGit::isAncestor($tree, $head, $tip)) {
            echo $branch, ' already holds ', $repository->target, ' ', substr($head, 0, 9), ", so there is nothing to renumber.\n";

            return 0;
        }
        $renumbered = GateRenumber::merge($repository->common, $head, $tip, $branch, $repository->target, true);
        if ($renumbered === null) {
            echo $repository->target, ' holds none of the numbers of ', $branch, "'s steps, so there is nothing to renumber. `git merge ", $repository->target, "` brings it in.\n";

            return 0;
        }
        $lines = GateRenumber::lines($renumbered['renamed'], $renumbered['joined']);
        $message = "Merge branch '" . $repository->target . "' into " . $branch . "\n\n" . implode("\n", $lines) . "\n";
        $stale = "A development data root that applied a step under its old number no longer matches the branch. Throw it away and start a new one.\n";
        if ($renumbered['tree'] === null) {
            self::leaveConflicts($repository, $tree, $branch, $head, $renumbered, $message, $lines);
            echo $stale;

            // The branch has its numbers, and the session has files to settle before the merge is done.
            return 1;
        }
        $merge = GateGit::out($tree, ['commit-tree', $renumbered['tree'], '-p', $renumbered['commit'], '-p', $head, '-F', '-'], [], $message);
        self::moveTo($tree, $branch, $merge);
        echo $branch, ' is now ', substr($merge, 0, 9), ', ', $repository->target, ' ', substr($head, 0, 9), ' merged in, with its steps renumbered by ', substr($renumbered['commit'], 0, 9), ":\n  ", implode("\n  ", $lines), "\n", $stale;

        return 0;
    }

    /**
     * Moves the branch to the renumbering and merges the trunk in the worktree, with the migrators
     * and the joined schema files written as the gate has them, and leaves the other conflicts for
     * the session to settle.
     *
     * @param array{commit: string, tree: string|null, renamed: array<string,string>, joined: list<string>, conflicts: array<string,string>, written: array<string,string>} $renumbered
     * @param list<string> $lines
     */
    private static function leaveConflicts(GateRepository $repository, string $tree, string $branch, string $head, array $renumbered, string $message, array $lines): void
    {
        self::moveTo($tree, $branch, $renumbered['commit']);
        $merged = GateGit::run($tree, ['merge', '--no-ff', '--no-commit', '-m', rtrim($message), $head]);
        if (GateGit::run($tree, ['rev-parse', '-q', '--verify', 'MERGE_HEAD'])['exit'] !== 0) {
            throw new GateRefusal($branch . ' has its steps renumbered by ' . substr($renumbered['commit'], 0, 9) . ', but git could not start the merge of ' . $repository->target . ': ' . trim($merged['err'] . ' ' . $merged['out']));
        }
        foreach ($renumbered['written'] as $path => $text) {
            GateFile::put($tree . '/' . $path, $text);
            GateGit::out($tree, ['add', '--', $path]);
        }
        echo $branch, ' is now ', substr($renumbered['commit'], 0, 9), ', which renumbers its steps:', "\n  ", implode("\n  ", $lines), "\n";
        echo 'The merge of ', $repository->target, ' ', substr($head, 0, 9), " is under way in the worktree, with the steps, SCHEMA_VERSION, and the joined files settled. These files conflict for you to settle:\n";
        foreach ($renumbered['conflicts'] as $path => $why) {
            echo '  ', $path, $why === '' ? '' : ', because ' . $why, "\n";
        }
        echo "Settle them, `git add` them, and `git commit` finishes the merge.\n";
    }

    private static function moveTo(string $tree, string $branch, string $commit): void
    {
        $moved = GateGit::run($tree, ['merge', '--ff-only', '-q', $commit]);
        if ($moved['exit'] !== 0) {
            throw new GateRefusal('git could not move ' . $branch . ' to ' . substr($commit, 0, 9) . ': ' . trim($moved['err'] . ' ' . $moved['out']));
        }
    }

    /**
     * Runs the check when all but one of those asked for before it have ended.
     *
     * @param list<string> $args test files to run in place of those the check chooses
     */
    public static function check(GateRepository $repository, string $tree, array $args): int
    {
        $tree = rtrim(str_replace('\\', '/', $tree), '/');
        $keepsGoing = in_array('--keep-going', $args, true);
        $args = array_values(array_diff($args, ['--keep-going']));
        foreach ($args as $file) {
            if (!is_file($tree . '/' . $file)) {
                throw new GateRefusal($file . ' is not a file of ' . $tree . '.', 2);
            }
        }
        $job = GateJob::enter(true);
        $limits = GateFile::read($repository->state('limits.json'));
        $asked = time();
        $says = (int) ($limits['wait'] ?? self::WAIT_SECONDS);
        $folder = $repository->state('checks');
        $branch = trim(GateGit::run($tree, ['branch', '--show-current'])['out']);
        $ticket = GateQueue::join($folder, ['branch' => $branch === '' ? basename($tree) : $branch]);
        try {
            $said = 0;
            $ticket->waitBehind(self::AT_ONCE, static function (int $ahead) use ($asked, $says, &$said): void {
                $waited = time() - $asked;
                if ($said === 0) {
                    echo 'gate: ', $ahead, ' checks are before this one, and ', self::AT_ONCE, " run at once. `php tools/gate.php status` shows them.\n";
                    $said = 1;
                } elseif ($waited >= $said * $says) {
                    echo 'gate: this check has waited ', gate_seconds($waited), ', longer than ', gate_seconds($says), ', and ', $ahead, " are still before it.\n";
                    $said = intdiv($waited, max(1, $says)) + 1;
                }
            });
            $ticket->note('started_at', time());
            $ticket->note('doing', self::PROCESSES . ' processes');

            return self::run($repository, $tree, $args, $job['priority'], $keepsGoing);
        } finally {
            $ticket->leave();
        }
    }

    /**
     * Where a check keeps its output, which the next check of the same tree replaces.
     *
     * It is a folder of the tree under the system temp, named by the tree's folder and a hash of
     * its whole path, so nothing of a check lands in the checkout and two trees never share one.
     */
    public static function workFolder(string $tree, string $systemTemp): string
    {
        $tree = strtolower(rtrim(str_replace('\\', '/', $tree), '/'));

        return rtrim(str_replace('\\', '/', $systemTemp), '/') . '/tabularr-gate-check/' . basename($tree) . '-' . substr(md5($tree), 0, 8);
    }

    /** @param list<string> $args */
    private static function run(GateRepository $repository, string $tree, array $args, string $priority, bool $keepsGoing): int
    {
        $base = GateGit::out($tree, ['merge-base', 'refs/heads/' . $repository->target, 'HEAD']);
        // A schema number a branch in the line takes too is said before the tests, so it is renumbered before a wait.
        $branch = trim(GateGit::run($tree, ['symbolic-ref', '--short', '-q', 'HEAD'])['out']);
        $tip = GateGit::out($tree, ['rev-parse', 'HEAD']);
        $trunk = GateGit::out($tree, ['rev-parse', 'refs/heads/' . $repository->target]);
        $claims = [...GateRenumber::warnings($repository->common, $repository->target, $trunk, $tip), ...GateQueue::schemaClaims($repository->common, $branch, $tip, $trunk, GateQueue::live($repository->state('queue')))];
        foreach ($claims as $line) {
            echo $line, "\n";
        }
        // A check of the files it is given by name says nothing of the rest, so it reads no commit.
        $files = $args === [] ? GateChecked::tree($tree) : null;
        $blobs = self::blobs($tree);
        $changes = [];
        $then = GateGit::blobs($tree, $base);
        foreach ($then + $blobs as $path => $_) {
            if (($then[$path] ?? null) !== ($blobs[$path] ?? null)) {
                $changes[(string) $path] = !isset($then[$path]) ? 'A' : (isset($blobs[$path]) ? 'M' : 'D');
            }
        }
        $work = self::workFolder($tree, sys_get_temp_dir());
        GateFile::removeTree($work);
        $emptied = GateTests::boundCompiled($tree);
        if ($emptied !== null) {
            echo 'gate: ', $emptied, "\n";
        }
        $check = new GateCheck($tree, $work, $repository->state(), self::PROCESSES, room: static fn(): int => self::PROCESSES);
        [$only, $of] = $args === [] ? self::chosen($check->tests, $tree, $changes, (int) (GateFile::read($repository->state('limits.json'))['named'] ?? self::NAMED_FILES)) : [array_values($args), 'named on the command line'];
        echo 'gate: ', count($changes), ' files differ from ', $repository->target, ' ', substr($base, 0, 9), '. ', count($only), ' test files: ', $of, '. ', self::PROCESSES, ' processes, ', $priority, ".\n";
        $naming = $check->tools->namingAddedTypes($base, $changes);
        if ($naming['unread'] !== null) {
            echo 'gate: PHPStan reads only the changed files, because ', $naming['unread'], "\n";
        } elseif ($naming['types'] !== []) {
            echo count($naming['types']) === 1
                ? 'gate: the branch adds the connection type ' . $naming['types'][0] . ', so PHPStan also reads the ' . count($naming['files']) . " files under src/ that name it.\n"
                : 'gate: the branch adds the connection types ' . implode(', ', $naming['types']) . ', so PHPStan also reads the ' . count($naming['files']) . " files under src/ that name one of them.\n";
        }
        $outcome = $check->run(
            $changes,
            $only,
            isTheBranchs: $keepsGoing ? null : static fn(GateFailure $failure): bool => true,
            tools: $check->tools->onChanged($changes, $naming['files']),
        );
        if ($outcome->ended !== null) {
            echo "\n", $outcome->ended->name, "\n", $outcome->ended->message, "\n";
            echo "\nThe check ended there. These had not run to their end: ", $outcome->notRun, ".\nRun it with --keep-going to run everything.\n";
            $more = array_filter($outcome->failures, static fn(GateFailure $failure): bool => $failure !== $outcome->ended);
            if ($more !== []) {
                echo count($more), ' more failed and did not run again: ', implode(', ', array_map(static fn(GateFailure $failure): string => $failure->name, $more)), "\n";
            }

            return GateRefusal::REJECTED;
        }
        if ($outcome->failures !== [] || $outcome->missing() !== []) {
            $check->confirm($outcome);
        }
        if ($outcome->total === 0 && $only !== []) {
            throw new GateRefusal('the tests could not be listed.');
        }
        foreach ($outcome->flaky as $failure) {
            echo 'gate: ', $failure->name, " failed beside the other tests and passed alone.\n";
        }
        $used = GateJob::used();
        echo sprintf(
            "gate: ran %d tests%s in %s%s.\n",
            $outcome->tests,
            $outcome->tools === [] ? '' : ', ' . implode(', ', $outcome->tools),
            gate_seconds($outcome->seconds),
            $used === null ? '' : ', ' . round($used['user'] + $used['kernel']) . ' processor seconds',
        );
        foreach ($outcome->notSetUp as $sentence) {
            echo 'gate: ', $sentence, "\n";
        }
        if ($outcome->failures === []) {
            // Files edited while the check ran were read partly as they were and partly as they are.
            if ($files !== null && $branch !== '' && GateChecked::tree($tree) === $files) {
                GateChecked::record($repository, $branch, $tip, $files);
            }
            echo "gate: all passed.\n";

            return 0;
        }
        foreach ($outcome->failures as $failure) {
            echo "\n", $failure->name, "\n", $failure->message, "\n";
        }
        echo "\n", count($outcome->failures), " failed or did not end. A landing asks ", $repository->target, " about each one, and this check does not.\n";
        $failed = array_filter($outcome->failures, static fn(GateFailure $failure): bool => $failure->alone !== GateAnswer::Unfinished && $failure->alone !== GateAnswer::Hung);

        return $failed === [] ? GateRefusal::INCOMPLETE : GateRefusal::REJECTED;
    }

    /**
     * What each path of the working tree holds, with the edits that are not committed.
     *
     * @return array<string,string>
     */
    private static function blobs(string $tree): array
    {
        $blobs = [];
        foreach (explode("\0", GateGit::run($tree, ['ls-files', '-s', '-z'])['out']) as $line) {
            $tab = strpos($line, "\t");
            if ($tab !== false) {
                $blobs[substr($line, $tab + 1)] = explode(' ', $line)[1];
            }
        }
        $paths = [];
        foreach (['-m', '-o', '-d'] as $kind) {
            $args = ['ls-files', '-z', $kind, ...($kind === '-o' ? ['--exclude-standard'] : [])];
            foreach (array_filter(explode("\0", GateGit::run($tree, $args)['out'])) as $path) {
                $paths[$path] = true;
            }
        }
        $there = array_values(array_filter(array_map(strval(...), array_keys($paths)), static fn(string $path): bool => is_file($tree . '/' . $path)));
        $hashes = $there === [] ? [] : (preg_split('/\R/', GateGit::out($tree, ['hash-object', '--stdin-paths'], [], implode("\n", $there) . "\n")) ?: []);
        foreach ($there as $index => $path) {
            $blobs[$path] = $hashes[$index] ?? '';
        }
        foreach (array_keys($paths) as $path) {
            if (!is_file($tree . '/' . $path)) {
                unset($blobs[$path]);
            }
        }

        return $blobs;
    }

    /**
     * The test files a check runs, with what they are.
     *
     * @param array<string,string> $changes
     * @return array{list<string>, string}
     */
    private static function chosen(GateTests $tests, string $tree, array $changes, int $most): array
    {
        $wide = array_fill_keys(GateCheck::repositoryWide(), true);
        $paths = array_map(strval(...), array_keys($changes));
        $names = self::names($paths);
        $sources = [];
        foreach ($paths as $path) {
            if (str_ends_with($path, '.php') && is_file($tree . '/' . $path)) {
                $sources[$path] = (string) file_get_contents($tree . '/' . $path);
            }
        }
        $loaders = self::handLoaders($tree, $paths);
        $loaderNames = $loaders === [] ? null : self::names($loaders);
        $counts = ['changed' => [], 'guard' => [], 'named' => []];
        $texts = [];
        foreach ($tests->files() as $file) {
            $seconds = $tests->seconds($file);
            $text = (string) file_get_contents($tree . '/' . $file);
            $kind = match (true) {
                isset($changes[$file]) => 'changed',
                isset($wide[$file]), $tests->rejectedLately($file), $tests->isGuard($file) && ($seconds === null || $seconds < GateTests::SLOW_SECONDS) => 'guard',
                self::readsAChangedFolder(self::declaredFolders($text), $paths) => 'guard',
                self::readsAChangedConstant(self::declaredConstants($text), $sources) => 'guard',
                self::listsEveryTable($paths, $text) => 'guard',
                $loaderNames !== null && self::isNamed($loaderNames, $file, $text) => 'guard',
                self::isNamed($names, $file, $text) => 'named',
                default => null,
            };
            if ($kind !== null && ($file !== self::STYLE_TEST || $kind === 'changed' || isset($changes['.php-cs-fixer.dist.php']))) {
                $counts[$kind][] = $file;
                if ($kind === 'named') {
                    $texts[$file] = $text;
                }
            }
        }
        $of = count($counts['changed']) . ' changed, ' . count($counts['guard']) . ' guards, ';
        if (count($counts['named']) > $most) {
            $closest = self::closest($paths, $texts, static fn(string $file): float => $tests->seconds($file) ?? self::UNKNOWN_SECONDS, self::CLOSEST_SECONDS);
            $of .= count($closest) . ' of the ' . count($counts['named']) . ' that name what changed, those that name it most closely, because that is more than ' . $most . ', and a landing runs the rest';
            $counts['named'] = $closest;
        } else {
            $of .= count($counts['named']) . ' that name what changed';
        }

        return [array_merge(...array_values($counts)), $of];
    }

    /**
     * The test files that name a change most closely, as many as the seconds allow.
     *
     * A changed file that three tests name is what those three are about, and one that a thousand name,
     * such as the settings registry, says little of any of them. So the files of the change are taken
     * in the order of how few tests name them, and their tests with them, while each still fits in the seconds.
     *
     * @param list<string> $paths the changed paths
     * @param array<string,string> $texts the text of each test file that names one of them
     * @param Closure(string): float $seconds how long a test file takes
     * @return list<string>
     */
    public static function closest(array $paths, array $texts, Closure $seconds, float $most): array
    {
        $naming = [];
        foreach ($paths as $path) {
            $names = self::names([$path]);
            $stem = basename($path, '.php');
            $files = array_keys(array_filter(
                $texts,
                // Every pattern holds the stem, and a search for plain text is many times as fast.
                static fn(string $text, string $file): bool => str_contains($text, $stem) && self::isNamed($names, $file, $text),
                ARRAY_FILTER_USE_BOTH,
            ));
            if ($files !== []) {
                $naming[] = $files;
            }
        }
        usort($naming, static fn(array $one, array $other): int => count($one) <=> count($other));
        $closest = [];
        $used = 0.0;
        foreach (array_merge(...$naming) as $file) {
            if (isset($closest[$file])) {
                continue;
            }
            $takes = $seconds($file);
            if ($used + $takes <= $most) {
                $used += $takes;
                $closest[$file] = true;
            }
        }

        return array_keys($closest);
    }

    /**
     * What a test file holds that names a changed path: the full name of its class, or the name of its file.
     *
     * @param list<string> $paths
     * @return array{anywhere: list<string>, beside: array<string,list<string>>} patterns, and those for the files of one folder, which need no import
     */
    public static function names(array $paths): array
    {
        $names = ['anywhere' => [], 'beside' => []];
        foreach ($paths as $path) {
            $file = basename($path);
            if (preg_match('~^(src|tests)/(?!Web/Views/)(.+)\.php$~', $path, $match) === 1) {
                $class = implode('\\\\{1,2}', array_map(static fn(string $part): string => preg_quote($part, '/'), explode('/', $match[2])));
                $names['anywhere'][] = '(?<!\w)' . ($match[1] === 'src' ? 'App' : 'Tests') . '\\\\{1,2}' . $class . '(?!\w)';
                if ($match[1] === 'tests') {
                    $names['beside'][dirname($path)][] = '(?<![\w\\\\])' . preg_quote(basename($path, '.php'), '/') . '(?!\w)';
                }
            }
            if (strlen($file) > 5) {
                $names['anywhere'][] = '(?<![\w.-])' . preg_quote($file, '/') . '(?![\w-])';
            }
        }

        return $names;
    }

    /**
     * The scripts directly under bin/ and web/ that require a changed path by hand, or are one.
     *
     * Such a script runs the files it requires with no autoloader, as bin/disk-answer.php runs
     * ShareRootCheck.php under `php -n`, so a change to one of them, or to a file one of them
     * requires by hand in turn, can break the script though no test names the changed file. A
     * check runs the tests that name such a script with the guards. Only a require of a path
     * built from `__DIR__` is followed, and a file under vendor/ is not, because the autoloader
     * it loads is the one way a script reaches every other class.
     *
     * @param list<string> $paths the changed paths
     * @return list<string> the scripts, from the repository's root
     */
    public static function handLoaders(string $tree, array $paths): array
    {
        $tree = rtrim(str_replace('\\', '/', $tree), '/');
        $changed = array_fill_keys($paths, true);
        $loaders = [];
        foreach (['bin', 'web'] as $folder) {
            foreach (glob($tree . '/' . $folder . '/*.php') ?: [] as $script) {
                $script = $folder . '/' . basename($script);
                if (array_any(self::loadedByHand($tree, $script), static fn(string $path): bool => isset($changed[$path]))) {
                    $loaders[] = $script;
                }
            }
        }

        return $loaders;
    }

    /**
     * A script and every file it requires by hand, and those they require in turn.
     *
     * @return list<string> paths from the repository's root
     */
    private static function loadedByHand(string $tree, string $script): array
    {
        $seen = [];
        $waiting = [$script];
        while ($waiting !== []) {
            $path = array_pop($waiting);
            if (isset($seen[$path]) || str_starts_with($path, 'vendor/')) {
                continue;
            }
            $seen[$path] = true;
            preg_match_all("~\b(?:require|include)(?:_once)?\s*\(?\s*__DIR__\s*\.\s*'([^']+)'~", (string) @file_get_contents($tree . '/' . $path), $found);
            foreach ($found[1] as $relative) {
                $parts = [];
                foreach (explode('/', dirname($path) . '/' . ltrim($relative, '/')) as $part) {
                    if ($part === '..') {
                        array_pop($parts);
                    } elseif ($part !== '.' && $part !== '') {
                        $parts[] = $part;
                    }
                }
                $waiting[] = implode('/', $parts);
            }
        }

        return array_map(strval(...), array_keys($seen));
    }

    /**
     * The folders a test class declares it reads whole, with `#[ReadsFolders('src/Web/Views', ...)]`
     * of tests/Support/ReadsFolders.php, read from its text so that the check loads no test.
     *
     * @return list<string> each folder from the repository's root, without a slash at either end
     */
    public static function declaredFolders(string $text): array
    {
        if (preg_match('/#\[\s*(?:\\\\?Tests\\\\Support\\\\)?ReadsFolders\s*\(([^)]*)\)\s*\]/', $text, $attribute) !== 1) {
            return [];
        }
        preg_match_all('/\'([^\']+)\'|"([^"]+)"/', $attribute[1], $quoted, PREG_SET_ORDER);

        return array_values(array_map(static fn(array $match): string => trim($match[2] ?? $match[1], '/'), $quoted));
    }

    /**
     * Whether a changed path is in a folder the test declares it reads, or below one. Such a test
     * can fail on a file that does not name it, so a check runs it with the guards, whatever the
     * count of tests that name what changed. FormsWithSecretsPostTest reads every view that way, and
     * a check that did not choose it for a changed view passed a form the landing then refused.
     *
     * @param list<string> $declared folders from {@see self::declaredFolders()}
     * @param list<string> $paths the changed paths
     */
    public static function readsAChangedFolder(array $declared, array $paths): bool
    {
        return array_any($declared, static fn(string $folder): bool => array_any($paths, static fn(string $path): bool => str_starts_with($path, $folder . '/')));
    }

    /**
     * The folder and the names of the constants a test class declares it reads from every PHP file
     * of that folder, with `#[ReadsConstants('src', 'FILE_NAME', ...)]` of tests/Support/ReadsConstants.php,
     * read from its text so that the check loads no test.
     *
     * @return array{folder: string, names: list<string>}|null
     */
    public static function declaredConstants(string $text): ?array
    {
        if (preg_match('/#\[\s*[\w\x5c]*?ReadsConstants\s*\(([^)]*)\)\s*\]/', $text, $attribute) !== 1) {
            return null;
        }
        preg_match_all('/\'([^\']+)\'|"([^"]+)"/', $attribute[1], $quoted, PREG_SET_ORDER);
        $values = array_map(static fn(array $match): string => $match[2] ?? $match[1], $quoted);
        if (count($values) < 2) {
            return null;
        }

        return ['folder' => trim(array_shift($values), '/'), 'names' => array_values($values)];
    }

    /**
     * Whether a changed PHP file in the declared folder, or below it, declares a constant of one of
     * the declared names. Such a test reads that constant from a class that need not name the test,
     * so a check runs it with the guards. WindowsDataDeletionTest reads every `FILE_NAME` under src,
     * and a check that did not choose it passed a branch that added one the landing then refused.
     *
     * @param array{folder: string, names: list<string>}|null $declared from {@see self::declaredConstants()}
     * @param array<string,string> $sources the text of each changed PHP file that is still there
     */
    public static function readsAChangedConstant(?array $declared, array $sources): bool
    {
        if ($declared === null) {
            return false;
        }
        $pattern = '/\bconst\s+(?:[\w\x5c|?]+\s+)?(?:' . implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), $declared['names'])) . ')\s*=/';

        return array_any(
            $sources,
            static fn(string $text, int|string $path): bool => str_starts_with((string) $path, $declared['folder'] . '/') && preg_match($pattern, $text) === 1,
        );
    }

    /**
     * Whether a test lists every table of a database while a changed path is part of the schema.
     * Such a test checks a rule against the whole schema, such as the names of tables, the confirm
     * of a new database, or the columns the support export must clear, so a new table can fail it
     * however few tests name what changed. A query of one table, which ends in `AND name =`,
     * checks no such rule.
     *
     * @param list<string> $paths the changed paths
     */
    public static function listsEveryTable(array $paths, string $text): bool
    {
        return array_any($paths, static fn(string $path): bool => str_starts_with($path, 'src/Core/Database/Schema/') || str_starts_with($path, 'src/Core/Database/Migration/'))
            && preg_match(self::LISTS_TABLES, $text) === 1;
    }

    /** @param array{anywhere: list<string>, beside: array<string,list<string>>} $names */
    public static function isNamed(array $names, string $file, string $text): bool
    {
        // A pattern of some hundred names is more than the engine compiles.
        return array_any(
            array_chunk([...$names['anywhere'], ...($names['beside'][dirname($file)] ?? [])], 60),
            static fn(array $chunk): bool => preg_match('/' . implode('|', $chunk) . '/', $text) === 1,
        );
    }
}

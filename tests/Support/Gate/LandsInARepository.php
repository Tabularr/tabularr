<?php

declare(strict_types=1);

namespace Tests\Support\Gate;

use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A repository whose branches land with the real command and stand-ins for PHPUnit and PHPStan.
 *
 * The stand-in PHPUnit fails a test file that holds `FAILS`, fails one that holds `LOAD` while
 * it runs beside another, and sleeps in one that holds `SLEEPS`, until a file `wake` is there. It sleeps for as long as a
 * test waits for anything here, five minutes, because one that woke by itself after a minute let a landing go on that the
 * test still held on a busy computer. A file that holds `FAILS n` fails
 * the first n runs, one that holds `HANGS n` hangs in them, and `HANGS` alone always hangs. One that
 * holds `BESIDE n` waits for a sleeper, fails the first n runs, or each, that have another PHPUnit process beside
 * them, and wakes the sleepers when it passes. One that holds `ENDS` ends the process before its test. One that holds `TWO` has a second test, which fails
 * when the file holds `ALSO`. A file `list-fails-once` makes it fail its first list.
 */
trait LandsInARepository
{
    use CreatesTemporaryDirectories;

    private const string PHPUNIT = <<<'PHP'
        <?php
        $args = $argv;
        $value = static function (string $name) use ($args): ?string {
            $at = array_search($name, $args, true);
            return $at === false ? null : $args[$at + 1];
        };
        $list = $value('--list-tests-xml');
        if ($list !== null) {
            if (is_file('list-fails-once') && @mkdir('../listed')) { exit(255); }
            $xml = '';
            foreach (glob('tests/Unit/*Test.php') as $file) {
                $xml .= '<testClass name="x" file="' . getcwd() . '/' . $file . "\">\n";
                foreach (str_contains(file_get_contents($file), 'TWO') ? ['testIt', 'testAlso'] : ['testIt'] as $test) {
                    $xml .= '<testMethod id="Tests\Unit\\' . basename($file, '.php') . '::' . $test . "\" name=\"x\"/>\n";
                }
                $xml .= "</testClass>\n";
            }
            file_put_contents($list, $xml);
            exit(0);
        }
        $report = fopen(GATE_REPORT_FILE, 'w');
        @mkdir('../live');
        $live = fopen('../live/' . getmypid(), 'c');
        flock($live, LOCK_EX);
        $isBeside = static function (): bool {
            foreach (glob('../live/*') as $path) {
                $other = basename($path) === (string) getmypid() ? false : fopen($path, 'c');
                if ($other !== false && !flock($other, LOCK_EX | LOCK_NB)) { return true; }
            }
            return false;
        };
        $files = file($value('--test-files-file'), FILE_IGNORE_NEW_LINES);
        $say = static fn(mixed ...$line): int|false => fwrite($report, json_encode($line) . "\n");
        $exit = 0;
        $only = $value('--test-id-filter-file') === null ? null : file($value('--test-id-filter-file'), FILE_IGNORE_NEW_LINES);
        $ran = 0;
        foreach ($files as $file) {
            $class = 'Tests\Unit\\' . basename($file, '.php');
            $id = $class . '::testIt';
            $text = file_get_contents($file);
            if (str_contains($text, 'ENDS')) { exit(255); }
            $also = $class . '::testAlso';
            if (str_contains($text, 'TWO') && $only !== null && !in_array($id, $only, true)) {
                $ran++;
                $say('s', $also);
                if (str_contains($text, 'ALSO')) { $say('x', $also, 'failed', 'it fails too'); $exit = 1; }
                $say('e', $also);
                continue;
            }
            if ($only !== null && !in_array($id, $only, true)) { continue; }
            $ran++;
            $say('s', $id);
            if (str_contains($text, 'SLEEPS')) { touch('../asleep'); for ($i = 0; $i < 3000 && !is_file('../wake'); $i++) { usleep(100_000); clearstatcache(); } }
            if (str_contains($text, 'CRASHES')) { exit(255); }
            $runs = getcwd() . '/../runs-' . basename($file);
            file_put_contents($runs, '.', FILE_APPEND);
            clearstatcache();
            $due = static fn(string $word): bool => preg_match('/' . $word . ' ?(\d*)/', $text, $match) === 1 && ($match[1] === '' || filesize($runs) <= (int) $match[1]);
            if ($due('HANGS')) { sleep(60); }
            for ($i = 0; str_contains($text, 'BESIDE') && $i < 3000 && !is_file('../asleep'); $i++) { usleep(100_000); clearstatcache(); }
            $isBesideNow = str_contains($text, 'BESIDE') && $isBeside();
            if (str_contains($text, 'BESIDE') && !($isBesideNow && $due('BESIDE'))) { touch('../wake'); }
            if (($isBesideNow && $due('BESIDE')) || $due('FAILS') || (str_contains($text, 'LOAD') && !in_array('--test-id-filter-file', $args, true))) {
                $say('x', $id, 'failed', 'it fails');
                $exit = 1;
            }
            $say('e', $id);
            if (str_contains($text, 'TWO') && ($only === null || in_array($also, $only, true))) {
                $say('s', $also);
                if (str_contains($text, 'ALSO')) { $say('x', $also, 'failed', 'it fails too'); $exit = 1; }
                $say('e', $also);
            }
            $say('c', $file, 0.01);
        }
        if ($ran === 0) { echo "No tests executed!\n"; }
        $say('z');
        exit($exit);
        PHP;

    /**
     * Finds a problem where `src/A.php` holds `WRONG`, one for each, and one in no file in the first run where it holds `ODD`.
     * It runs out of memory where it holds `STARVES`, and a worker of it does where it holds `WORKER`.
     *
     * It adds a line to `phpstan-runs` beside the repository, with whether its cache is of this configuration.
     */
    private const string PHPSTAN = <<<'PHP'
        <?php
        $text = file_get_contents('src/A.php');
        $cache = getenv('TMPDIR') . '/phpstan/resultCache.php';
        $configuration = is_file('phpstan.neon') ? file_get_contents('phpstan.neon') : '';
        file_put_contents('../phpstan-runs', (is_file($cache) && file_get_contents($cache) === $configuration ? 'warm' : 'cold') . "\n", FILE_APPEND);
        @mkdir(dirname($cache));
        file_put_contents($cache, $configuration);
        if (str_contains($text, 'BREAKS')) { exit(255); }
        if (str_contains($text, 'STARVES')) { echo 'PHP Fatal error:  Allowed memory size of 1073741824 bytes exhausted (tried to allocate 134217728 bytes)'; exit(255); }
        $odd = str_contains($text, 'ODD') && @mkdir('../odd-said') ? ['A worker said nothing.'] : [];
        if (str_contains($text, 'WORKER')) { $odd = ['Child process error: Allowed memory size of 1073741824 bytes exhausted']; }
        $wrong = array_fill(0, substr_count($text, 'WRONG'), ['message' => 'It is wrong.', 'identifier' => 'x']);
        echo json_encode(['files' => $wrong === [] ? [] : ['src/A.php' => ['messages' => $wrong]], 'errors' => $odd]);
        exit($wrong === [] && $odd === [] ? 0 : 1);
        PHP;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('gate-landing'));
        $repo = $this->root . '/repo';
        mkdir($repo, 0o777, true);
        $this->git('init', '-q', '-b', 'develop');
        $this->git('config', 'user.name', 'Gate');
        $this->git('config', 'user.email', 'gate@example.com');
        $this->git('config', 'commit.gpgsign', 'false');
        $this->commit([
            '.gitignore' => "var/\n",
            '.gitattributes' => "* text=auto eol=lf\nCHANGELOG.md merge=union\n",
            'CHANGELOG.md' => "# Changelog\n",
            'src/A.php' => "<?php\n",
            'tests/Unit/OneTest.php' => "<?php // passes\n",
            'tests/Unit/TwoTest.php' => "<?php // passes\n",
            'vendor/bin/phpunit' => self::PHPUNIT,
            'node_modules/eslint/bin/eslint.js' => 'console.log(JSON.stringify([{filePath: "a.js", messages: []}]));',
            'node_modules/stylelint/bin/stylelint.mjs' => 'console.error(JSON.stringify([{source: "a.css", warnings: []}]));',
            'vendor/bin/php-cs-fixer' => '<?php $ugly = array_values(array_filter(array_slice($argv, 2), static fn($file) => is_file($file) && str_contains(file_get_contents($file), "UGLY"))); echo json_encode(["files" => array_map(static fn($file) => ["name" => $file], $ugly)]); exit($ugly === [] ? 0 : 8);',
            'vendor/bin/phpstan' => self::PHPSTAN,
        ], 'base');
        $times = [];
        foreach (['One', 'Two', 'Three', 'Four', 'Five'] as $name) {
            $times['tests/Unit/' . $name . 'Test.php'] = 0.01;
        }
        \GateFile::write($this->state('quiet-times.json'), $times);
    }

    /**
     * Git marks its objects read-only, and Windows then refuses to delete them.
     *
     * A check keeps its output under the system temp rather than in its tree, so the output of
     * every tree a test checked is removed here, or each run of these tests would leave folders there.
     * On Windows a tree's compiled PHP holds junctions, which a plain walk of the tree cannot remove.
     */
    protected function tearDown(): void
    {
        foreach ([...glob($this->root . '/*', GLOB_ONLYDIR) ?: [], ...glob($this->root . '/*/*', GLOB_ONLYDIR) ?: []] as $tree) {
            \GateCompiled::forget($tree);
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                chmod($item->getPathname(), 0o666);
            }
        }
        foreach (glob($this->root . '/*', GLOB_ONLYDIR) ?: [] as $tree) {
            $work = \GateSession::workFolder($tree, sys_get_temp_dir());
            if (!is_dir($work)) {
                continue;
            }
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                if ($entry instanceof \SplFileInfo) {
                    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
                }
            }
            @rmdir($work);
        }
    }

    /** Ends a test process that says nothing for this long, where the gate waits five minutes. */
    private function endQuietTestsAfter(int $seconds): void
    {
        \GateFile::write($this->state('limits.json'), ['quiet' => $seconds]);
    }

    /** @param array<string,string> $files */
    private function branch(string $name, array $files, string $from = 'develop'): void
    {
        $this->git('worktree', 'add', '-q', '-b', $name, $this->root . '/' . $name, $from);
        foreach ($files as $path => $text) {
            $file = $this->root . '/' . $name . '/' . $path;
            @mkdir(dirname($file), 0o777, true);
            $text === '' ? unlink($file) : file_put_contents($file, $text);
        }
        $this->gitIn($this->root . '/' . $name, 'add', '-A');
        $this->gitIn($this->root . '/' . $name, 'commit', '-q', '-m', $name);
    }

    /** @param array<string,string> $files */
    private function commit(array $files, string $message): void
    {
        foreach ($files as $path => $text) {
            @mkdir(dirname($this->root . '/repo/' . $path), 0o777, true);
            file_put_contents($this->root . '/repo/' . $path, $text);
        }
        $this->git('add', '-A', '-f');
        $this->git('commit', '-q', '-m', $message);
    }

    private function head(): string
    {
        return trim($this->git('rev-parse', 'develop'));
    }

    private function state(string $name): string
    {
        return \GateRepository::of($this->root . '/repo')->state($name);
    }

    private function git(string ...$args): string
    {
        return $this->gitIn($this->root . '/repo', ...$args);
    }

    private function gitIn(string $folder, string ...$args): string
    {
        $result = \GateGit::run($folder, array_values($args), ['GIT_CONFIG_NOSYSTEM' => '1']);
        self::assertSame(0, $result['exit'], implode(' ', $args) . ': ' . $result['err']);

        return $result['out'];
    }

    /** @return array{exit: int, out: string} */
    private function land(string $branch, string ...$options): array
    {
        return $this->gate('land', $branch, '--message=Merge branch ' . $branch, ...$options);
    }

    /** @return array{exit: int, out: string} */
    private function gate(string ...$args): array
    {
        $output = $this->root . '/gate.out';
        $exit = \GateProcess::runToEnd($this->command(...$args), $this->root, $output, 900);

        return ['exit' => $exit, 'out' => (string) file_get_contents($output)];
    }

    /** @return resource */
    private function start(string $branch, string ...$options)
    {
        return $this->startCommand($branch, $this->command('land', $branch, '--message=Merge branch ' . $branch, ...$options));
    }

    /**
     * @param list<string> $command
     * @return resource
     */
    private function startCommand(string $name, array $command)
    {
        $process = proc_open(
            $command,
            [1 => ['file', $this->root . '/' . $name . '.out', 'w'], 2 => ['file', $this->root . '/' . $name . '.err', 'w']],
            $pipes,
            $this->root,
            \GateProcess::environment([]),
        );
        self::assertIsResource($process);

        return $process;
    }

    /**
     * Runs a command in the worktree of a branch.
     *
     * @return array{exit: int, out: string}
     */
    private function gateIn(string $worktree, string ...$args): array
    {
        return $this->gate('--repo=' . $this->root . '/' . $worktree, ...$args);
    }

    /** @return list<string> the command, in the checkout of develop unless it names a worktree */
    private function command(string ...$args): array
    {
        $repo = str_starts_with($args[0] ?? '', '--repo=') ? [] : ['--repo=' . $this->root . '/repo'];

        return [PHP_BINARY, '-d', 'xdebug.mode=off', dirname(__DIR__, 3) . '/tools/gate.php', '--here', ...$repo, ...array_values($args)];
    }

    private function waitForTickets(string $folder, int $count): void
    {
        $until = microtime(true) + 300;
        while (count(\GateQueue::live($this->state($folder))) !== $count) {
            self::assertLessThan($until, microtime(true), $folder . ' did not hold ' . $count);
            usleep(20_000);
        }
    }

    private function waitFor(string $file): void
    {
        $until = microtime(true) + 300;
        while (!is_file($file)) {
            self::assertLessThan($until, microtime(true), $file . ' did not appear.');
            usleep(20_000);
            clearstatcache();
        }
    }
}

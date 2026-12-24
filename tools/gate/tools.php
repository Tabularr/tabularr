<?php

declare(strict_types=1);

/** What a linter, an analyzer or Vitest said: its problems by identity, with how often each occurs. */
final class GateFindings
{
    /**
     * @param array<string,int> $problems
     * @param array<string,true> $late the problems that are only a time limit of the tool's own
     */
    public function __construct(
        public readonly array $problems,
        public readonly ?string $broken = null,
        public readonly array $late = [],
        /** Whether the tool made its report. */
        public readonly bool $answered = true,
        /** Whether every problem is in a file. One that is in none, such as a worker without memory, may be the machine's. */
        public readonly bool $placed = true,
        /** Whether it ran out of memory, which it does again. */
        public readonly bool $starved = false,
    ) {}

    /**
     * The problems this has that the other has not, or has fewer of.
     *
     * @return list<string>
     */
    public function beyond(self $other): array
    {
        $new = [];
        foreach ($this->problems as $problem => $count) {
            if ($count > ($other->problems[$problem] ?? 0)) {
                $new[] = $problem . ($count > 1 ? ' (' . $count . ' times)' : '');
            }
        }

        return $new;
    }
}

/** The checks of a run that are not PHPUnit. */
final class GateTools
{
    public const string PHPSTAN = 'PHPStan';
    public const string VITEST = 'Vitest';
    public const string ESLINT = 'ESLint';
    public const string STYLELINT = 'Stylelint';
    public const string LONG_PATHS = 'long share path tests';
    public const string PACKAGE_PHP = 'package PHP tests';
    public const string STYLE = 'code style';

    /** A busy machine runs a test of two seconds past Vitest's 5 s. A test that hangs still ends. */
    private const int VITEST_TIMEOUT_MS = 120_000;
    private const int VITEST_WORKERS = 4;
    /**
     * The memory PHPStan's process is given, which its workers get too.
     *
     * The main process is at its largest while it loads the result cache, because PHP compiles the
     * whole cache file at once, and that takes about six and a half times the file's size: the
     * 333 MB cache of 2026-11-30 took 2,174 MB, which the earlier 2 GB could not hold. The cache
     * grows with the tree, so a landing keeps what PHPStan used, and it warns, as `status` does,
     * once that passes {@see self::PHPSTAN_MEMORY_WARNING} of this.
     */
    public const int PHPSTAN_MEMORY = 4096 * 1024 * 1024;
    /** The share of {@see self::PHPSTAN_MEMORY} past which a landing says that PHPStan needs more. */
    private const float PHPSTAN_MEMORY_WARNING = 0.75;
    /** What the last landing's PHPStan used, which `status` shows. */
    private const string PHPSTAN_USED = 'phpstan-memory.json';
    private const string NO_MEMORY = '/Allowed memory size of \d+ bytes exhausted|reached configured PHP memory limit|JavaScript heap out of memory|Out of memory/';
    /** What PHPStan starts when its configuration names no number. */
    private const int PHPSTAN_PROCESSES = 20;
    /** What Windows holds on a command line is 32,767 characters. */
    private const int LINE_CHARACTERS = 20_000;
    private const string VIEWS = 'src/Web/Views/';
    private const array STYLES = ['web/assets/css/**/*.css', 'site/public/assets/**/*.css', 'presets/public/assets/**/*.css', 'presets/preview/**/*.css', 'feedback/public/assets/**/*.css'];

    /** The JavaScript tests that fail when they share a process with others, kept as they are found. */
    private const string OWN_PROCESS = 'vitest-own-process.json';

    public function __construct(
        private readonly string $tree,
        private readonly string $work,
        private readonly string $state,
    ) {}

    /** The whole tree under PHPStan, with a result cache of this tree's own. */
    public function phpstan(): GateUnit
    {
        return new GateUnit(
            self::PHPSTAN,
            // Verbose, so it says on stderr how much memory it used, which the landing keeps.
            [PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '--no-progress', '-v', '--memory-limit=' . self::memoryLimit(), '--error-format=json'],
            $this->work . '/phpstan-' . bin2hex(random_bytes(3)),
            // Before the rest, because it fits beside nothing when a check may run as few processes as it starts.
            expected: 110,
            // Counted whole it keeps the tests waiting, and the landing takes longer.
            slots: intdiv($this->phpstanProcesses() + 1, 2),
            environment: $this->phpstanEnvironment(),
            splitOutput: true,
            tier: GateUnit::FIRST,
        );
    }

    /** How many processes the tree's configuration lets PHPStan start, which is what it counts as. */
    private function phpstanProcesses(): int
    {
        $text = (string) @file_get_contents($this->tree . '/phpstan.neon');

        return preg_match('/^\s+maximumNumberOfProcesses:\s*([1-9]\d*)\s*$/m', $text, $match) === 1
            ? min((int) $match[1], GateCheck::processors())
            : min(self::PHPSTAN_PROCESSES, GateCheck::processors());
    }

    /**
     * The JavaScript tests a change reaches, or all of them.
     *
     * Most share a process, which reads jsdom once where a process per file reads it 392 times. The
     * ones that do not bear it run as `npm test` runs them.
     *
     * @param array<string,string>|null $changes
     * @return list<GateUnit>
     */
    public function vitest(?array $changes, int $workers = self::VITEST_WORKERS): array
    {
        $files = $changes === null ? null : self::vitestFiles($this->tree, $changes);
        $files ??= self::vitestTests($this->tree);
        $apart = array_values(array_intersect($files, array_map(strval(...), GateFile::read($this->state . '/' . self::OWN_PROCESS))));
        $shared = array_values(array_diff($files, $apart));

        return [
            ...($shared === [] ? [] : [$this->vitestOn($shared, $workers, true)]),
            ...($apart === [] ? [] : [$this->vitestOn($apart, $workers)]),
        ];
    }

    /** @param list<string> $files */
    public function vitestOn(array $files, int $workers = 1, bool $shared = false): GateUnit
    {
        $work = $this->work . '/vitest-' . bin2hex(random_bytes(3));
        $workers = max(1, min($workers, intdiv(count($files) + 3, 4)));
        $arguments = $files;
        if (strlen(implode(' ', $files)) > self::LINE_CHARACTERS) {
            // Past what a Windows command line holds, so every file that is not wanted is left out.
            $arguments = [];
            $wanted = array_fill_keys($files, true);
            foreach (self::vitestTests($this->tree) as $file) {
                if (!isset($wanted[$file])) {
                    array_push($arguments, '--exclude', $file);
                }
            }
        }

        return new GateUnit(
            self::VITEST,
            [
                'node', 'node_modules/vitest/vitest.mjs', 'run', '--maxWorkers=' . $workers, '--pool=' . ($shared ? 'vmThreads' : 'forks'),
                '--testTimeout=' . self::VITEST_TIMEOUT_MS, '--hookTimeout=' . self::VITEST_TIMEOUT_MS,
                '--reporter=json', '--outputFile=' . $work . '/vitest.json', '--reporter=default', ...$arguments,
            ],
            $work,
            expected: 5 + count($files) * ($shared ? 0.1 : 1.0),
            slots: $workers,
            scripts: $files,
            shared: $shared,
            tier: GateUnit::QUICK,
        );
    }

    /** Keeps a test file apart from now on, because it passed alone and not beside others. */
    public function keepApart(string $file): void
    {
        $known = array_map(strval(...), GateFile::read($this->state . '/' . self::OWN_PROCESS));
        if (!in_array($file, $known, true)) {
            $known[] = $file;
            sort($known);
            GateFile::write($this->state . '/' . self::OWN_PROCESS, $known);
        }
    }

    public function eslint(): GateUnit
    {
        return new GateUnit(
            self::ESLINT,
            ['node', 'node_modules/eslint/bin/eslint.js', '-f', 'json', '--cache', '--cache-strategy', 'content', '--cache-location', 'var/local/eslint-cache', '.'],
            $this->work . '/eslint-' . bin2hex(random_bytes(3)),
            expected: 30,
            splitOutput: true,
            tier: GateUnit::QUICK,
        );
    }

    public function stylelint(): GateUnit
    {
        return new GateUnit(
            self::STYLELINT,
            ['node', 'node_modules/stylelint/bin/stylelint.mjs', '-f', 'json', ...self::STYLES],
            $this->work . '/stylelint-' . bin2hex(random_bytes(3)),
            expected: 5,
            splitOutput: true,
            tier: GateUnit::QUICK,
        );
    }

    /**
     * The tests of Windows share paths past `MAX_PATH`, under a PHP that opens them.
     *
     * `GATE_LONG_PATH_PHP` names the PHP. Only the files that carry the group are loaded.
     *
     * @param list<string> $files every test file of the tree
     * @param list<string> $ids the tests to run, or none for all
     */
    public function longPaths(array $files, array $ids = []): ?GateUnit
    {
        $php = GateEnvironment::value('GATE_LONG_PATH_PHP');
        if ($php === '') {
            return null;
        }
        $ini = GateEnvironment::value('GATE_LONG_PATH_PHP_INI');
        foreach (['GATE_LONG_PATH_PHP' => $php] + ($ini !== '' ? ['GATE_LONG_PATH_PHP_INI' => $ini] : []) as $name => $path) {
            if (!is_file($path)) {
                throw new GateRefusal($name . ' names ' . $path . ', which does not exist.');
            }
        }
        $grouped = array_values(array_filter(
            $files,
            fn(string $file): bool => str_contains((string) file_get_contents($this->tree . '/' . $file), "Group('long-share-path')"),
        ));
        if ($grouped === []) {
            return null;
        }
        $work = $this->work . '/long-paths-' . bin2hex(random_bytes(3));
        @mkdir($work, 0777, true);
        file_put_contents($work . '/files.txt', implode("\n", array_map(fn(string $file): string => str_replace('/', DIRECTORY_SEPARATOR, $this->tree . '/' . $file), $grouped)) . "\n");
        file_put_contents($work . '/ids.txt', implode("\n", $ids) . "\n");

        return new GateUnit(
            self::LONG_PATHS,
            [
                $php, ...($ini !== '' ? ['-c', $ini] : []), '-d', 'auto_prepend_file=' . __DIR__ . '/record/prepend.php',
                'vendor/bin/phpunit', '--extension', 'GateReport', '--no-progress', '--colors=never', '--cache-directory', $work . '/cache',
                '--group', 'long-share-path', '--test-files-file', $work . '/files.txt',
                ...($ids === [] ? [] : ['--test-id-filter-file', $work . '/ids.txt']),
            ],
            $work,
            $grouped,
            expected: 12,
            environment: ['TABULARR_GATE_REPORT' => $work . '/report.jsonl', 'TABULARR_QUEUED_RUN' => '1', 'XDEBUG_MODE' => 'off'],
            limit: 300,
            ids: $ids,
        );
    }

    /**
     * The tests whose child processes run under the PHP of the Linux package, which carry
     * `#[Group('package-php')]`, run a second time with each child under that PHP.
     *
     * What PHP does after a fatal error differs between its versions, and the package's PHP is not
     * the one the gate runs, so a test of a shutdown after a fatal error passes here while the
     * package fails. `GATE_PACKAGE_PHP` names the package's runtime binary, as
     * `deploy/linux/dist/frankenphp-linux-x86_64` of a build is, and on Windows
     * `GATE_PACKAGE_PHP_WSL` names the WSL distribution that runs it. PHPUnit itself runs under
     * the gate's PHP, because the package's runtime carries none of the extensions PHPUnit needs.
     * Only the files that carry the group are loaded.
     *
     * @param list<string> $files every test file of the tree
     * @param list<string> $ids the tests to run, or none for all
     */
    public function packagePhp(array $files, array $ids = []): ?GateUnit
    {
        $runtime = GateEnvironment::value('GATE_PACKAGE_PHP');
        if ($runtime === '') {
            return null;
        }
        if (!is_file($runtime)) {
            throw new GateRefusal('GATE_PACKAGE_PHP names ' . $runtime . ', which does not exist.');
        }
        $distribution = GateEnvironment::value('GATE_PACKAGE_PHP_WSL');
        if (DIRECTORY_SEPARATOR === '\\' && $distribution === '') {
            throw new GateRefusal('GATE_PACKAGE_PHP names the Linux runtime ' . $runtime . ', which runs on Windows only in WSL, and GATE_PACKAGE_PHP_WSL names no WSL distribution.');
        }
        $grouped = array_values(array_filter(
            $files,
            $this->isOfPackagePhp(...),
        ));
        if ($grouped === []) {
            return null;
        }
        $work = $this->work . '/package-php-' . bin2hex(random_bytes(3));
        @mkdir($work, 0777, true);
        file_put_contents($work . '/files.txt', implode("\n", array_map(fn(string $file): string => str_replace('/', DIRECTORY_SEPARATOR, $this->tree . '/' . $file), $grouped)) . "\n");
        file_put_contents($work . '/ids.txt', implode("\n", $ids) . "\n");

        return new GateUnit(
            self::PACKAGE_PHP,
            [
                PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/record/prepend.php',
                'vendor/bin/phpunit', '--extension', 'GateReport', '--no-progress', '--colors=never', '--cache-directory', $work . '/cache',
                '--group', 'package-php', '--test-files-file', $work . '/files.txt',
                ...($ids === [] ? [] : ['--test-id-filter-file', $work . '/ids.txt']),
            ],
            $work,
            $grouped,
            expected: 20,
            environment: [
                'TABULARR_GATE_REPORT' => $work . '/report.jsonl', 'TABULARR_QUEUED_RUN' => '1', 'XDEBUG_MODE' => 'off',
                'TABULARR_TEST_CHILD_PHP' => $runtime, 'TABULARR_TEST_CHILD_PHP_WSL' => $distribution,
            ],
            limit: 300,
            ids: $ids,
        );
    }

    /**
     * Whether a test file carries the package-php group. The group is named in an attribute list
     * that begins its line, by the constant or by its value, as ChildPhp's docblock writes it, and
     * after other attributes of the same list too, so a test that only writes the attribute in a
     * text, as the gate's own does, is not of the group, and no test of the group is left out.
     */
    private function isOfPackagePhp(string $file): bool
    {
        return preg_match(
            '/^\h*#\[(?:[^\]\n]*,\h*)?Group\(\h*(?:[\w\\\\]*ChildPhp::GROUP|([\'"])package-php\g{1})\h*\)/m',
            (string) file_get_contents($this->tree . '/' . $file),
        ) === 1;
    }

    /** Whether `$name` is a run of grouped tests under another PHP than the gate's own. */
    public static function runsUnderAnotherPhp(string $name): bool
    {
        return $name === self::LONG_PATHS || $name === self::PACKAGE_PHP;
    }

    /**
     * The run of grouped tests under another PHP that `$name` names, again.
     *
     * @param list<string> $files every test file of the tree
     * @param list<string> $ids the tests to run, or none for all
     */
    public function underAnotherPhp(string $name, array $files, array $ids = []): ?GateUnit
    {
        return $name === self::PACKAGE_PHP ? $this->packagePhp($files, $ids) : $this->longPaths($files, $ids);
    }

    /**
     * Why a run of grouped tests under another PHP ran nothing, which is a failure, because that
     * PHP then checked nothing.
     */
    public static function skippedAllBecause(string $name): string
    {
        return $name === self::PACKAGE_PHP
            ? 'every test skipped, so no test ran its child under the PHP that GATE_PACKAGE_PHP names.'
            : 'every test skipped, so the PHP that GATE_LONG_PATH_PHP names opened no long share path.';
    }

    /**
     * The runs under another PHP that this machine does not set up, each as the sentence the
     * report gives, because a check that did not run must not read as one that passed.
     *
     * @param list<string> $files every test file of the tree
     * @return list<string>
     */
    public function notSetUp(array $files): array
    {
        $grouped = array_filter($files, $this->isOfPackagePhp(...));

        return GateEnvironment::value('GATE_PACKAGE_PHP') === '' && $grouped !== []
            ? ['The ' . count($grouped) . ' test files of the package-php group did not run their children under the Linux package\'s PHP, because GATE_PACKAGE_PHP is not set on this machine.']
            : [];
    }

    /**
     * The tools on the files a change adds or edits, each in one process, and none for what it removes.
     *
     * A change to how a linter works is linted whole, because any file can fail it.
     *
     * @param array<string,string> $changes
     * @param list<string> $alsoAnalyzed unchanged files PHPStan reads too, which {@see self::namingAddedTypes()} names
     * @return list<GateUnit>
     */
    public function onChanged(array $changes, array $alsoAnalyzed = []): array
    {
        $there = array_values(array_filter(array_map(strval(...), array_keys($changes)), fn(string $path): bool => is_file($this->tree . '/' . $path)));
        $php = array_values(preg_grep('/\.php$/', $there) ?: []);
        $whole = self::analyzesTheWholeTree($changes);
        $analyzed = $whole ? [] : array_values(array_unique([...$this->analyzed($php), ...$this->analyzed($alsoAnalyzed)]));
        $views = array_values(array_filter($php, static fn(string $path): bool => str_starts_with($path, self::VIEWS)));
        $scripts = array_values(preg_grep('~\.(?:[mc]?[jt]s)$~', $there) ?: []);
        $lintsAll = preg_grep('~^eslint\.config|^tools/(?:lint|eslint-rules)/~', $there) !== [];
        $styles = array_values(array_filter($there, static fn(string $path): bool => array_any(self::STYLES, static fn(string $glob): bool => str_starts_with($path, explode('**', $glob)[0]) && str_ends_with($path, '.css'))));
        $stylesAll = preg_grep('~^stylelint\.config~', $there) !== [];
        $reaches = preg_grep('~\.(?:[mc]?[jt]s|css|json)$~', array_map(strval(...), array_keys($changes))) !== [];

        return array_values(array_filter([
            ...($whole ? [$this->phpstan()] : []),
            ...$this->each(self::PHPSTAN, $analyzed, fn(array $paths): array => [
                PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '-c', $this->phpstanInOneProcess(), '--no-progress', '--memory-limit=' . self::memoryLimit(), '--error-format=json', ...$paths,
            ], $this->freshPhpstanEnvironment(...)),
            ...$this->each(self::STYLE, array_values(array_diff($php, $views)), self::fixer(...)),
            // The fixer takes the templates apart from the rest.
            ...$this->each(self::STYLE, $views, self::fixer(...)),
            ...($lintsAll ? [$this->eslint()] : $this->each(self::ESLINT, $scripts, static fn(array $paths): array => ['node', 'node_modules/eslint/bin/eslint.js', '-f', 'json', '--no-warn-ignored', ...$paths])),
            ...($stylesAll ? [$this->stylelint()] : $this->each(self::STYLELINT, $styles, static fn(array $paths): array => ['node', 'node_modules/stylelint/bin/stylelint.mjs', '-f', 'json', ...$paths])),
            ...($reaches ? $this->vitest($changes, 2) : []),
        ]));
    }

    /**
     * Whether a change reaches what PHPStan types every file against, its dependencies or its own
     * configuration, so that a file the change does not touch can fail, and a check runs PHPStan
     * on the whole tree, as a landing does. Moving nikic/php-parser to 5.9 changed no file under
     * src/, and the landing found two rules whose argument lists the new parser widened.
     *
     * @param array<string,string> $changes
     */
    public static function analyzesTheWholeTree(array $changes): bool
    {
        return array_any(
            array_map(strval(...), array_keys($changes)),
            static fn(string $path): bool => in_array($path, ['composer.lock', 'composer.json'], true) || preg_match('~^phpstan[\w.-]*\.neon(?:\.dist)?$~', $path) === 1,
        );
    }

    /**
     * The connection types the tree declares that the base did not, and the files under `src/` that name one.
     *
     * PHPStan's `connections.typeNamed` reports a file under `src/` that names a connection type
     * outside its adapter, so a change that adds a type can break a file it does not touch, which a
     * check that gives PHPStan only the changed files would miss and the landing would find. Each
     * side's types come from running its modules' descriptors in a process of their own, which a
     * change touches only through a PHP file under `src/`, so a change without one is not asked.
     * A side whose types cannot be read is said in `unread`, and the check goes on without the files.
     *
     * @param array<string,string> $changes
     * @return array{types: list<string>, files: list<string>, unread: ?string}
     */
    public function namingAddedTypes(string $base, array $changes): array
    {
        $none = ['types' => [], 'files' => [], 'unread' => null];
        if (preg_grep('~^src/.*\.php$~', array_map(strval(...), array_keys($changes))) === []) {
            return $none;
        }
        $script = __DIR__ . '/connection-types.php';
        $folder = $this->work . '/connection-types';
        GateFile::removeTree($folder);
        @mkdir($folder, 0o777, true);
        $read = function (array $args, string $name) use ($script, $folder): array|string {
            $output = $folder . '/' . $name . '.json';
            $errors = $folder . '/' . $name . '.txt';
            $exit = GateProcess::runToEnd([PHP_BINARY, $script, $this->tree, ...$args], $this->tree, $output, 120.0, [], $errors);
            $types = json_decode((string) @file_get_contents($output), true);
            if ($exit !== 0 || !is_array($types) || !array_is_list($types)) {
                return 'listing the connection types of ' . $name . ' ended with exit code ' . $exit . ': ' . trim(substr((string) @file_get_contents($errors) . (string) @file_get_contents($output), -600));
            }

            return array_map(strval(...), $types);
        };
        $now = $read([], 'the branch');
        $then = $read([$base, $folder . '/base'], 'the merge base');
        GateFile::removeTree($folder . '/base');
        if (is_string($now) || is_string($then)) {
            return ['unread' => is_string($now) ? $now : (string) $then] + $none;
        }
        $added = array_values(array_diff($now, $then));
        if ($added === []) {
            return $none;
        }

        $literal = '~([\'"])(?:' . implode('|', array_map(static fn(string $type): string => preg_quote($type, '~'), $added)) . ')\1~';
        $files = [];
        $source = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tree . '/src', FilesystemIterator::SKIP_DOTS));
        foreach ($source as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php' && preg_match($literal, (string) file_get_contents($file->getPathname())) === 1) {
                $files[] = substr(strtr($file->getPathname(), '\\', '/'), strlen($this->tree) + 1);
            }
        }
        sort($files);

        return ['types' => $added, 'files' => $this->analyzed($files), 'unread' => null];
    }

    /**
     * One tool on paths, in as many runs as their command lines need.
     *
     * @param list<string> $paths
     * @param Closure(list<string>): list<string> $command
     * @param (Closure(): array<string,string>)|null $environment
     * @return list<GateUnit>
     */
    private function each(string $name, array $paths, Closure $command, ?Closure $environment = null): array
    {
        $lines = [];
        $length = self::LINE_CHARACTERS;
        foreach ($paths as $path) {
            $length += strlen($path) + 1;
            if ($length > self::LINE_CHARACTERS) {
                $lines[] = [];
                $length = strlen($path);
            }
            $lines[array_key_last($lines)][] = $path;
        }

        return array_map(fn(array $line): GateUnit => new GateUnit(
            $name,
            $command($line),
            $this->work . '/' . strtolower(strtr($name, ' ', '-')) . '-' . bin2hex(random_bytes(3)),
            expected: 100,
            environment: $environment === null ? [] : $environment(),
            splitOutput: true,
            tier: GateUnit::FIRST,
            repeat: static fn(self $on): ?GateUnit => $on->each($name, $line, $command, $environment)[0] ?? null,
        ), $lines);
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private static function fixer(array $paths): array
    {
        return [
            PHP_BINARY, 'vendor/bin/php-cs-fixer', 'check', '--config=.php-cs-fixer.dist.php', '--format=json', '--show-progress=none',
            '--sequential', '--using-cache=no', '--path-mode=intersection', ...$paths,
        ];
    }

    /**
     * The PHP files among these that the tree's PHPStan configuration analyzes.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function analyzed(array $paths): array
    {
        $text = (string) @file_get_contents($this->tree . '/phpstan.neon');
        $listed = static function (string $key) use ($text): array {
            preg_match('/^ {4}' . $key . ':\R((?: {8}.*\R| *\R)+)/m', $text, $block);
            preg_match_all('/^ {8}- (\S+)/m', $block[1] ?? '', $match);

            return $match[1];
        };
        $in = static fn(string $path, array $folders): bool => array_any($folders, static fn(string $folder): bool => str_starts_with($path, rtrim($folder, '*/') . '/') || $path === $folder);

        return array_values(array_filter($paths, static fn(string $path): bool => $in($path, $listed('paths') ?: ['src', 'tests']) && !$in($path, $listed('excludePaths'))));
    }

    /** The tree's PHPStan configuration with no process but PHPStan's own. Files named on its command line make it keep no result cache. */
    private function phpstanInOneProcess(): string
    {
        $path = $this->work . '/phpstan.neon';
        if (!is_file($path)) {
            file_put_contents($path, "includes:\n    - " . $this->tree . "/phpstan.neon\nparameters:\n    parallel:\n        maximumNumberOfProcesses: 1\n");
        }

        return $path;
    }

    /** Reads what a tool said. */
    public function findings(GateUnit $unit): GateFindings
    {
        $findings = $this->read($unit);
        // A worker without memory is an error in no file, and the report beside it is not whole.
        $said = implode("\n", [$findings->broken ?? '', ...array_map(strval(...), $findings->placed ? [] : array_keys($findings->problems))]);

        return preg_match(self::NO_MEMORY, $said) !== 1 ? $findings : new GateFindings(
            [],
            $unit->name . " ran out of memory. Submitting again will not help.\n" . $said,
            answered: false,
            starved: true,
        );
    }

    private function read(GateUnit $unit): GateFindings
    {
        return match ($unit->name) {
            self::STYLE => $this->styleFindings($unit),
            self::PHPSTAN => $this->phpstanFindings($unit),
            self::VITEST => $this->vitestFindings($unit),
            self::ESLINT => $this->lintFindings($unit, 'filePath', ['messages']),
            self::STYLELINT => $this->lintFindings($unit, 'source', ['warnings', 'parseErrors', 'invalidOptionWarnings']),
            default => throw new GateRefusal('no findings are read from ' . $unit->name . '.'),
        };
    }

    /** The Vitest test file a problem belongs to. */
    public static function vitestFileOf(string $problem): string
    {
        return explode(' > ', $problem, 2)[0];
    }

    /**
     * The JavaScript test files a change reaches through their imports.
     *
     * A test that reads files is among them when it names a changed file, and always when it lists
     * folders, starts programs, or imports by a computed name.
     *
     * @param array<string,string> $changes
     * @return list<string>|null null for all of them
     */
    public static function vitestFiles(string $tree, array $changes): ?array
    {
        $changed = array_map(strval(...), array_keys($changes));
        if (preg_grep('~^(?:vitest\.config\.js|package(?:-lock)?\.json|tests/js/setup\.js)$~', $changed) !== []) {
            return null;
        }
        $touched = array_fill_keys($changed, true);
        $files = self::vitestTests($tree);
        $names = [];
        foreach ($changed as $path) {
            $names[basename($path)] = true;
        }
        $imports = [];
        $selected = [];
        foreach ($files as $test) {
            $seen = [];
            $todo = [$test];
            while (($path = array_pop($todo)) !== null) {
                if (isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;
                $imports[$path] ??= self::imports($tree, $path);
                if (isset($touched[$path]) || (str_starts_with($path, 'tests/') && ($imports[$path]['unknown'] || array_intersect_key($imports[$path]['reads'], $names) !== []))) {
                    $selected[] = $test;
                    break;
                }
                array_push($todo, ...$imports[$path]['files']);
            }
        }

        return $selected;
    }

    /** @return list<string> */
    private static function vitestTests(string $tree): array
    {
        $files = [];
        if (is_dir($tree . '/tests/js')) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree . '/tests/js', FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = substr(str_replace('\\', '/', (string) $file), strlen($tree) + 1);
                if (str_ends_with($path, '.test.js')) {
                    $files[] = $path;
                }
            }
        }
        sort($files);

        return $files;
    }

    /**
     * What a module imports, the files it names when it reads files, and whether it reads what it does not name.
     *
     * @return array{files: list<string>, reads: array<string,true>, unknown: bool}
     */
    private static function imports(string $tree, string $path): array
    {
        $text = is_file($tree . '/' . $path) ? (string) file_get_contents($tree . '/' . $path) : '';
        $unknown = preg_match('~[\'"](?:node:)?child_process[\'"]|readdir|import\.meta\.glob|import\(\s*[^\'"\s]~', $text) === 1;
        $reads = [];
        if (preg_match('~[\'"](?:node:)?fs(?:/promises)?[\'"]~', $text) === 1) {
            preg_match_all('~[A-Za-z0-9_][A-Za-z0-9_.\-]*\.[A-Za-z0-9]+~', $text, $named);
            $reads = array_fill_keys($named[0], true);
        }
        preg_match_all('~(?:from|import|import\(|mock\(|importActual\(|importOriginal\()\s*[\'"]([^\'"]+)[\'"]~', $text, $match);
        $files = [];
        foreach (array_unique($match[1]) as $name) {
            $name = preg_replace('~\?.*$~', '', $name) ?? $name;
            if (str_starts_with($name, 'app/') || $name === 'app') {
                $target = 'web/assets/js/' . $name;
            } elseif (str_starts_with($name, '.')) {
                $target = self::join(dirname($path), $name);
            } else {
                continue;
            }
            foreach ([$target, $target . '.js', $target . '/index.js'] as $candidate) {
                if (is_file($tree . '/' . $candidate)) {
                    $files[] = $candidate;
                    break;
                }
            }
            // A module that is not there is one the change may have removed.
            $files[] = $target;
        }

        return ['files' => $files, 'reads' => $reads, 'unknown' => $unknown];
    }

    private static function join(string $folder, string $name): string
    {
        $parts = [];
        foreach (explode('/', $folder . '/' . $name) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    private function phpstanFindings(GateUnit $unit): GateFindings
    {
        $report = json_decode((string) @file_get_contents($unit->output()), true);
        if (!is_array($report) || !is_array($report['files'] ?? null)) {
            return new GateFindings([], 'PHPStan ended with exit code ' . $unit->exit . " and no report:\n" . $unit->tail(), answered: false);
        }
        $problems = [];
        $placed = true;
        foreach ($report['files'] as $path => $file) {
            foreach (is_array($file) && is_array($file['messages'] ?? null) ? $file['messages'] : [] as $message) {
                // It names a file and says nothing of it.
                $placed = $placed && !str_starts_with((string) ($message['identifier'] ?? ''), 'phpstan.internal');
                $problem = $this->relative((string) $path) . ': ' . trim((string) ($message['message'] ?? '')) . ' [' . ($message['identifier'] ?? '') . ']';
                $problems[$problem] = ($problems[$problem] ?? 0) + 1;
            }
        }
        foreach (is_array($report['errors'] ?? null) ? $report['errors'] : [] as $error) {
            $problem = trim((string) (is_string($error) ? $error : json_encode($error)));
            $problems[$problem] = ($problems[$problem] ?? 0) + 1;
            $placed = false;
        }
        if (($problems === []) !== ($unit->exit === 0)) {
            return new GateFindings($problems, 'PHPStan ended with exit code ' . $unit->exit . ', which its ' . count($problems) . " problems do not explain:\n" . $unit->tail(), placed: $placed);
        }

        return new GateFindings($problems, placed: $placed);
    }

    private function vitestFindings(GateUnit $unit): GateFindings
    {
        $report = GateFile::read($unit->work . '/vitest.json');
        if (!is_array($report['testResults'] ?? null)) {
            return new GateFindings([], 'Vitest ended with exit code ' . $unit->exit . " and no report:\n" . $unit->tail(), answered: false);
        }
        $problems = [];
        $late = [];
        $reported = [];
        $tests = 0;
        foreach ($report['testResults'] as $file) {
            $path = $this->relative((string) (is_array($file) ? $file['name'] ?? '' : ''));
            $reported[] = $path;
            $failed = 0;
            foreach (is_array($file) && is_array($file['assertionResults'] ?? null) ? $file['assertionResults'] : [] as $test) {
                $tests++;
                if (!in_array($test['status'] ?? '', ['passed', 'skipped', 'pending', 'todo', 'disabled'], true)) {
                    $failed++;
                    $problem = $path . ' > ' . ($test['fullName'] ?? '');
                    $problems[$problem] = ($problems[$problem] ?? 0) + 1;
                    $messages = array_map(strval(...), is_array($test['failureMessages'] ?? null) ? $test['failureMessages'] : []);
                    if ($messages !== [] && count(preg_grep('/^(?:Error: )?(?:Test|Hook) timed out in /', $messages) ?: []) === count($messages)) {
                        $late[$problem] = true;
                    }
                }
            }
            if ($failed === 0 && ($file['status'] ?? '') === 'failed') {
                $problems[$path . ' > (the file itself failed)'] = 1;
            }
        }
        if ($tests === 0 && $problems === []) {
            return new GateFindings([], "Vitest ran no test:\n" . $unit->tail());
        }
        $left = array_diff($unit->scripts, $reported);
        if ($left !== []) {
            return new GateFindings($problems, 'Vitest did not run ' . implode(', ', $left) . ":\n" . $unit->tail(), $late);
        }
        // An error outside a test fails the run and no test of it.
        if (preg_match('/^\s*Errors\s+\d+ errors?\b/m', $unit->tail(200)) === 1) {
            return new GateFindings($problems, "Vitest caught an error outside a test:\n" . $unit->tail(60), $late);
        }
        if (($problems === []) !== ($unit->exit === 0)) {
            return new GateFindings($problems, 'Vitest ended with exit code ' . $unit->exit . ', which its ' . count($problems) . " failures do not explain:\n" . $unit->tail(), $late);
        }

        return new GateFindings($problems, null, $late);
    }

    /** @param list<string> $kinds */
    private function lintFindings(GateUnit $unit, string $pathKey, array $kinds): GateFindings
    {
        // Stylelint writes its report to standard error.
        $report = null;
        foreach ([$unit->output(), $unit->work . '/errors.txt'] as $path) {
            $text = trim((string) @file_get_contents($path));
            $report ??= $text === '' ? null : json_decode($text, true);
        }
        // A linter that was asked about some files, and ignores them all, names none.
        if (!is_array($report) || ($report === [] && ($unit->repeat === null || $unit->exit !== 0))) {
            return new GateFindings([], $unit->name . ' ended with exit code ' . $unit->exit . " and no report:\n" . $unit->tail(), answered: false);
        }
        $problems = [];
        foreach ($report as $file) {
            foreach ($kinds as $kind) {
                foreach (is_array($file) && is_array($file[$kind] ?? null) ? $file[$kind] : [] as $message) {
                    $problem = $this->relative((string) ($file[$pathKey] ?? '')) . ': ' . trim((string) ($message['message'] ?? $message['text'] ?? ''))
                        . ' [' . ($message['ruleId'] ?? $message['rule'] ?? '') . ']';
                    $problems[$problem] = ($problems[$problem] ?? 0) + 1;
                }
            }
        }
        if ($problems === [] && $unit->exit !== 0) {
            return new GateFindings([], $unit->name . ' ended with exit code ' . $unit->exit . " and no problem:\n" . $unit->tail());
        }

        return new GateFindings($problems);
    }

    private function styleFindings(GateUnit $unit): GateFindings
    {
        $report = json_decode((string) @file_get_contents($unit->output()), true);
        if (!is_array($report) || !is_array($report['files'] ?? null)) {
            return new GateFindings([], 'PHP CS Fixer ended with exit code ' . $unit->exit . " and no report:\n" . $unit->tail(), answered: false);
        }
        $problems = [];
        foreach ($report['files'] as $file) {
            $problems[$this->relative((string) (is_array($file) ? $file['name'] ?? '' : '')) . ': `composer cs:fix` rewrites it.'] = 1;
        }
        if ($problems === [] && $unit->exit !== 0) {
            return new GateFindings([], 'PHP CS Fixer ended with exit code ' . $unit->exit . " and named no file:\n" . $unit->tail());
        }

        return new GateFindings($problems);
    }

    private function relative(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        // PHPStan names a trait's file with the class that uses it.
        return strncasecmp($path, $this->tree . '/', strlen($this->tree) + 1) === 0 ? substr($path, strlen($this->tree) + 1) : $path;
    }

    /**
     * The environment PHPStan runs in, with its temp directory inside the tree.
     *
     * Its result cache is in `sys_get_temp_dir()/phpstan`, which every worktree shares, and an
     * analysis elsewhere would rewrite it. The cache is dropped when what the custom rules read of
     * the app at run time has changed, because PHPStan repeats only what names that file.
     *
     * @return array<string,string>
     */
    private function phpstanEnvironment(): array
    {
        $temp = $this->tree . '/var/local/phpstan-tmp';
        @mkdir($temp . '/phpstan', 0777, true);
        $inputs = $this->phpstanRuleInputs();
        $record = $temp . '/rule-inputs.txt';
        if ((string) @file_get_contents($record) !== $inputs) {
            $cache = $temp . '/phpstan/resultCache.php';
            if (!is_file($cache) || @unlink($cache)) {
                @file_put_contents($record, $inputs);
            }
        }
        $native = str_replace('/', DIRECTORY_SEPARATOR, $temp);

        return ['TMP' => $native, 'TEMP' => $native, 'TMPDIR' => $native, 'TABULARR_QUEUED_RUN' => '1', 'XDEBUG_MODE' => 'off'];
    }

    /**
     * The environment of a run over some files, with a cache no other run has written to.
     *
     * A run caches less of the files it does not analyze, and a tree without the second half of
     * `tools/phpstan-bootstrap.php` would go by that in a later run.
     *
     * @return array<string,string>
     */
    private function freshPhpstanEnvironment(): array
    {
        $temp = $this->work . '/phpstan-tmp-' . bin2hex(random_bytes(3));
        @mkdir($temp, 0777, true);
        $native = str_replace('/', DIRECTORY_SEPARATOR, $temp);

        return ['TMP' => $native, 'TEMP' => $native, 'TMPDIR' => $native, 'TABULARR_QUEUED_RUN' => '1', 'XDEBUG_MODE' => 'off'];
    }

    /**
     * Keeps PHPStan's result cache of a commit that landed, which the next landing starts from, and
     * what the run over the whole tree used, which the next landing needs again to load that cache.
     *
     * @param list<GateUnit> $units what the landing ran
     * @return string|null a warning when PHPStan used more than {@see self::PHPSTAN_MEMORY_WARNING} of its memory
     */
    public function keepPhpstanCache(array $units = []): ?string
    {
        self::copyCache($this->tree . '/var/local/phpstan-tmp', $this->tree . '/var/local/phpstan-landed');
        $used = null;
        foreach ($units as $unit) {
            // The run over some files has a configuration of its own and no cache that lands.
            if ($unit->name === self::PHPSTAN && $unit->exit === 0 && !in_array('-c', $unit->command, true)) {
                $used = self::peakMemory((string) @file_get_contents($unit->work . '/errors.txt')) ?? $used;
            }
        }
        if ($used === null) {
            return null;
        }
        GateFile::write($this->state . '/' . self::PHPSTAN_USED, ['used' => $used, 'given' => self::PHPSTAN_MEMORY, 'at' => date('c')]);

        return $used > self::PHPSTAN_MEMORY * self::PHPSTAN_MEMORY_WARNING ? self::memoryNote($this->state) : null;
    }

    /** The memory limit PHPStan is given, in its own notation. */
    private static function memoryLimit(): string
    {
        return intdiv(self::PHPSTAN_MEMORY, 1024 * 1024) . 'M';
    }

    /**
     * The peak memory of PHPStan's main process, read from what a verbose run says on stderr, such
     * as "Peak memory: 2.12 GB (main process), 756.3 MB (largest of 8 spawned workers)".
     */
    public static function peakMemory(string $said): ?int
    {
        if (preg_match('/^Peak memory: ([\d.]+) (B|kB|MB|GB|TB)\b/m', $said, $match) !== 1) {
            return null;
        }
        $power = array_search($match[2], ['B', 'kB', 'MB', 'GB', 'TB'], true);

        return (int) round((float) $match[1] * 1024 ** (int) $power);
    }

    /**
     * What the last landing's PHPStan used of the memory it is given, as `status` shows it, or null
     * before a landing has said.
     */
    public static function memoryNote(string $state): ?string
    {
        $record = GateFile::read($state . '/' . self::PHPSTAN_USED);
        $used = $record['used'] ?? null;
        $given = $record['given'] ?? null;
        if (!is_int($used) || !is_int($given) || $given <= 0) {
            return null;
        }
        $note = 'PHPStan used ' . self::bytes($used) . ' of the ' . self::bytes($given) . ' it is given at the landing of ' . (is_string($record['at'] ?? null) ? $record['at'] : 'an unknown time') . '.';

        return $used <= $given * self::PHPSTAN_MEMORY_WARNING ? $note : $note
            . ' That is more than ' . (int) (self::PHPSTAN_MEMORY_WARNING * 100) . ' percent, and most of it loads the result cache, which grows with the tree, so'
            . ' raise PHPSTAN_MEMORY in tools/gate/tools.php before a landing runs out of memory, or make the cache smaller.';
    }

    /** Bytes as PHPStan writes them, such as "2.12 GB". */
    private static function bytes(int $bytes): string
    {
        $value = (float) $bytes;
        foreach (['B', 'kB', 'MB', 'GB'] as $unit) {
            if ($value < 1024 || $unit === 'GB') {
                break;
            }
            $value /= 1024;
        }

        return round($value, 2) . ' ' . $unit;
    }

    /**
     * Puts back the result cache of the last commit that landed.
     *
     * A branch that was rejected may have left one of another configuration, which is of no use.
     */
    public function restorePhpstanCache(): void
    {
        self::copyCache($this->tree . '/var/local/phpstan-landed', $this->tree . '/var/local/phpstan-tmp');
    }

    private static function copyCache(string $from, string $to): void
    {
        if (!is_file($from . '/phpstan/resultCache.php')) {
            return;
        }
        @mkdir($to . '/phpstan', 0777, true);
        // A cache without the word of what the rules read is dropped, so that is written last.
        @unlink($to . '/rule-inputs.txt');
        if (@copy($from . '/phpstan/resultCache.php', $to . '/phpstan/resultCache.php') && is_file($from . '/rule-inputs.txt')) {
            @copy($from . '/rule-inputs.txt', $to . '/rule-inputs.txt');
        }
    }

    /**
     * What the custom PHPStan rules and collectors read of the classes they import, one line each.
     *
     * A rule reads a class's constants, or asks it something, when it runs. The members a rule's text
     * names are what it can reach, so a setting no rule names leaves the result cache standing.
     */
    private function phpstanRuleInputs(): string
    {
        $text = '';
        foreach (['Rules', 'Collectors'] as $folder) {
            foreach (glob($this->tree . '/tests/PHPStan/' . $folder . '/*.php') ?: [] as $rule) {
                if (!str_ends_with($rule, 'Test.php')) {
                    $text .= file_get_contents($rule);
                }
            }
        }
        preg_match_all('/[A-Za-z_]\w*/', $text, $match);
        $words = array_fill_keys(array_unique($match[0]), true);
        preg_match_all('/^use App\\\\([\w\\\\]+)/m', $text, $match);
        $imports = array_values(array_unique($match[1]));
        sort($imports);
        $inputs = '';
        foreach ($imports as $class) {
            $path = 'src/' . str_replace('\\', '/', $class) . '.php';
            if (is_file($this->tree . '/' . $path)) {
                $inputs .= $path . ' ' . sha1(GateSource::reach((string) file_get_contents($this->tree . '/' . $path), $words)) . "\n";
            }
        }

        return $inputs;
    }
}

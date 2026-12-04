<?php

declare(strict_types=1);

/**
 * The argument-parsing, path-mapping and summary-reading half of the mutation tool
 * (`tools/mutate.php`).
 *
 * Kept in its own file with no file-scope side effects so the tool's own unit test
 * (`Tests\Unit\Tools\MutateResolveTest`) can `require_once` it and exercise it without
 * running Infection, the same arrangement as `tools/subcleaner-scoring.php` and
 * `SubcleanerScoringTest`. It is listed under `scanFiles` in phpstan.neon for the same
 * reason: the symbols must be known to the analysis of `tests/`, without subjecting a CLI
 * script to the architecture rules written for application code.
 *
 * Everything here exists because a mutation run that proves nothing looks exactly like a
 * mutation run that proves everything, a green console and exit 0. The three ways this
 * tool used to produce that, each measured on 2026-09-02:
 *
 * 1. `-j 8`, the space form the docs told people to use, parsed as a path. `mutate.php`
 *    treated any non-dash argument as a source file, so `8` became a second source and
 *    Infection died on `--threads requires a value`. Loud, but for the wrong reason, and
 *    the fix people reached for was to drop the flag and run unthrottled (trap 1: a
 *    timed-out mutant is scored as KILLED).
 * 2. An explicit path whose mirrored glob only sweeps a sibling's tests. The glob is a
 *    prefix match, so `TrackSpec.php` pulls in `TrackSpecFactoryTest.php`. A real file, so
 *    the tool ran happily, and Infection announced "[OK] No source code from the diff was
 *    executed by the test framework" in a green box and exited 0. 14 sources in this tree
 *    resolve that way. Hence `MutateResolve::summaryRefusal()`, which reads the numbers Infection
 *    actually wrote down instead of trusting its exit code.
 * 3. A changed test that maps to no `src/` file at all (254 of 1,230 test files here,
 *    `tests/Unit/Web/Views` 54, `tests/Unit/PHPStan` 47, `tests/Unit/Deployment` 22, …)
 *    produced the banner "No src/*.php file changed against master", which is a true
 *    sentence about the wrong thing and sends you looking at git.
 *
 * The parsing therefore refuses rather than guesses, and every refusal says what it saw.
 */

/**
 * Raised for a command line this tool will not act on. Distinct from a parse failure: the
 * run has not happened yet, and the point is that it must not happen against arguments
 * that mean something other than they look like.
 */
final class MutateUsageException extends RuntimeException {}

/**
 * Raised for Infection output that cannot be read. Distinct from a run that legitimately
 * found escapes: this means the numbers are unknown, not that they are bad.
 */
final class MutateParseException extends RuntimeException {}

/**
 * One resolved `tools/mutate.php` command line.
 */
final readonly class MutateInvocation
{
    /**
     * @param list<string> $paths        explicit source targets (files or directories)
     * @param list<string> $extraTests   `--tests=` additions to the initial run
     * @param list<string> $passthrough  options handed to Infection untouched
     * @param ?string      $captureLabel `--capture=<label>`: store this run as a snapshot
     * @param list<string> $compare      `--compare <before> <after>`: two snapshot references
     * @param bool         $overwrite    `--overwrite`: replace a snapshot that is already there
     * @param bool         $allowVoid    `--allow-void`: store a run that holds VOID kills anyway
     */
    public function __construct(
        public string $base,
        public array $paths,
        public array $extraTests,
        public ?int $threads,
        public ?string $testFrameworkOptions,
        public array $passthrough,
        public ?string $captureLabel = null,
        public array $compare = [],
        public bool $allowMoved = false,
        public ?string $snapshotDir = null,
        public bool $overwrite = false,
        public bool $allowVoid = false,
    ) {}
}

/**
 * What one Infection run wrote to `var/local/infection/summary.log`.
 *
 * `$other` carries any `Key: N` pair this tool does not know about, so a future Infection
 * counter is reported rather than silently dropped.
 */
final readonly class MutateSummary
{
    /**
     * @param array<string,int> $other unrecognized counters, keyed as printed
     */
    public function __construct(
        public int $total,
        public int $killedByTestFramework,
        public int $killedByStaticAnalysis,
        public int $errored,
        public int $syntaxErrors,
        public int $escaped,
        public int $timedOut,
        public int $skipped,
        public int $ignored,
        public int $notCovered,
        public array $other,
    ) {}

    /**
     * Timed-out mutants as a fraction of the total, 0.0 when nothing was generated.
     */
    public function timeoutRatio(): float
    {
        return $this->total === 0 ? 0.0 : $this->timedOut / $this->total;
    }
}

/**
 * Argument parsing, target resolution, summary reading and snapshot diffing for the mutation tool.
 *
 * A final class of static methods rather than plain functions,
 * because Infection cannot see a plain function's coverage: its XML coverage parser
 * looks only for `<class>`/`<trait>` methods, so every mutant in a global function
 * resolves to zero covering tests and is dropped. This library reported a handful of
 * mutants and a perfect score while its tests covered it thoroughly. The same logic on
 * a class is fully visible. See docs/TESTING.md "Mutation testing traps", trap 12.
 */
final class MutateResolve
{
    /**
     * At or below this core count the thread rule keeps one core back rather than two.
     * Four is where `cores - 2` stops being headroom and starts being half the machine.
     */
    private const int SMALL_BOX_CORES = 4;

    /**
     * At or below this core count no core is kept back at all.
     * Two is where subtracting anything and hitting the `max(1, ...)` floor are the same
     * arithmetic. See {@see threadCount()} for why that made the previous rule a no-op
     * on exactly the machines it was written for.
     */
    private const int TINY_BOX_CORES = 2;

    /**
     * The counters `summary.log` is required to carry, as `printed label => constructor slot`.
     *
     * Required, not optional: a renamed counter in a future Infection is a thing this tool must
     * say out loud, because every one of them feeds a verdict below.
     *
     * @return array<string,string>
     */
    public static function summaryCounters(): array
    {
        return [
            'Total'                    => 'total',
            'Killed by Test Framework' => 'killedByTestFramework',
            'Killed by Static Analysis' => 'killedByStaticAnalysis',
            'Errored'                  => 'errored',
            'Syntax Errors'            => 'syntaxErrors',
            'Escaped'                  => 'escaped',
            'Timed Out'                => 'timedOut',
            'Skipped'                  => 'skipped',
            'Ignored'                  => 'ignored',
            'Not Covered'              => 'notCovered',
        ];
    }

    /**
     * Parses `tools/mutate.php`'s own command line.
     *
     * Two shapes are deliberately treated differently, and the difference is not arbitrary.
     * `-j N` / `--threads N` take the space form because that is what Infection's own help
     * prints and what `docs/CODING_STANDARDS.md` tells people to type; refusing it would be
     * refusing the documented invocation. `--base` and `--tests` take only the `=` form,
     * because their space form is indistinguishable from "a flag, plus a source path", which
     * is how `--base master` would mutate a file called `master` and report that
     * nothing changed.
     *
     * @param  list<string> $argv arguments after the script name
     * @throws MutateUsageException
     */
    public static function parseArguments(array $argv): MutateInvocation
    {
        $base = 'develop';
        $paths = [];
        $extraTests = [];
        $threads = null;
        $testFrameworkOptions = null;
        $passthrough = [];
        $captureLabel = null;
        $snapshotDir = null;
        $compare = false;
        $allowMoved = false;
        $overwrite = false;
        $allowVoid = false;

        $count = count($argv);

        for ($i = 0; $i < $count; ++$i) {
            $argument = $argv[$i];

            // The space forms Infection documents. Consuming the value here is the whole
            // point: left alone it lands in $paths and becomes a source file named "8".
            if ($argument === '-j' || $argument === '--threads') {
                $threads = MutateResolve::assertThreadCount(
                    MutateResolve::takeValue($argv, $i, $argument),
                    $argument,
                );
                continue;
            }

            if ($argument === '--test-framework-options') {
                $testFrameworkOptions = MutateResolve::takeValue($argv, $i, $argument);
                continue;
            }

            if (str_starts_with($argument, '--threads=')) {
                $threads = MutateResolve::assertThreadCount(substr($argument, 10), '--threads');
                continue;
            }

            // `-j8`, not `-jN` as a literal: anything after the two-character flag is the value.
            if (str_starts_with($argument, '-j') && $argument !== '-j') {
                $threads = MutateResolve::assertThreadCount(substr($argument, 2), '-j');
                continue;
            }

            if (str_starts_with($argument, '--test-framework-options=')) {
                $testFrameworkOptions = substr($argument, 25);
                continue;
            }

            if (str_starts_with($argument, '--base=')) {
                $base = MutateResolve::assertValue(substr($argument, 7), '--base');
                continue;
            }

            if (str_starts_with($argument, '--tests=')) {
                $extraTests[] = MutateResolve::normalizePath(MutateResolve::assertValue(substr($argument, 8), '--tests'));
                continue;
            }

            if (str_starts_with($argument, '--capture=')) {
                $captureLabel = MutateResolve::assertValue(substr($argument, 10), '--capture');
                MutateResolve::assertLabel($captureLabel);
                continue;
            }

            if (str_starts_with($argument, '--snapshot-dir=')) {
                $snapshotDir = MutateResolve::normalizePath(MutateResolve::assertValue(substr($argument, 15), '--snapshot-dir'));
                continue;
            }

            // a verb rather than a flag with a value: its two operands are the ordinary positional
            // arguments, as in `--compare before after`. They land in $paths with every other
            // bare word and are separated out below, once the whole line has been seen.
            if ($argument === '--compare') {
                $compare = true;
                continue;
            }

            if ($argument === '--allow-moved') {
                $allowMoved = true;
                continue;
            }

            if ($argument === '--overwrite') {
                $overwrite = true;
                continue;
            }

            if ($argument === '--allow-void') {
                $allowVoid = true;
                continue;
            }

            if ($argument === '--base' || $argument === '--tests' || $argument === '--capture') {
                throw new MutateUsageException(sprintf(
                    "%s needs its value attached with `=` — write `%s=VALUE`.\n"
                    . "The space form parses as a bare flag plus a source path, so the value becomes a\n"
                    . "file to mutate and the default is used instead, without a word about it.",
                    $argument,
                    $argument,
                ));
            }

            if ($argument === '--snapshot-dir') {
                throw new MutateUsageException(
                    "--snapshot-dir needs its value attached with `=` — write `--snapshot-dir=PATH`.\n"
                    . 'The space form parses as a bare flag plus a source path, so the snapshot is'
                    . ' written to the default directory and `--compare` then diffs the wrong pair.',
                );
            }

            if (!str_starts_with($argument, '-')) {
                $paths[] = MutateResolve::normalizePath($argument);
                continue;
            }

            $passthrough[] = $argument;
        }

        if ($compare && $captureLabel !== null) {
            throw new MutateUsageException(
                "--capture and --compare are two different jobs: one runs Infection and stores the\n"
                . 'result, the other reads two stored results and runs nothing. Do them one at a time.',
            );
        }

        // Checked BEFORE the --compare branch returns, so it catches that shape too. Only a
        // capture writes a snapshot, and a void kill is only ever waved through on the way into
        // one. On a --compare it would read as permission to believe a baseline nobody vetted.
        if ($allowVoid && $captureLabel === null) {
            throw new MutateUsageException(
                '--allow-void only means something with --capture=<label>: it waives the refusal to STORE'
                . " a run whose kills include mutants PHPUnit never ran (see docs/TESTING.md \"Mutation testing traps\", trap 20).\n"
                . 'A run that is not being stored has nothing to waive, and --compare already treats a void'
                . ' mutant as unreadable on either side.',
            );
        }

        if ($compare) {
            if (count($paths) !== 2) {
                throw new MutateUsageException(sprintf(
                    "--compare needs exactly two snapshots — `--compare before after` (got %d: %s).\n"
                    . 'Order matters: the first is the baseline. Transposed, a mutant that came loose'
                    . ' reads as one that was caught.',
                    count($paths),
                    $paths === [] ? '(none)' : implode(' ', $paths),
                ));
            }

            if ($extraTests !== [] || $threads !== null || $testFrameworkOptions !== null) {
                throw new MutateUsageException(
                    '--compare runs no tests, so --tests, -j/--threads and --test-framework-options have'
                    . ' nothing to act on. Those belong on the --capture runs.',
                );
            }

            return new MutateInvocation(
                $base,
                [],
                [],
                null,
                null,
                $passthrough,
                null,
                $paths,
                $allowMoved,
                $snapshotDir,
            );
        }

        if ($allowMoved) {
            throw new MutateUsageException(
                '--allow-moved only means something to --compare, which is the only thing that reads two'
                . " snapshots' commits. Left on a capture it would silently do nothing.",
            );
        }

        if ($overwrite && $captureLabel === null) {
            throw new MutateUsageException(
                '--overwrite only means something with --capture=<label>, which is the only thing that'
                . ' writes a snapshot. Left on a plain run it would silently do nothing.',
            );
        }

        return new MutateInvocation(
            $base,
            $paths,
            $extraTests,
            $threads,
            $testFrameworkOptions,
            $passthrough,
            $captureLabel,
            [],
            false,
            $snapshotDir,
            $overwrite,
            $allowVoid,
        );
    }

    /**
     * Consumes the next argument as the value of a space-form option, advancing the cursor.
     *
     * A value that starts with `-` is taken, not refused. `--test-framework-options
     * --stop-on-failure` is the ordinary shape of that option, so a "looks like a flag" guard
     * here would reject the only way anyone writes it. Where the value has to be a number,
     * `MutateResolve::assertThreadCount()` is what catches `-j --show-mutations`, one line later,
     * and with a message that says what was expected.
     *
     * @param  list<string> $argv
     * @throws MutateUsageException
     */
    public static function takeValue(array $argv, int &$index, string $option): string
    {
        $value = $argv[$index + 1] ?? null;

        if ($value === null) {
            throw new MutateUsageException(sprintf(
                '%s is the last argument and needs a value — write `%s VALUE`%s.',
                $option,
                $option,
                $option === '-j' ? ' or `-jVALUE`' : '',
            ));
        }

        ++$index;

        return $value;
    }

    /**
     * @throws MutateUsageException
     */
    public static function assertValue(string $value, string $option): string
    {
        if ($value === '') {
            throw new MutateUsageException(sprintf(
                '%s was given an empty value. Leave the option off to get the default.',
                $option,
            ));
        }

        return $value;
    }

    /**
     * A thread count Infection will accept.
     *
     * Not merely `(int)`: `-j max` casts to 0, and Infection reads 0 threads as "run
     * everything in one process", the exact starvation that scores timed-out mutants as
     * killed. `--threads=max` is separately broken here (it resolves to one thread while the
     * core counter reports 32), which is why this tool never forwards it.
     *
     * @throws MutateUsageException
     */
    public static function assertThreadCount(string $value, string $option): int
    {
        if (preg_match('/^\d+$/', $value) !== 1 || (int) $value < 1) {
            throw new MutateUsageException(sprintf(
                "%s needs a whole number of threads of at least 1 (you wrote `%s`).\n"
                . "`max` is not accepted: in Infection 0.35.3 it resolves to ONE thread on the development host\n"
                . "while the core counter reports 32, and a starved run scores timeouts as kills.",
                $option,
                $value,
            ));
        }

        return (int) $value;
    }

    /**
     * Repo-relative, forward slashes, no trailing slash.
     */
    public static function normalizePath(string $path): string
    {
        $normalized = rtrim(str_replace('\\', '/', $path), '/');

        return $normalized === '' ? '/' : $normalized;
    }

    /**
     * Usable cores, leaving the rest of the box some room.
     *
     * This machine runs concurrent sessions, and an overloaded run is not merely slow: a
     * mutant that exceeds the timeout is scored as KILLED, so a starved run reports a better
     * score than it earned. A contended pass over `src/Core/Utils` timed out 1,829 of 2,784
     * mutants and announced 100% MSI. Headroom plus the 60s timeout in tools/infection.json5 keeps
     * that out of reach. Override with `-j N` when the box is yours.
     *
     * Three bands, because one subtraction cannot serve a 32-core workstation and a
     * 2-vCPU runner: two cores of headroom above four, one at three or four, and
     * none at two or fewer. The same file mutates in 1m 36s on 8 threads and 12m 16s
     * on 1 (measured, an Infection run), so what the rule hands a small box is most of its wall
     * clock.
     *
     * The third band exists because the second one did nothing for the machine it was
     * written for. `cores - 1` at two cores is 1, and so is `max(1, cores - 2)`, the floor
     * decided there, not the headroom, so the rule that was meant to un-starve a small
     * runner left the smallest one serial. Keeping a core back is only headroom while there
     * is more than one core to keep it from: at two, "headroom" is half the machine and buys
     * a second process that has nothing to do with it. Above that the trade is the one this
     * rule exists to make, because a starved run does not merely take longer. It times
     * mutants out, and Infection scores a timeout as a kill.
     *
     * | cores | threads |     | cores | threads |
     * |---|---|---|---|---|
     * | 1 | 1 | | 4 | 3 |
     * | 2 | 2 | | 8 | 6 |
     * | 3 | 2 | | 32 | 30 |
     *
     * Pass `-j N` when the box is yours and you want a different trade.
     *
     * @param ?int $cores detected core count; null asks the machine
     */
    public static function threadCount(?int $cores = null): int
    {
        $cores ??= MutateResolve::detectCores();

        if ($cores <= self::TINY_BOX_CORES) {
            return max(1, $cores);
        }

        return max(1, $cores - ($cores <= self::SMALL_BOX_CORES ? 1 : 2));
    }

    /**
     * The machine's core count, 0 when it cannot be established.
     */
    public static function detectCores(): int
    {
        $cores = (int) (getenv('NUMBER_OF_PROCESSORS') ?: 0);

        if ($cores < 1 && is_readable('/proc/cpuinfo')) {
            $cores = substr_count((string) file_get_contents('/proc/cpuinfo'), 'processor');
        }

        return max(0, $cores);
    }

    /**
     * The `git` arguments that list what this branch changed.
     *
     * `--diff-filter=AMR`, with the R. A file that was renamed and modified reports as `R`,
     * not `M`, so an `AM` filter dropped the change most likely to need re-proving. With
     * `--name-only` git prints the new path for a rename, which is the one that exists to mutate.
     *
     * The pathspec matches Infection's source scope plus the tests that map into it. See
     * `MutateResolve::sourceRoots()`.
     *
     * @return list<string>
     */
    public static function changedFilesCommand(string $against): array
    {
        return array_merge(
            ['diff', '--name-only', '--diff-filter=AMR', $against, '--'],
            MutateResolve::sourceRoots(),
        );
    }

    /**
     * The top-level directories this tool looks at, for git and for classification alike.
     *
     * One list, because they have to agree: a path git is not asked about cannot be mutated,
     * and a path git reports that `MutateResolve::partitionChanged()` does not recognize is dropped in
     * silence. `tools/` joined `src/` when its library halves gained tests. See tools/infection.json5.
     *
     * @return list<string>
     */
    public static function sourceRoots(): array
    {
        return ['src', 'tests', 'tools'];
    }

    /**
     * Splits a list of changed files into the sources to mutate and the changed tests that map
     * to nothing.
     *
     * The unmapped list is not a diagnostic afterthought: it is the difference between "you
     * changed no code" and "you changed a test this tool cannot trace to a subject", and those
     * two want opposite things from the reader.
     *
     * @param  list<string> $changed repo-relative, forward slashes
     * @return array{sources: list<string>, unmapped: list<string>}
     */
    public static function partitionChanged(string $root, array $changed): array
    {
        $sources = [];
        $unmapped = [];

        foreach ($changed as $file) {
            if (!str_ends_with($file, '.php')) {
                continue;
            }

            if (str_starts_with($file, 'src/') || str_starts_with($file, 'tools/')) {
                $sources[$file] = true;
                continue;
            }

            if (!str_starts_with($file, 'tests/')) {
                continue;
            }

            $subject = MutateResolve::testToSource($root, $file);

            if ($subject !== null) {
                $sources[$subject] = true;
                continue;
            }

            $unmapped[$file] = true;
        }

        // A file can be listed as changed and then deleted in the working tree.
        $existing = array_values(array_filter(
            array_keys($sources),
            static fn(string $file): bool => is_file($root . '/' . $file),
        ));

        sort($existing);

        $unmappedFiles = array_keys($unmapped);
        sort($unmappedFiles);

        return ['sources' => $existing, 'unmapped' => $unmappedFiles];
    }

    /**
     * `tests/Unit/Core/Utils/ByteFormatterTest.php` -> `src/Core/Utils/ByteFormatter.php`.
     *
     * Test names are not always a clean `<Class>Test`: the suite also holds focused files like
     * `CommandRunnerMissingToolTest` and `HttpClientConcurrentTest`. So when the exact strip
     * misses, fall back to the longest class basename in the mirrored src directory that the
     * test name starts with: `CommandRunnerMissingToolTest` -> `CommandRunner`.
     */
    public static function testToSource(string $root, string $testFile): ?string
    {
        if (preg_match('#^tests/(?:Unit|Integration)/(.*)Test\.php$#', $testFile, $matches) !== 1) {
            return null;
        }

        $relative = $matches[1];

        if (str_starts_with($relative, 'Tools/')) {
            return MutateResolve::toolsTestToSource($root, basename($relative));
        }

        $exact = 'src/' . $relative . '.php';
        if (is_file($root . '/' . $exact)) {
            return $exact;
        }

        $directory = str_contains($relative, '/') ? dirname($relative) : '';
        $name = basename($relative);
        $appDirectory = rtrim('src/' . $directory, '/');

        if (!is_dir($root . '/' . $appDirectory)) {
            return null;
        }

        $best = null;

        foreach ((array) scandir($root . '/' . $appDirectory) as $entry) {
            if (!is_string($entry) || !str_ends_with($entry, '.php')) {
                continue;
            }

            $class = substr($entry, 0, -4);

            if ($class !== '' && str_starts_with($name, $class) && ($best === null || strlen($class) > strlen($best))) {
                $best = $class;
            }
        }

        return $best === null ? null : $appDirectory . '/' . $best . '.php';
    }

    /**
     * `MutateResolveTest` -> `tools/mutate-resolve.php`.
     *
     * `tools/` has no namespace and no mirror convention. It is kebab-case scripts, and only
     * the library halves, such as `mutate-resolve.php`, have tests at all. So the
     * match is on the name: the script's kebab basename read as PascalCase, plus `Test`, exactly.
     *
     * An exact match, unlike the src/ mapping, which falls back to the longest class the test name
     * starts with. That fallback is wrong here: `comment-only-diff.php` reads as
     * `CommentOnlyDiff`, which prefixes `CommentOnlyDiffGitTest`, so the fallback would mutate an
     * entry point whose library half is `comment-diff.php`. `CommentOnlyDiffGitTest` therefore
     * maps to nothing, and the tool says so and tells you to pass `--tests=`.
     */
    public static function toolsTestToSource(string $root, string $className): ?string
    {
        foreach ((array) scandir($root . '/tools') as $entry) {
            if (!is_string($entry) || !str_ends_with($entry, '.php')) {
                continue;
            }

            if (MutateResolve::toolsClassName(substr($entry, 0, -4)) === $className) {
                return 'tools/' . $entry;
            }
        }

        return null;
    }

    /**
     * `mutate-resolve` -> `MutateResolve`.
     */
    public static function toolsClassName(string $basename): string
    {
        return str_replace(' ', '', ucwords(str_replace('-', ' ', $basename)));
    }

    /**
     * Every test file mirroring one of these sources, including the focused siblings
     * (`HttpClient.php` -> HttpClientTest, HttpClientConcurrentTest, ...).
     *
     * The glob is a prefix match, so it sweeps siblings that are not tests of this class at
     * all: `Json.php` matches `JsonArrayStreamTest.php`. That is not fixable here without
     * losing the focused-sibling case this exists for, so the tool does not try. It runs, and
     * then `MutateResolve::summaryRefusal()` catches the result (everything Not Covered) after the
     * fact, where the evidence is unambiguous.
     *
     * @param  list<string> $sources
     * @return list<string>
     */
    public static function mirroredTests(string $root, array $sources): array
    {
        $tests = [];

        foreach ($sources as $source) {
            // A directory was passed rather than a file.
            if (is_dir($root . '/' . $source)) {
                foreach (['Unit', 'Integration'] as $suite) {
                    $directory = preg_replace('#^src/#', 'tests/' . $suite . '/', $source);
                    if (is_string($directory) && is_dir($root . '/' . $directory)) {
                        $tests[$directory] = true;
                    }
                }
                continue;
            }

            // tools/ is kebab-case with no mirror directory, and the match is exact in both
            // directions. See MutateResolve::toolsTestToSource() for why the prefix fallback the
            // src/ branch uses would point at the wrong file here.
            if (preg_match('#^tools/(.*)\.php$#', $source, $matches) === 1) {
                $test = 'tests/Unit/Tools/' . MutateResolve::toolsClassName($matches[1]) . 'Test.php';

                if (is_file($root . '/' . $test)) {
                    $tests[$test] = true;
                }
                continue;
            }

            if (preg_match('#^src/(.*)\.php$#', $source, $matches) !== 1) {
                continue;
            }

            $relative = $matches[1];
            $directory = str_contains($relative, '/') ? dirname($relative) : '';
            $class = basename($relative);

            foreach (['Unit', 'Integration'] as $suite) {
                $testDirectory = rtrim('tests/' . $suite . '/' . $directory, '/');

                foreach ((array) glob($root . '/' . $testDirectory . '/' . $class . '*Test.php') as $hit) {
                    if (is_string($hit)) {
                        $tests[$testDirectory . '/' . basename($hit)] = true;
                    }
                }
            }
        }

        $found = array_keys($tests);
        sort($found);

        return $found;
    }

    /**
     * The PHPUnit option string for Infection's initial run.
     *
     * `--order-by=default` is not negotiable (phpunit.xml.dist sets `executionOrder="depends,
     * defects"` and Infection refuses a non-deterministic order), and the test paths have to
     * come last because PHPUnit reads everything after the options as files. A user-supplied
     * `--test-framework-options` is merged in between rather than appended as a second flag:
     * Infection takes the last occurrence of the option, so passing both discarded
     * the mirrored test list and ran the entire 12k-test suite under Xdebug.
     *
     * @param list<string> $tests
     */
    public static function testFrameworkOptions(array $tests, ?string $userOptions): string
    {
        $parts = ['--order-by=default'];

        if ($userOptions !== null && trim($userOptions) !== '') {
            $parts[] = trim($userOptions);
        }

        return implode(' ', array_merge($parts, $tests));
    }

    /**
     * Reads Infection's `summary.log`.
     *
     * Never returns zeros for output it could not read. A mutation tool that answers "0
     * escaped" because the log was truncated reads as a pass.
     *
     * @throws MutateParseException
     */
    public static function parseSummary(string $text): MutateSummary
    {
        $counters = MutateResolve::summaryCounters();
        $seen = [];
        $other = [];

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || preg_match('/^(.+?):\s*(\d+)$/', $line, $matches) !== 1) {
                continue;
            }

            $label = trim($matches[1]);
            $value = (int) $matches[2];

            if (!array_key_exists($label, $counters)) {
                $other[$label] = $value;
                continue;
            }

            if (array_key_exists($label, $seen)) {
                throw new MutateParseException(sprintf(
                    "summary.log lists \"%s\" twice (%d, then %d).\n"
                    . 'Two runs wrote to one file — the numbers below it belong to neither.',
                    $label,
                    $seen[$label],
                    $value,
                ));
            }

            $seen[$label] = $value;
        }

        $missing = array_values(array_diff(array_keys($counters), array_keys($seen)));

        if ($missing !== []) {
            throw new MutateParseException(sprintf(
                "summary.log is missing the counter(s): %s.\n"
                . "Either the run was killed before it wrote them, or this Infection prints a summary\n"
                . 'this tool has never seen. Both mean the score is unknown, which is not the same as good.',
                implode(', ', $missing),
            ));
        }

        return new MutateSummary(
            $seen['Total'],
            $seen['Killed by Test Framework'],
            $seen['Killed by Static Analysis'],
            $seen['Errored'],
            $seen['Syntax Errors'],
            $seen['Escaped'],
            $seen['Timed Out'],
            $seen['Skipped'],
            $seen['Ignored'],
            $seen['Not Covered'],
            $other,
        );
    }

    /**
     * The banner for a run that completed and proved nothing, or null when it proved something.
     *
     * Two shapes, both of which exit 0 out of Infection today:
     *
     * - Nothing was generated. Every mutant was filtered, ignored or never reached.
     * - Nothing was covered. The mutants exist and no test executed a single one. This is
     *   what an explicit path whose mirrored glob only sweeps a sibling's tests looks like,
     *   `src/Core/Utils/Json.php` pulling in `JsonArrayStreamTest`, and 38 others in this tree.
     *
     * @param list<string> $targets what the run was pointed at, for the message
     */
    public static function summaryRefusal(MutateSummary $summary, array $targets = []): ?string
    {
        if ($summary->total !== 0 && $summary->notCovered !== $summary->total) {
            return null;
        }

        $reason = $summary->total === 0
            ? 'Infection generated NO mutants at all.'
            : sprintf(
                'All %d mutants came back NOT COVERED — no test executed one of them.',
                $summary->total,
            );

        $advice = $summary->total === 0
            ? "Everything was filtered, ignored, or is code Infection will not mutate. Nothing\n"
            . "   about this working tree was proved."
            : "The initial run almost certainly picked up a SIBLING's tests: the mirrored glob is a\n"
            . "   prefix match, so Json.php sweeps JsonArrayStreamTest.php. Name the real test file\n"
            . "   with --tests=<path> and run it again.";

        $lines = [
            '',
            '  ================================================================',
            '   NOTHING WAS PROVED — this is not a pass.',
            '',
            '   ' . $reason,
            '   ' . $advice,
        ];

        if ($targets !== []) {
            $lines[] = '';
            $lines[] = '   Targets:';
            foreach ($targets as $target) {
                $lines[] = '     - ' . $target;
            }
        }

        $lines[] = '  ================================================================';
        $lines[] = '';

        return implode("\n", $lines) . "\n";
    }

    /**
     * The refusal to store a run whose kills include mutants no test was run against, or null
     * when there are none.
     *
     * A snapshot is a baseline, and a baseline is the thing every later `--compare` measures
     * against. Void kills in one do not merely overstate that run: they manufacture findings in
     * the next one. A mutant recorded as killed because PHPUnit refused its command line, and
     * escaping when the same run is repeated, reads as `NEWLY ESCAPED`, a
     * regression, exit 1, off a working tree nobody touched. `--compare` neutralizes the pairs
     * it can see, but only for snapshots that carry the label; the cheaper fix is not to write
     * the baseline. `--allow-void` is there for the one case that needs it: measuring the void
     * count itself, which is what an Infection run did to establish trap 20.
     *
     * @param list<string> $targets what the run was pointed at, for the message
     */
    public static function voidRefusal(int $void, int $total, string $label, array $targets = []): ?string
    {
        if ($void <= 0) {
            return null;
        }

        $lines = [
            '',
            '  ================================================================',
            '   NO SNAPSHOT WAS WRITTEN — this run cannot be a baseline.',
            '',
            sprintf('   %d of %d mutants were scored KILLED off a PHPUnit that reached no', $void, $total),
            '   verdict. Either it refused its own command line and ran no test at all — on',
            '   Windows, the emptied --filter of trap 20; apply the vendor patch, which',
            '   `composer install` does — or every test ran and PASSED and something exited the',
            '   run before the summary, which trap 24 measured as the stray-data-root guard.',
            '   That guard prints its reason to stdout, so the run above says which test it',
            '   was. Infection reads both shapes as a kill.',
            '',
            '   Stored as a baseline, each of these becomes a NEWLY ESCAPED finding in the',
            '   next comparison — a regression reported off a tree nobody changed.',
            '',
            sprintf('   Pass --allow-void to store it anyway (label: %s), which is right only when', $label),
            '   the void count itself is what you are measuring.',
        ];

        if ($targets !== []) {
            $lines[] = '';
            $lines[] = '   Targets:';
            foreach ($targets as $target) {
                $lines[] = '     - ' . $target;
            }
        }

        $lines[] = '  ================================================================';
        $lines[] = '';

        return implode("\n", $lines) . "\n";
    }

    /**
     * Every escaped mutant of a run, named unambiguously, one per line.
     *
     * Infection's own `escaped.log` is two things this is not. It holds three sections,
     * `Escaped`, `Timed Out` and `Skipped`, so grepping it whole reads about a third too high
     * (trap 11); and it names a mutant by file and line, so the two `LogicalOr` mutants of
     * `SrtLine.php:333` are one entry read twice (trap 19/20). This list is escapes only, and
     * each carries what the mutant wrote.
     *
     * @param  array<string,MutantRecord> $mutants
     * @return list<string>
     */
    public static function escapedListing(array $mutants): array
    {
        $lines = [];

        foreach ($mutants as $mutant) {
            if ($mutant->status === 'escaped') {
                $lines[] = $mutant->describe();
            }
        }

        sort($lines);

        return $lines;
    }

    /**
     * The lines this tool prints after a run, in the order they must be read.
     *
     * Timeouts come first, before any count of kills. A mutant that exceeds the timeout is
     * scored as KILLED, so a loaded box reports a better score than it earned, 1,829 of 2,784
     * on the run that established the 1% line. The escaped count is taken from `summary.log`,
     * never by counting `escaped.log`, which holds three sections (Escaped / Timed Out /
     * Skipped) and reads about a third too high when grepped whole.
     *
     * And the kill count is printed net of void kills. `summary.log` has no such column and
     * Infection counted those as kills, so the number is passed in from the JSON report, and
     * the line above it says how many were subtracted and why. On the run that found this,
     * `summary.log` said 3,471 killed and 1,086 of them were a PHPUnit that never started.
     *
     * Zero is said out loud, and "not checked" is a third answer. A silent report is
     * ambiguous between "I counted the void kills and there were none" and "I never had a JSON
     * report to count them in", and those two deserve opposite amounts of trust. `null` is the
     * second: Infection wrote no JSON, so the kill count below it is Infection's own and may
     * carry void kills nobody has subtracted.
     *
     * @param int|null $void kills in which no test ran, from MutantSnapshot::voidCount();
     *                       null when there was no JSON report to count them in
     * @return list<string>
     */
    public static function summaryLines(MutateSummary $summary, ?int $void = null): array
    {
        $ratio = $summary->timeoutRatio();
        $subtracted = $void ?? 0;

        $lines = [
            sprintf(
                'mutate: timed out %d of %d (%.1f%%) — a timed-out mutant is scored as KILLED.',
                $summary->timedOut,
                $summary->total,
                $ratio * 100,
            ),
        ];

        if ($ratio > 0.01) {
            $lines[] = '';
            $lines[] = '  ****************************************************************';
            $lines[] = sprintf(
                '   %.1f%% OF MUTANTS TIMED OUT — the score above is inflated.',
                $ratio * 100,
            );
            $lines[] = '   Infection counts a timeout as a kill. Re-run with fewer threads (-j N)';
            $lines[] = '   on an idle box before believing any number in this report.';
            $lines[] = '  ****************************************************************';
            $lines[] = '';
        }

        if ($void === null) {
            $lines[] = 'mutate: VOID kills were NOT CHECKED — Infection wrote no JSON report.';
        } elseif ($void === 0) {
            $lines[] = 'mutate: 0 kills are VOID.';
        } else {
            $lines[] = '';
            $lines[] = '  ****************************************************************';
            $lines[] = sprintf(
                '   %d KILLS ARE VOID — PHPUnit reached no verdict on them.',
                $void,
            );
            $lines[] = '   Either it refused its command line and ran nothing (trap 20 — apply the';
            $lines[] = '   vendor patch with `composer install`), or every test ran and PASSED and the';
            $lines[] = '   run was exited before the summary (trap 24 — a run-wide gate such as the';
            $lines[] = '   stray-data-root guard; its report is on STDOUT above, naming the test).';
            $lines[] = '   They are subtracted from the kill count below; see';
            $lines[] = '   docs/TESTING.md "Mutation testing traps", traps 20 and 24.';
            $lines[] = '  ****************************************************************';
            $lines[] = '';
        }

        $lines[] = sprintf(
            'mutate: %d escaped, %d killed%s, %d ignored, %d not covered (of %d).',
            $summary->escaped,
            $summary->killedByTestFramework + $summary->killedByStaticAnalysis - $subtracted,
            $subtracted > 0 ? sprintf(' (%d void kills subtracted)', $subtracted) : '',
            $summary->ignored,
            $summary->notCovered,
            $summary->total,
        );

        if ($summary->escaped > 0) {
            $lines[] = 'mutate: read var/local/infection/escaped.log — its FIRST section only.';
        }

        if ($summary->other !== []) {
            foreach ($summary->other as $label => $value) {
                $lines[] = sprintf('mutate: summary.log also reported "%s: %d".', $label, $value);
            }
        }

        return $lines;
    }

    /**
     * The banner for a run that has nothing to point Infection at.
     *
     * Two different situations share one shape. "No src/*.php file changed against
     * master" is true when you changed nothing, and also true when you changed a test that
     * maps to no subject, 254 of the 1,230 test files here do that, whole directories at a
     * time (`tests/Unit/Web/Views`, `tests/Unit/PHPStan`, `tests/Unit/Deployment`). Told the
     * first message, you go and look at git; the actual answer is to name the subject.
     *
     * @param list<string> $unmappedTests
     */
    public static function noSourcesMessage(string $base, array $unmappedTests): string
    {
        $lines = [
            '',
            '  ================================================================',
            '   NOTHING WAS MUTATED — this is not a pass.',
            '',
        ];

        if ($unmappedTests === []) {
            $lines[] = sprintf('   No src/*.php file changed against \'%s\', and no changed test', $base);
            $lines[] = '   under tests/ mapped back to one. Mutation testing proved nothing';
            $lines[] = '   about this working tree.';
        } else {
            $lines[] = sprintf(
                '   %d changed test file(s) map to no src file; pass the subject path',
                count($unmappedTests),
            );
            $lines[] = '   explicitly:';
            $lines[] = '';
            foreach ($unmappedTests as $test) {
                $lines[] = '     - ' . $test;
            }
            $lines[] = '';
            $lines[] = '     php tools/mutate.php src/Path/To/Subject.php --tests=' . $unmappedTests[0];
        }

        $lines[] = '  ================================================================';
        $lines[] = '';

        return implode("\n", $lines) . "\n";
    }

    /**
     * Infection's per-status result lists, as `JSON key => the status this tool records`.
     *
     * Every one of them is required to be present. A future Infection that renames a list is
     * a thing this tool must say out loud: reading a renamed list without a word as "no
     * mutants of that status" turns an escape into an absence, and an absence compares as the
     * denominator effect rather than as a regression. The same reasoning as
     * `MutateResolve::summaryCounters()` above.
     *
     * @return array<string,string>
     */
    public static function mutantStatuses(): array
    {
        return [
            'escaped'                => 'escaped',
            'timeouted'              => 'timedOut',
            'killed'                 => 'killed',
            'killedByStaticAnalysis' => 'killedByStaticAnalysis',
            'errored'                => 'errored',
            'syntaxErrors'           => 'syntaxError',
            'uncovered'              => 'uncovered',
            'ignored'                => 'ignored',
        ];
    }

    /**
     * The `stats` counter each result list must agree with, as `JSON list key => stats key`.
     *
     * @return array<string,string>
     */
    public static function mutantStatForList(): array
    {
        return [
            'escaped'                => 'escapedCount',
            'timeouted'              => 'timeOutCount',
            'killed'                 => 'killedCount',
            'killedByStaticAnalysis' => 'killedByStaticAnalysisCount',
            'errored'                => 'errorCount',
            'syntaxErrors'           => 'syntaxErrorCount',
            'uncovered'              => 'notCoveredCount',
            'ignored'                => 'ignoredCount',
        ];
    }

    /**
     * The `stats` keys a JSON report is required to carry, and whether the value must be an int.
     *
     * @return array<string,bool>
     */
    public static function mutantStats(): array
    {
        return [
            'totalMutantsCount'           => true,
            'killedCount'                 => true,
            'killedByStaticAnalysisCount' => true,
            'notCoveredCount'             => true,
            'escapedCount'                => true,
            'errorCount'                  => true,
            'syntaxErrorCount'            => true,
            'skippedCount'                => true,
            'ignoredCount'                => true,
            'timeOutCount'                => true,
            'msi'                         => false,
            'mutationCodeCoverage'        => false,
            'coveredCodeMsi'              => false,
        ];
    }

    /**
     * Whether this mutant's `processOutput` carries no verdict, a "kill" Infection recorded
     * off a PHPUnit that never said whether the tests passed.
     *
     * Four shapes, and they are not the same failure. Shapes 1 and 2 are a PHPUnit that
     * refused to start, so no test ever ran (trap 20). Shape 3 is the opposite end: every test
     * ran and passed, and the summary never got printed ({@see isTruncatedPassingRun()},
     * trap 24). Shape 4 is shape 3 with its cause written down
     * ({@see carriesStrayDataRootReport()}), the stray-data-root guard now reports on STDOUT,
     * which Infection keeps, so the run says in words why it has no summary. All four are the
     * same answer, this run graded nothing, which is why they share a status.
     *
     * Shape 4 is not optional once the guard prints to stdout, and that is worth stating
     * plainly: shape 3's predicate is "the progress region contains no letter". A report
     * printed on stdout puts several hundred letters in that region, so moving the
     * guard's message off STDERR, which is what makes the reason survivable at all, would
     * have converted every one of those voids into a scored kill. The two changes
     * only work as a pair.
     *
     * Measured 2026-09-03, and the reason `void` exists as a status at all. On Windows,
     * Infection's per-mutant `--filter` regex is emptied before it reaches PHPUnit whenever it
     * lands in a particular length band (trap 20). `--filter` then has no value, PHPUnit refuses
     * the command line, exits non-zero, and Infection reads a non-zero exit as a kill. On one
     * `src/MediaProcessing/Subtitles/Fixing` run, 1,086 of 3,471 kills were this: 31% of the
     * score, off tests that were never executed.
     *
     * Two shapes, and the second was only separated from a genuine kill by running the same
     * target with the fix in place. Classifying every kill of that run by its output:
     *
     * | output                            | unpatched | patched | what it is                    |
     * |-----------------------------------|-----------|---------|-------------------------------|
     * | a test ran (`Tests: N` / `OK (…)`)| 2,230     | 3,236   | ordinary kills                |
     * | `Required argument for option …`  | 1,086     | 0       | void, shape 1                 |
     * | empty, nothing at all             | 148       | 0       | void, shape 2                 |
     * | `Premature end of PHP process`    | 7         | 13      | genuine: the mutant killed PHP |
     *
     * Shape 2 is the process never starting. Probed directly: with Infection's real option set
     * (a ~175-character generated config path), a filter of 7,400 characters runs, 7,600 to
     * ~7,770 starts no process at all, exit non-zero, not one byte of output, and from
     * ~7,800 the argument vanishes instead and the process runs without it, which is shape 1.
     * Three regimes, two of them void.
     *
     * Empty output was read as "the mutant crashed the interpreter" until the patched run
     * settled it: 0 empty-output kills with the patch, and 0 on Linux, while the genuine
     * crashes rose 7 → 13, because mutants that had been scored kills without running were
     * finally run. A crashing mutant is reported with output ("Premature end of PHP process");
     * PHPUnit cannot run and print nothing, since it prints its banner first. So an empty
     * output means no process, and no process means no verdict.
     *
     * Shape 1 is asserted narrowly on purpose: the phrase alone is not enough. `MutateResolveTest`
     * asserts on that exact message, so mutating this method makes it appear in a failing test's
     * diff, 9 such mutants in one Linux run, every one a genuine kill. The match is anchored to
     * a line start and paired with "no test ran", and each guard rejects all 9 on its own.
     */
    public static function isVoidTestRun(string $processOutput): bool
    {
        // Shape 2: no output at all. Infection captures the mutant process's stdout and stderr,
        // and PHPUnit prints its banner before anything else, so silence is not a quiet test
        // run, it is the absence of a process.
        if ($processOutput === '') {
            return true;
        }

        // Shape 3: every selected test ran and passed, and the process ended before the printer.
        if (MutateResolve::isTruncatedPassingRun($processOutput)) {
            return true;
        }

        // Shape 4: the same ending, with the reason still attached.
        if (MutateResolve::carriesStrayDataRootReport($processOutput)) {
            return true;
        }

        $refused = preg_match(
            '/^(?:Required argument for option "[^"]*" is missing'
            . '|Unknown option "[^"]*"'
            . '|Option "[^"]*" is ambiguous\.'
            . '|Option "[^"]*" does not allow an argument)/m',
            $processOutput,
        ) === 1;

        if (!$refused) {
            return false;
        }

        return preg_match('/^(?:Tests:\s+\d+|OK\b|No tests executed)/m', $processOutput) !== 1;
    }

    /**
     * Void shape 4: the run ended in this repository's own stray-data-root guard, and said so.
     *
     * {@see \Tests\Support\DataRoot\FailOnStrayDataRootSubscriber} prints its report to STDOUT
     * and then `exit(1)`s from PHPUnit's `ExecutionFinished` event, after the last test, before
     * the summary printer, which is the only way a PHPUnit extension can move an exit code. So
     * the captured output holds a full passing progress region, the guard's banner, and no
     * verdict line at all; Infection scores the non-zero exit a kill (trap 24).
     *
     * The guard prints to STDOUT, which Infection keeps. On STDERR, which it discards, shape
     * 3 catches the same mutants by inference alone, from "the progress region contains no
     * letter". This shape names the same mutants with their cause in hand, which is what
     * makes printing to stdout worth it: the banner names the offending test, so a run that
     * hits it is diagnosable instead of merely discounted.
     *
     * Paired with "no verdict", exactly as shape 1 is, and for the identical reason. The
     * guard's message is asserted verbatim by `StrayDataRootWatchTest`, so a mutant of the
     * report puts this very banner into a failing test's diff, a genuine kill that must not be
     * voided. When the guard truly fires there is no summary, because it exits before the
     * printer; when a test merely quotes it, PHPUnit prints `Tests: N` / `FAILURES!` as usual.
     * The second clause is the whole difference and it is not decoration.
     */
    public static function carriesStrayDataRootReport(string $processOutput): bool
    {
        if (preg_match('/^STRAY DATA ROOT — this test run created /m', $processOutput) !== 1) {
            return false;
        }

        return preg_match('/^(?:Tests:\s+\d+|OK\b|No tests executed)/m', $processOutput) !== 1;
    }

    /**
     * Void shape 3: PHPUnit ran every selected test, every one passed, and the process ended
     * a mutant escaped
     * ({@see \Infection\TestFramework\PhpUnit\Adapter\PhpUnitAdapter::testsPass()}), so an
     * output with no summary in it falls through to `KILLED_BY_TESTS` however well the
     * so an output with no summary in it falls through to `KILLED_BY_TESTS` however well the
     * tests did. The mutant escaped and was scored a kill.
     *
     * Measured 2026-09-03, and the cause is this repository's own test harness, not Infection
     * and not Windows. `Tests\Support\DataRoot\FailOnStrayDataRootSubscriber` calls `exit(1)`
     * from a PHPUnit `ExecutionFinished` subscriber, which is how a run-wide gate moves the exit
     * code at all, and it fires AFTER the last test and BEFORE the summary. Its report goes to
     * STDERR, and Infection stores `Process::getOutput()`, which is stdout. So the captured
     * output ends at the final progress line, the exit code is 1, and there is no verdict
     * anywhere in what was kept. Proved by instrumenting Infection's own
     * `retrieveDetectionStatus()` on a Debian 13 lab clone and printing the stderr it discards:
     * 39 of one `Subtitles/Fixing` run's kills carried `STRAY DATA ROOT, this test run created
     * /home/lab/scripts/data`, exit 1, stdout ending at `358 / 358 (100%)`.
     *
     * Which is why it is a platform difference without being a platform bug. The guard is
     * armed only when `<checkout>/data` does not exist as the run starts; the development host's
     * checkouts have one, a freshly extracted tree does not. An Infection run's 43-on-Linux against
     * 5-on-Windows is that and nothing else, measured again here at 51 on Linux and 0 on
     * Windows on one commit, the Windows worktree having a `data/`. It is also
     * load-dependent, because ten mutant processes share one checkout and one directory: a
     * process that starts while another's stray root is standing sees it as pre-existing and
     * stays quiet. A 4-thread run of one file reproduced none of it.
     *
     * The predicate is "the progress region contains no letter", and that single guard is
     * what keeps it off every genuine kill. PHPUnit says why it stopped in words, `F`, `E`, a
     * `Fatal error:`, a `Premature end of PHP process`, a refusal, and a passing progress
     * region is nothing but dots, counters and their padding. Checked against the same run:
     * of 53 kills carrying no verdict line, this voids the 15 whose stream is all passes and
     * leaves all 38 that end at an `F` alone, plus the 13 `Premature end` kills the caller
     * already excludes. A crash cannot reach this branch without printing a word first.
     *
     * Three equivalent mutants live in the four lines below, recorded rather than chased
     *. `strpos(…, $header + 2)`, the offset can only ever land inside
     * `Configuration:`, whose next newline is the same one, because the `+ 1` position is
     * pinned to the `C` by the very string that was searched for. `substr(…, $endOfLine + 0)`
     * keeps the newline itself, and `trim()` takes it straight back off. And the second
     * `return false`, at `$endOfLine === false`: reaching it needs the output to hold
     * `\nConfiguration:` with no newline after it, so the fall-through still has those letters
     * in the region and still answers false. No test can separate any of the three.
     */
    public static function isTruncatedPassingRun(string $processOutput): bool
    {
        // The progress region is everything after PHPUnit's `Configuration:` header line. No
        // such line means PHPUnit never got as far as its banner, which is shape 2's business.
        $header = strpos($processOutput, "\nConfiguration:");

        if ($header === false) {
            return false;
        }

        $endOfLine = strpos($processOutput, "\n", $header + 1);

        if ($endOfLine === false) {
            return false;
        }

        $progress = trim(substr($processOutput, $endOfLine + 1));

        // Dots, the counters and their padding, and nothing else. One `F`, `E`, `W`, `R`, `S`,
        // `I` or `D`, or one word of PHPUnit's or PHP's own error text, and this is not it.
        if ($progress === '' || preg_match('/^[.\s\d\/()%]+$/', $progress) !== 1) {
            return false;
        }

        // ...and the last thing it printed was the final progress line, so every selected test
        // really did run. A stream that stops at 52% is a process that died mid-suite.
        return preg_match('/(\d+)\s*\/\s*\1\s*\(\s*100%\)$/', $progress) === 1;
    }

    /**
     * One entry of one Infection result list, as a `MutantRecord`.
     *
     * A `killed` entry whose output shows PHPUnit refusing to start is re-labeled `void`
     * here rather than downstream, because this is the only place that still has the
     * `processOutput`, the record does not carry it (it is the whole console
     * transcript, per mutant). {@see isVoidTestRun()} for what the label means and what it
     * cost. Only `killed` is re-read: a refusal exits non-zero, and every other list Infection
     * writes is reached by some other exit code, so looking for it there would be looking
     * where it cannot be.
     *
     * @param  mixed $entry
     * @throws MutateParseException
     */
    public static function mutantFromJson(mixed $entry, string $status, string $tree): MutantRecord
    {
        if (!is_array($entry) || !is_array($entry['mutator'] ?? null)) {
            throw new MutateParseException(sprintf(
                'a "%s" entry in mutants.json carries no "mutator" object — it cannot be keyed.',
                $status,
            ));
        }

        $mutator = $entry['mutator'];

        foreach (['mutatorName', 'originalFilePath', 'mutatedSourceCode'] as $field) {
            if (!is_string($mutator[$field] ?? null) || $mutator[$field] === '') {
                throw new MutateParseException(sprintf(
                    'a "%s" mutant is missing "mutator.%s" — every part of the key is load-bearing, and'
                    . ' a mutant with a partial key matches the wrong one in the other run.',
                    $status,
                    $field,
                ));
            }
        }

        $line = $mutator['originalStartLine'] ?? null;

        if (!is_int($line)) {
            throw new MutateParseException(sprintf(
                'a "%s" mutant on %s has no integer "mutator.originalStartLine".',
                $status,
                is_string($mutator['originalFilePath']) ? $mutator['originalFilePath'] : '(unknown file)',
            ));
        }

        /** @var string $name */
        $name = $mutator['mutatorName'];
        /** @var string $path */
        $path = $mutator['originalFilePath'];
        /** @var string $code */
        $code = $mutator['mutatedSourceCode'];

        $diff        = is_string($entry['diff'] ?? null) ? $entry['diff'] : '';
        $replacement = MutateResolve::mutantReplacement($diff);
        $output      = is_string($entry['processOutput'] ?? null) ? $entry['processOutput'] : '';

        if ($status === 'killed' && MutateResolve::isVoidTestRun($output)) {
            $status = MUTATE_STATUS_VOID;
        }

        return new MutantRecord(
            MutateResolve::relativePath($path, $tree),
            $line,
            $name,
            MutateResolve::mutantSignature($diff, $code),
            $status,
            $replacement,
        );
    }

    /**
     * A mutant's removed and replacement text, hashed. It is the part of the key that separates
     * two mutants of the same mutator on the same line.
     *
     * Measured, and not what it looks like it should be. `mutator.mutatedSourceCode` sounds like
     * the mutated node; it is the entire mutated file, 71,394 bytes for every one of the 270
     * mutants of `tools/mutate-resolve.php`, differing from `originalSourceCode` by the one edit.
     * Hashing that gives a unique key, but a whole-file one: change a comment at the bottom of the
     * file and every mutant in it re-keys, so a run captured after any production edit reports its
     * entire file as escapes that vanished plus an equal pile of newly revealed ones. The signal
     * this tool exists to give would be buried by the first thing anyone does after reading it.
     *
     * `diff` carries the edit locally in its signed removal and replacement lines. The removed
     * lines separate deletions that share a replacement after comment normalization, such as two
     * removed match arms. A mutant whose file changes elsewhere keeps these lines and so keeps its
     * identity. The `---` and `+++` headers name files and are not part of the edit.
     *
     * The whole-file hash stays as the fallback for a report with no diff, a key that is too
     * sensitive still keys, and inventing a constant here would merge every such mutant into one.
     */
    public static function mutantSignature(string $diff, string $mutatedCode): string
    {
        $changes = [];
        $inHunk = false;

        foreach (preg_split('/\r\n|\n|\r/', $diff) ?: [] as $line) {
            if (str_starts_with($line, '@@')) {
                $inHunk = true;
                continue;
            }
            if (!$inHunk && (str_starts_with($line, '---') || str_starts_with($line, '+++'))) {
                continue;
            }
            if (str_starts_with($line, '-') || str_starts_with($line, '+')) {
                $changes[] = $line;
            }
        }

        return $changes === [] ? sha1($mutatedCode) : sha1(implode("\n", $changes));
    }

    /**
     * The `+` lines of a mutant's diff, the replacement text itself.
     *
     * @return list<string>
     */
    public static function addedLines(string $diff): array
    {
        $added = [];

        foreach (preg_split('/\r\n|\n|\r/', $diff) ?: [] as $line) {
            if (str_starts_with($line, '+') && !str_starts_with($line, '+++')) {
                $added[] = substr($line, 1);
            }
        }

        return $added;
    }

    /**
     * A mutant's replacement text on one line, for naming it in a report.
     *
     * `file:line:mutator` is not an identity. `SrtLine.php:333` carries two `LogicalOr`
     * mutants, the two `||` of one condition, and a round that reads its escape list sees one
     * name twice and takes it for one finding. An Infection run's trap 19 recorded exactly that: a
     * `SrtLine:333 LogicalOr` was planted by hand, killed by 15 tests, and written up as the
     * tool contradicting itself. It was the other `||`. So every place this tool names a mutant
     * appends what the mutant actually wrote.
     *
     * Empty for a removal mutant. `ReturnRemoval`, `FunctionCallRemoval` and
     * `MethodCallRemoval` add no line, which is itself the honest answer: those really are
     * replacement text, and {@see MutantSnapshot::movedIndex()} already drops their line-less
     * key for that reason.
     *
     * Cut by character rather than by byte, and validated afterwards. Both were measured on
     * the first real run. `substr()` at 72 bytes landed inside a multi-byte sequence of a
     * `preg_replace` whose pattern holds a literal `\u{feff}`, leaving one malformed
     * replacement in 4,375. `json_encode()` refuses a malformed string for the whole document, so
     * that single mutant cost the entire snapshot, a 4-minute run stored as nothing, from a
     * truncation that looked like formatting.
     */
    public static function mutantReplacement(string $diff): string
    {
        $added = MutateResolve::addedLines($diff);

        if ($added === []) {
            return '';
        }

        $text = trim((string) preg_replace('/\s+/', ' ', implode(' ', $added)));

        if (mb_strlen($text, 'UTF-8') > MUTATE_REPLACEMENT_WIDTH) {
            $text = mb_substr($text, 0, MUTATE_REPLACEMENT_WIDTH - 1, 'UTF-8') . '…';
        }

        // A source file is not guaranteed to be UTF-8, because this repo holds cp1252 and
        // mixed-encoding bytes, so a diff of one need not be either. Substituting is the honest
        // degradation for display text; guessing an encoding would invent characters, and letting
        // it through would cost the snapshot the same way the truncation did.
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    /**
     * Refuses a result list whose length disagrees with the counter that describes it.
     *
     * The one exception is `uncovered`. With `--only-covered` Infection writes `notCoveredCount`
     * but an empty `uncovered` list on purpose (`JsonReporter::$onlyCoveredMode`), so an empty
     * list against a non-zero count is a legitimate configuration and not damage. Any other
     * mismatch is a truncated or doubled file.
     *
     * @param  array<string,int|float> $stats
     * @throws MutateParseException
     */
    public static function assertListCount(string $listName, int $found, array $stats, string $counter): void
    {
        $expected = (int) ($stats[$counter] ?? 0);

        if ($found === $expected) {
            return;
        }

        if ($listName === 'uncovered' && $found === 0) {
            return;
        }

        throw new MutateParseException(sprintf(
            "mutants.json lists %d \"%s\" mutant(s) but its \"%s\" counter says %d.\n"
            . 'The file does not add up, so neither would a diff of it.',
            $found,
            $listName,
            $counter,
            $expected,
        ));
    }

    /**
     * A key for this record that is not already taken.
     *
     * Two mutants really can share (file, line, mutator, mutated source), one line holding two
     * identical sub-expressions produces exactly that. The collisions are suffixed rather than
     * merged so the map stays lossless; which of the two gets `#2` is a tie-break between mutants
     * that are indistinguishable by construction, so nothing downstream can be misled by it.
     *
     * @param array<string,MutantRecord> $taken
     */
    public static function uniqueKey(array $taken, MutantRecord $record): string
    {
        $key = $record->key();

        if (!array_key_exists($key, $taken)) {
            return $key;
        }

        $suffix = 2;
        while (array_key_exists($key . '#' . $suffix, $taken)) {
            ++$suffix;
        }

        return $key . '#' . $suffix;
    }

    /**
     * An absolute path from Infection, made repo-relative against the tree it ran in.
     *
     * Falls back to the normalized absolute path when the file is outside the tree, which is
     * visible in the report rather than rewritten without a word.
     */
    public static function relativePath(string $path, string $tree): string
    {
        $normalized = str_replace('\\', '/', $path);
        $root = rtrim(str_replace('\\', '/', $tree), '/') . '/';

        if ($root !== '/' && stripos($normalized, $root) === 0) {
            return substr($normalized, strlen($root));
        }

        return $normalized;
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function snapshotString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * @param  array<array-key,mixed> $data
     * @return list<string>
     */
    public static function snapshotStrings(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn(mixed $item): bool => is_string($item)));
    }

    /**
     * @param  array<array-key,mixed> $stats
     * @return array<string,int|float>
     */
    public static function snapshotNumbers(array $stats): array
    {
        $numbers = [];

        foreach ($stats as $name => $value) {
            if (is_string($name) && (is_int($value) || is_float($value))) {
                $numbers[$name] = $value;
            }
        }

        return $numbers;
    }

    /**
     * Whether the AFTER run's timeouts make it impossible to call better than the before run.
     *
     * Trap 1: a timed-out mutant is scored as KILLED. A run whose timeout ratio climbed past the
     * line has kills that may be starvation, so "newly killed" cannot be read as "newly held".
     */
    public static function timeoutsInflated(MutantSnapshot $before, MutantSnapshot $after): bool
    {
        return $after->timeoutRatio() > MUTATE_TIMEOUT_LIMIT
            && $after->timeoutRatio() > $before->timeoutRatio();
    }

    /**
     * Why a mutant that escapes now was absent before.
     *
     * The distinction this draws is the whole reason "newly revealed" is not a regression. A
     * file whose mutant total rose is round 3's denominator effect: a test reached lines that had
     * none, and Infection cannot mutate what no test executes. A file whose total did not rise is
     * a different animal, the code changed under it, and those are worth reading one by one.
     *
     * @param array<string,int> $beforeFiles mutants per file in the before run
     * @param array<string,int> $afterFiles  mutants per file in the after run
     */
    public static function revealedReason(MutantRecord $mutant, array $beforeFiles, array $afterFiles): string
    {
        if (!array_key_exists($mutant->file, $beforeFiles)) {
            return 'its file produced no mutants before';
        }

        $was = $beforeFiles[$mutant->file];
        $now = $afterFiles[$mutant->file] ?? 0;

        if ($now > $was) {
            return sprintf('the file went %d -> %d mutants (a test reached new lines)', $was, $now);
        }

        return sprintf('the file has %d mutants either way — read this one: the CODE moved, not the coverage', $now);
    }

    /**
     * The lines `--compare` prints, in the order they must be read.
     *
     * Both timeout ratios come first, above every finding. Trap 1 again: the ratio decides
     * whether any of the numbers under it mean anything, and a reader who meets it after the
     * verdict has already formed one.
     *
     * @return list<string>
     */
    public static function comparisonLines(MutantSnapshot $before, MutantSnapshot $after, MutantComparison $result): array
    {
        $lines = [];

        foreach (['before' => $before, 'after  ' => $after] as $side => $snapshot) {
            $lines[] = sprintf(
                '%s  %-12s %s  %s  %d mutants, %d escaped, timed out %d (%.1f%%)%s',
                $side,
                $snapshot->label,
                $snapshot->gitHead === '' ? '(no git)    ' : substr($snapshot->gitHead, 0, 12),
                $snapshot->capturedAt,
                $snapshot->stat('totalMutantsCount'),
                $snapshot->stat('escapedCount'),
                $snapshot->stat('timeOutCount'),
                $snapshot->timeoutRatio() * 100,
                $snapshot->voidCount() > 0 ? sprintf(', VOID %d', $snapshot->voidCount()) : '',
            );
        }

        $lines[] = '';

        if ($result->timeoutsInflated) {
            $lines[] = '  ****************************************************************';
            $lines[] = sprintf(
                '   TIMEOUTS ROSE TO %.1f%% (from %.1f%%) — this run CANNOT be called better.',
                $after->timeoutRatio() * 100,
                $before->timeoutRatio() * 100,
            );
            $lines[] = '   Infection scores a timed-out mutant as KILLED, so every "newly killed"';
            $lines[] = '   below may be starvation. Re-capture with fewer threads (-j N) on an idle box.';
            $lines[] = '  ****************************************************************';
            $lines[] = '';
        }

        foreach (
            [
                'NOT COMPARABLE' => $result->blockers,
                'NEWLY ESCAPED'  => $result->newlyEscaped,
                'NEWLY KILLED'   => $result->newlyKilled,
                'VANISHED'       => $result->vanished,
                'REVEALED'       => $result->revealed,
                'UNREADABLE'     => $result->unreadable,
                'NOTE'           => $result->notes,
            ] as $heading => $entries
        ) {
            foreach ($entries as $entry) {
                $lines[] = sprintf('%-15s %s', $heading, $entry);
            }

            if ($entries !== []) {
                $lines[] = '';
            }
        }

        $lines[] = match ($result->exitCode()) {
            2 => $result->blockers !== []
                ? 'RESULT: NOT COMPARABLE — these two snapshots cannot answer the question.'
                : 'RESULT: NOT COMPARABLE — the after run timed out too much to be judged.',
            1 => sprintf(
                'RESULT: REGRESSION — %d mutant(s) escape now that were held before.',
                count($result->newlyEscaped),
            ),
            // revealed then vanished, in that order. These two counts were transposed here
            //   for as long as the line existed, which is the one mistake the whole four-bucket
            //   split exists to prevent: revealed is new coverage and vanished is a mutant that
            //   is no longer generated, and reading one as the other inverts what the run says.
            default => sprintf(
                'RESULT: OK — nothing that was held came loose. %d newly killed, %d revealed, %d vanished.',
                count($result->newlyKilled),
                count($result->revealed),
                count($result->vanished),
            ),
        };

        if ($result->unreadable !== []) {
            $lines[] = sprintf(
                '        %d mutant(s) have NO verdict on one side (VOID) and are in none of those counts.',
                count($result->unreadable),
            );
        }

        return $lines;
    }

    /**
     * Validates a snapshot label.
     *
     * The label is a file name and, later, an argument to `--compare`, which reads anything ending in `.json` as a path,
     * so a label ending that way writes `x.json.json` and can never be diffed.
     *
     * @throws MutateUsageException
     */
    public static function assertLabel(string $label): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $label) !== 1) {
            throw new MutateUsageException(sprintf(
                '--capture needs a label made of letters, digits, dot, dash or underscore, starting with a'
                . ' letter or digit (you wrote `%s`) — e.g. `--capture=before`.',
                $label,
            ));
        }

        if (str_ends_with(strtolower($label), '.json')) {
            throw new MutateUsageException(sprintf(
                "a label may not end in `.json`: `%s` would be written to mutate-%s.json, and `--compare %s`\n"
                . "reads an argument ending in `.json` as a path to a file — so it would look for the wrong\n"
                . 'name and never find the snapshot. Use `%s` instead.',
                $label,
                $label,
                $label,
                substr($label, 0, -5),
            ));
        }
    }

    /**
     * Where mutation snapshots are read and written.
     *
     * It is gitignored, and per-tree by construction, so two sessions capturing concurrently in two worktrees cannot collide.
     */
    public static function snapshotDir(string $tree, ?string $explicit = null): string
    {
        if ($explicit !== null && $explicit !== '') {
            return rtrim(str_replace('\\', '/', $explicit), '/');
        }

        return rtrim(str_replace('\\', '/', $tree), '/') . '/var/local/gate';
    }

    /**
     * The folder Infection works in, its coverage and mutated copies, under the system temp.
     *
     * Nothing reads it after the run, so it stays out of the checkout. It is one folder per
     * tree, named by the tree's folder and a hash of its whole path, because two sessions may
     * mutate at once in two worktrees and Infection empties its folder when it finishes.
     */
    public static function infectionTempDir(string $systemTemp, string $tree): string
    {
        $tree = strtolower(rtrim(str_replace('\\', '/', $tree), '/'));

        return rtrim(str_replace('\\', '/', $systemTemp), '/') . '/tabularr-mutate/'
            . basename($tree) . '-' . substr(md5($tree), 0, 8);
    }

    /**
     * `before` -> `<dir>/mutate-before.json`; a path is taken as written.
     *
     * The `mutate-` prefix tells a mutation snapshot from any other file of the directory.
     */
    public static function snapshotPath(string $dir, string $reference): string
    {
        if (str_contains($reference, '/') || str_contains($reference, '\\') || str_ends_with($reference, '.json')) {
            return str_replace('\\', '/', $reference);
        }

        return $dir . '/mutate-' . $reference . '.json';
    }
}

//  Snapshots, `--capture=<label>` and `--compare <before> <after>`
//
// Why a keyed diff and not two escape counts.
//
// Six mutation rounds each "verified by diffing escape lists"
// by hand, and round 3 measured why that has to be done by NAME and not by TOTAL: with
// `--only-covering-test-cases`, code no test reaches produces no mutants at all, so a new
// test both KILLS mutants and REVEALS lines that had none. `LibraryStatisticsCalculator`
// went 144 escapes -> 158 on a change that was entirely good. An escape total answers a
// question nobody asked; "which named mutant escaped that did not before" is the question.
//
// So each mutant is keyed by (file, line, mutator, sha1 of the mutated source) and the two
// runs are set-differenced. Four buckets fall out, and they are four different decisions,
// see MutantComparison.
//
// These are CLASSES, unlike everything above, and that is deliberate rather than a style
// slip. Trap 12: Infection's XmlCoverageParser queries only
// `/p:phpunit/p:file/p:class/p:method`, so a plain function's coverage is invisible to it
// and every mutant in one is dropped as uncovered. The plain functions in this file cannot
// be mutation-proved at any settings; methods on a class can. New logic that decides a
// verdict goes where the mutation tool can reach it.

/**
 * The schema every mutation snapshot carries, and the only one `--compare` reads.
 *
 * There is no reader for an older shape, because a stale snapshot is re-captured in the time the run takes, and a tolerant reader is one more
 * place a missing number can pass for a zero.
 */
const MUTATE_SNAPSHOT_SCHEMA = 3;

/**
 * The line above which a run's timeouts make its score meaningless.
 *
 * Trap 1: Infection scores a timed-out mutant as KILLED. A run that timed out more than this
 * reports a better result than it earned, so `--compare` will not call it an improvement.
 */
const MUTATE_TIMEOUT_LIMIT = 0.01;

/**
 * How much of a mutant's replacement text is printed beside its name.
 *
 * Long enough to separate two mutants of one mutator on one line, short enough that a list of
 * several hundred stays a list. {@see MutateResolve::mutantReplacement()}.
 */
const MUTATE_REPLACEMENT_WIDTH = 72;

/**
 * The status this tool gives a "kill" in which PHPUnit never ran a test.
 *
 * Not one of Infection's, it is derived from the mutant's own console output, in
 * {@see MutateResolve::isVoidTestRun()}. It exists because Infection has no way to express
 * "this verdict is unknown", and scoring the run without one turned 31% of a target's kills
 * into a number nobody could see was empty. Trap 20.
 */
const MUTATE_STATUS_VOID = 'void';

/**
 * One mutant from Infection's JSON report.
 *
 * The identity is (file, line, mutator, signature) where the signature is a hash of the
 * mutant's own replacement text. See `MutateResolve::mutantSignature()` for why it is not, as it
 * first was, a hash of `mutator.mutatedSourceCode`.
 */
final readonly class MutantRecord
{
    /**
     * @param string $file        repo-relative, forward slashes
     * @param string $sha         the replacement-text signature, from MutateResolve::mutantSignature()
     * @param string $status      one of MutateResolve::mutantStatuses(), or MUTATE_STATUS_VOID
     * @param string $replacement what the mutant wrote, one line, from MutateResolve::mutantReplacement()
     */
    public function __construct(
        public string $file,
        public int $line,
        public string $mutator,
        public string $sha,
        public string $status,
        public string $replacement = '',
    ) {}

    /** Whether this run could not say what happened to this mutant. {@see MUTATE_STATUS_VOID} */
    public function isVoid(): bool
    {
        return $this->status === MUTATE_STATUS_VOID;
    }

    /**
     * The full identity, used to match a mutant across two runs.
     */
    public function key(): string
    {
        return $this->file . '|' . $this->line . '|' . $this->mutator . '|' . $this->sha;
    }

    /**
     * The identity WITHOUT the line.
     *
     * This is what lets `--compare` tell "the line moved" from "the mutant is gone". Adding
     * a test above a function shifts every mutant in it by the number of lines added, and
     * without this every one of them would report as an escape that vanished, a wall of
     * findings off an edit that changed no behavior at all.
     */
    public function movedKey(): string
    {
        return $this->file . '|' . $this->mutator . '|' . $this->sha;
    }

    /**
     * `src/Core/Utils/ByteFormatter.php:42:PublicVisibility  +  protected function format(`,
     * the named-mutant form the audit rounds diff by hand, plus what the mutant wrote.
     *
     * The `+` half is not decoration. Without it two mutants of one mutator on one line print
     * the same name, and a reader takes two findings for one, which is what happened to
     * `SrtLine.php:333`, whose two `||` share `LogicalOr` (trap 19, corrected in trap 20).
     * A removal mutant adds no line and prints the name alone, which is accurate.
     *
     * `$note` is the verdict clause the comparison adds, `(now killed)`, `— the line moved to
     * 41`. It goes between the name and the `+`, so the replacement text is always last and
     * cannot be misread as part of the note.
     */
    public function describe(string $note = ''): string
    {
        $line = $this->file . ':' . $this->line . ':' . $this->mutator;

        if ($note !== '') {
            $line .= ' ' . $note;
        }

        return $this->replacement === '' ? $line : $line . '  +  ' . $this->replacement;
    }

    /**
     * @return array{file: string, line: int, mutator: string, sha: string, status: string, replacement: string}
     */
    public function toArray(): array
    {
        return [
            'file'        => $this->file,
            'line'        => $this->line,
            'mutator'     => $this->mutator,
            'sha'         => $this->sha,
            'status'      => $this->status,
            'replacement' => $this->replacement,
        ];
    }

    /**
     * @param  array<string,mixed> $row
     * @throws MutateParseException
     */
    public static function fromArray(array $row): self
    {
        // `replacement` is checked for PRESENCE, not for content: a removal mutant legitimately
        // has none, and an empty string is the honest record of that. A missing key is different,
        // it means a snapshot written before the field existed, which schema 2 already refuses,
        // and reading one without a word would retire the disambiguation `describe()` exists for.
        if (!is_string($row['replacement'] ?? null)) {
            throw new MutateParseException(
                'a recorded mutant has no "replacement" text. Two mutants of one mutator on one line are'
                . ' told apart by it, so without it a report can name one finding twice; re-capture.',
            );
        }

        foreach (['file', 'mutator', 'sha', 'status'] as $field) {
            if (!is_string($row[$field] ?? null) || $row[$field] === '') {
                throw new MutateParseException(sprintf(
                    'a recorded mutant is missing its "%s" — the snapshot cannot be keyed, and a'
                    . ' mutant that cannot be keyed silently drops out of both sides of the diff.',
                    $field,
                ));
            }
        }

        if (!is_int($row['line'] ?? null)) {
            throw new MutateParseException(
                'a recorded mutant is missing its "line" — see above; the key would not be unique.',
            );
        }

        /** @var string $file */
        $file = $row['file'];
        /** @var string $mutator */
        $mutator = $row['mutator'];
        /** @var string $sha */
        $sha = $row['sha'];
        /** @var string $status */
        $status = $row['status'];

        /** @var string $replacement */
        $replacement = $row['replacement'];

        return new self($file, $row['line'], $mutator, $sha, $status, $replacement);
    }
}

/**
 * One captured mutation run, the metadata that says whether two of them may be compared, and
 * every mutant it produced.
 */
final readonly class MutantSnapshot
{
    /**
     * @param list<string>               $targets what the run was pointed at, repo-relative
     * @param array<string,int|float>    $stats   Infection's own `stats` block, verbatim
     * @param array<string,MutantRecord> $mutants keyed by MutantRecord::key()
     */
    public function __construct(
        public string $label,
        public string $capturedAt,
        public string $tree,
        public array $targets,
        public ?int $threads,
        public string $gitHead,
        public string $gitBranch,
        public int $gitDirty,
        public array $stats,
        public array $mutants,
    ) {}

    /** Peak bytes needed to read one byte of Infection's JSON report (measured, see below). */
    private const int JSON_READ_HEADROOM = 3;

    /** Never raise the limit for a report small enough to read with the usual one. */
    private const int JSON_READ_FLOOR = 256 * 1024 * 1024;

    /**
     * The `memory_limit` this process needs to read a report of `$bytes`, or null when the
     * limit it already has will do.
     *
     * Infection's JSON report carries `mutatedSourceCode`, the WHOLE mutated file, once
     * per mutant (trap 16), so the report grows with file size TIMES mutant count rather
     * than with the number of findings: `MediaTableRepository.php`'s 2,263 lines produced a
     * 260 MB report, and `file_get_contents()` on it died with
     * "Allowed memory size of 134217728 bytes exhausted", PHP's CLI default. That fatal is
     * the worst possible shape for this tool: the Infection run itself had already finished
     * and printed its score, so the failure read as a completed run whose snapshot simply
     * never appeared. Same trap as `phpstan --memory-limit=1G` in this repository.
     *
     * Measured on that report: 260 MB of JSON peaked at 536 MB (the string plus the decoded
     * arena), so the headroom below is that 2.1x rounded up to 3.
     *
     * @param string $currentLimit `ini_get('memory_limit')` verbatim; '-1' means unlimited
     */
    public static function jsonMemoryLimit(int $bytes, string $currentLimit): ?int
    {
        $needed = max(self::JSON_READ_FLOOR, max(0, $bytes) * self::JSON_READ_HEADROOM);
        $current = self::parseMemoryLimit($currentLimit);

        if ($current === null || $current >= $needed) {
            return null;
        }

        return $needed;
    }

    /**
     * Whether a raise is worth telling the operator about.
     *
     * Only when the report is what demanded it. The floor above is larger than PHP's own
     * CLI default, so an ordinary capture raises the limit on every run, and announcing
     * that would print "raised memory_limit to 256MB to read a 0MB JSON report", a line that
     * names a problem the operator does not have, printed beside every score, which is how
     * the one run where the size really is the story stops being read. The floor is this
     * tool's own housekeeping and is silent; a report whose size drives the number past it
     * is news.
     */
    public static function jsonRaiseIsWorthReporting(int $bytes): bool
    {
        return max(0, $bytes) * self::JSON_READ_HEADROOM > self::JSON_READ_FLOOR;
    }

    /**
     * One `memory_limit` value as bytes, null for unlimited (`-1`) or unreadable, which
     * both mean "do not touch it": raising an unlimited limit would LOWER it.
     */
    public static function parseMemoryLimit(string $value): ?int
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^(-?\d+)([KMG])?$/i', $value, $match) !== 1) {
            return null;
        }

        $number = (int) $match[1];
        if ($number < 0) {
            return null;
        }

        return match (strtoupper($match[2] ?? '')) {
            'K' => $number * 1024,
            'M' => $number * 1024 * 1024,
            'G' => $number * 1024 * 1024 * 1024,
            default => $number,
        };
    }

    /**
     * Timed-out mutants as a fraction of the total, 0.0 when nothing was generated.
     */
    public function timeoutRatio(): float
    {
        $total = $this->stat('totalMutantsCount');

        return $total === 0 ? 0.0 : $this->stat('timeOutCount') / $total;
    }

    /**
     * One `stats` counter as an int, 0 when it was never recorded.
     */
    public function stat(string $name): int
    {
        return (int) ($this->stats[$name] ?? 0);
    }

    /**
     * Every source file this run produced a mutant for.
     *
     * Derived from the mutants, never from `targets`. A target may be a directory, and a
     * directory whose files were all filtered out contributes no mutants, so `targets` says
     * what was ASKED for and this says what was actually looked at. `--compare` needs the
     * second: a mutant can only be judged against a file the other run also mutated.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $files = [];

        foreach ($this->mutants as $mutant) {
            $files[$mutant->file] = true;
        }

        $found = array_keys($files);
        sort($found);

        return $found;
    }

    /**
     * Every mutant with this status, keyed as the map is.
     *
     * @return array<string,MutantRecord>
     */
    public function withStatus(string $status): array
    {
        return array_filter(
            $this->mutants,
            static fn(MutantRecord $mutant): bool => $mutant->status === $status,
        );
    }

    /**
     * How many of this run's "kills" were mutants PHPUnit never ran a test against.
     *
     * Trap 20. Read this before `killedCount`: the two are not independent, because every one
     * of these is inside it.
     */
    public function voidCount(): int
    {
        return count($this->withStatus(MUTATE_STATUS_VOID));
    }

    /**
     * Every mutant in this run indexed by its line-less identity, so the other run can ask
     * "is this same mutant here, at some other line?" once instead of per lookup.
     *
     * A mutant the other run still holds AT ITS OWN LINE is excluded, and that exclusion is
     * the whole correctness of the pairing. One file can hold the same statement twice,
     * `MediaTableRepository`'s `$overLimit = count($values) > $limit;` appears at 2111 and
     * again at 2191, and those two are one line-less key. Without this clause the first copy
     * answers for the second: a test that reaches line 2191 for the first time (a revealed
     * mutant, which is new coverage) paired against the still-killed copy at 2111 and reported
     * as "2191 escaped, was killed at line 2111", a REGRESSION, exit 1, off a change that
     * held everything it held before. Measured twice in an Infection run, on two different files.
     * A mutant that is anchored in the other run by definition did not move, so it can never
     * be the far end of a move.
     *
     * And a line-less key this run holds more than once is dropped outright, which is
     * the case the anchoring clause above cannot reach: it needs the twin to have stayed at
     * its own line. When a whole file moves, 37 plain functions becoming static methods on a
     * class, nothing is anchored, and a population that GROWS at the same time (those
     * functions had no mutants at all before, see trap 12) leaves many new mutants sharing one
     * old key. Measured on `tools/mutate-resolve.php`: 6 `Continue_` mutants before, all
     * killed, 28 after, and `??=` handed every one of the 13 escaping ones the same killed
     * predecessor. `RESULT: REGRESSION`, 17 of them, on a move that held everything.
     *
     * Removals make it worse rather than rarer: a mutant whose diff has no `+` line, every
     * `ReturnRemoval`, `FunctionCallRemoval`, `MethodCallRemoval`, hashes the empty string, so
     * ALL of them in a file share one key by construction (31 of 1,062 in that run).
     *
     * The cost of dropping an ambiguous key is that a genuine move of a repeated statement
     * reports as vanished-plus-revealed instead of being tracked. That is the right way to be
     * wrong: both of those buckets say "read me", and neither exits 1.
     *
     * Every key that survives holds exactly one mutant, so there is no first-or-last choice
     * left to make. The `??=` that made that choice deterministic is gone with it, because
     * it had become unobservable, which a mutation run said before this sentence did.
     *
     * @param array<string,MutantRecord> $anchored the OTHER run's mutants, by exact key
     * @return array<string,MutantRecord>
     */
    public function movedIndex(array $anchored): array
    {
        $ambiguous = $this->ambiguousMovedKeys($anchored);
        $index     = [];

        foreach ($this->mutants as $mutant) {
            $moved = $mutant->movedKey();

            if (array_key_exists($mutant->key(), $anchored) || array_key_exists($moved, $ambiguous)) {
                continue;
            }

            $index[$moved] = $mutant;
        }

        return $index;
    }

    /**
     * The line-less keys this run holds more than once, given the same exclusion.
     *
     * Kept apart from {@see movedIndex()} because the two answer different questions and the
     * comparison needs both: the index says which mutant a move points at, and this says
     * whether "it moved" was decidable at all. A reason line that does not distinguish
     * "no longer generated" from "there are three of these now and I cannot tell them apart"
     * sends the reader to look for a coverage loss that never happened.
     *
     * @param array<string,MutantRecord> $anchored the OTHER run's mutants, by exact key
     * @return array<string,true>
     */
    public function ambiguousMovedKeys(array $anchored): array
    {
        $seen      = [];
        $ambiguous = [];

        foreach ($this->mutants as $mutant) {
            if (array_key_exists($mutant->key(), $anchored)) {
                continue;
            }

            $moved = $mutant->movedKey();
            if (array_key_exists($moved, $seen)) {
                $ambiguous[$moved] = true;

                continue;
            }

            $seen[$moved] = true;
        }

        return $ambiguous;
    }


    /**
     * How many mutants this run produced per file.
     *
     * @return array<string,int>
     */
    public function countByFile(): array
    {
        $counts = [];

        foreach ($this->mutants as $mutant) {
            $counts[$mutant->file] = ($counts[$mutant->file] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'schema'      => MUTATE_SNAPSHOT_SCHEMA,
            'label'       => $this->label,
            'captured_at' => $this->capturedAt,
            'tree'        => $this->tree,
            'targets'     => $this->targets,
            'threads'     => $this->threads,
            'git'         => [
                'head'   => $this->gitHead,
                'branch' => $this->gitBranch,
                'dirty'  => $this->gitDirty,
            ],
            'timeout_ratio' => $this->timeoutRatio(),
            'stats'         => $this->stats,
            'mutants'       => array_values(array_map(
                static fn(MutantRecord $mutant): array => $mutant->toArray(),
                $this->mutants,
            )),
        ];
    }

    /**
     * Reads back a snapshot this tool wrote.
     *
     * @param  array<string,mixed> $data
     * @throws MutateParseException
     */
    public static function fromArray(array $data): self
    {
        $schema = $data['schema'] ?? null;

        if ($schema !== MUTATE_SNAPSHOT_SCHEMA) {
            throw new MutateParseException(sprintf(
                "this snapshot was written by a different version of the tool (schema %s, expected %d).\n"
                . 'The mutant signatures are incompatible. Re-capture both snapshots with this version of the tool.',
                is_scalar($schema) ? (string) $schema : 'missing',
                MUTATE_SNAPSHOT_SCHEMA,
            ));
        }

        $stats = $data['stats'] ?? null;
        if (!is_array($stats)) {
            throw new MutateParseException('this snapshot has no "stats" block — the score is unknown.');
        }

        $rows = $data['mutants'] ?? null;
        if (!is_array($rows)) {
            throw new MutateParseException('this snapshot has no "mutants" list — there is nothing to diff.');
        }

        $mutants = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new MutateParseException('a recorded mutant is not an object.');
            }
            $record = MutantRecord::fromArray($row);
            $mutants[MutateResolve::uniqueKey($mutants, $record)] = $record;
        }

        $git = is_array($data['git'] ?? null) ? $data['git'] : [];

        return new self(
            MutateResolve::snapshotString($data, 'label'),
            MutateResolve::snapshotString($data, 'captured_at'),
            MutateResolve::snapshotString($data, 'tree'),
            MutateResolve::snapshotStrings($data, 'targets'),
            isset($data['threads']) && is_int($data['threads']) ? $data['threads'] : null,
            MutateResolve::snapshotString($git, 'head'),
            MutateResolve::snapshotString($git, 'branch'),
            (int) ($git['dirty'] ?? 0),
            MutateResolve::snapshotNumbers($stats),
            $mutants,
        );
    }

    /**
     * Reads Infection's own JSON report.
     *
     * Never returns an empty mutant map for output it could not read, and never fills a
     * missing counter with a zero. Both are the same defect the summary reader above exists
     * to end: a mutation tool that answers "nothing escaped" because the log was truncated.
     *
     * @param  string $tree the checkout the run happened in, so paths come out repo-relative
     * @return array{stats: array<string,int|float>, mutants: array<string,MutantRecord>}
     * @throws MutateParseException
     */
    public static function parseInfectionJson(string $json, string $tree): array
    {
        $decoded = json_decode($json, true);

        if (!is_array($decoded)) {
            throw new MutateParseException(sprintf(
                "mutants.json is not readable JSON (%s).\n"
                . 'A run killed while writing it leaves exactly this, and its numbers are unknown.',
                json_last_error_msg(),
            ));
        }

        $stats = $decoded['stats'] ?? null;
        if (!is_array($stats)) {
            throw new MutateParseException(
                'mutants.json has no "stats" block. Either the run never finished writing it, or this'
                . ' Infection reports a shape this tool has never seen.',
            );
        }

        $numbers = [];
        foreach (MutateResolve::mutantStats() as $name => $mustBeInt) {
            $value = $stats[$name] ?? null;

            if ($mustBeInt ? !is_int($value) : !is_int($value) && !is_float($value)) {
                throw new MutateParseException(sprintf(
                    "mutants.json is missing the \"%s\" counter, or it is not a number.\n"
                    . 'Every verdict below reads it, so the run cannot be judged without it.',
                    $name,
                ));
            }

            $numbers[$name] = $value;
        }

        $mutants = [];
        $statuses = MutateResolve::mutantStatuses();
        $expected = MutateResolve::mutantStatForList();

        foreach ($statuses as $listName => $status) {
            $list = $decoded[$listName] ?? null;

            if (!is_array($list)) {
                throw new MutateParseException(sprintf(
                    "mutants.json has no \"%s\" list.\n"
                    . 'A renamed list reads as "no mutants of that status", which turns an escape into'
                    . ' an absence — and an absence compares as new coverage, not as a regression.',
                    $listName,
                ));
            }

            foreach ($list as $entry) {
                $record = MutateResolve::mutantFromJson($entry, $status, $tree);
                $mutants[MutateResolve::uniqueKey($mutants, $record)] = $record;
            }

            MutateResolve::assertListCount($listName, count($list), $numbers, $expected[$listName]);
        }

        return ['stats' => $numbers, 'mutants' => $mutants];
    }
}

/**
 * The diff of two captured runs.
 *
 * Four buckets, because they are four different decisions, and lumping any two of them
 * together is how six rounds of hand-diffing kept having to re-derive round 3's finding:
 *
 * - newly escaped, the mutant was in the BEFORE run with some other status and escapes
 *   now. The only bucket that is a regression, and the only one that sets exit 1.
 * - newly killed, it escaped before and is killed now. This is "my test killed X", the
 *   thing a mutation round is trying to demonstrate.
 * - escaped, then vanished, it escaped before and is not in the after run at all. Says
 *   which: the line moved, the file was not in this run, or the line is no longer covered.
 *   Not a kill, because an unmutated line is not a held one.
 * - newly revealed, it is not in the before run and escapes now. Round 3's denominator
 *   effect: a test that reaches a line for the first time creates mutants there. It is not
 *   a regression, but read them, because the same shape also appears when new code lands.
 * - unreadable, one side scored it VOID, so that side has no verdict for it at all. Not a
 *   fifth flavor of the same question: it is the question going unanswered for this mutant.
 *   A void mutant can be neither "was killed" (so its escape now is not a regression) nor
 *   "now killed" (so a test cannot claim it), and dropping it out of both buckets without a word is
 *   how a baseline full of void kills manufactures a clean comparison. Trap 20.
 */
final readonly class MutantComparison
{
    /**
     * @param list<string> $blockers     the two runs cannot answer the question
     * @param list<string> $newlyEscaped `file:line:mutator  +  replacement` lines
     * @param list<string> $newlyKilled
     * @param list<string> $vanished
     * @param list<string> $revealed
     * @param list<string> $unreadable   one side scored it void, no verdict on that side
     * @param list<string> $notes
     */
    public function __construct(
        public array $blockers,
        public array $newlyEscaped,
        public array $newlyKilled,
        public array $vanished,
        public array $revealed,
        public array $unreadable,
        public array $notes,
        public bool $timeoutsInflated,
    ) {}

    /**
     * 0 nothing got worse, 1 a mutant that was held is loose, 2 the question cannot be answered.
     *
     * The order matters and is not arbitrary. A real regression outranks an inflated timeout
     * ratio, being unable to call a run BETTER is not a reason to stay quiet about it being
     * WORSE. And an incomparable pair outranks everything, because "these two snapshots do not
     * describe the same thing" makes every finding below it meaningless rather than merely
     * uncertain.
     */
    public function exitCode(): int
    {
        if ($this->blockers !== []) {
            return 2;
        }

        if ($this->newlyEscaped !== []) {
            return 1;
        }

        return $this->timeoutsInflated ? 2 : 0;
    }

    /**
     * @param array{allow_moved?: bool} $options
     */
    public static function of(MutantSnapshot $before, MutantSnapshot $after, array $options = []): self
    {
        $blockers = [];
        $notes    = [];

        if ($before->targets !== $after->targets) {
            $blockers[] = sprintf(
                "the two runs were pointed at different targets:\n    before: %s\n    after:  %s\n"
                . "  A mutant absent from one side then means \"not asked for\" and \"not generated\" at\n"
                . '  once, and those two compare in opposite directions.',
                $before->targets === [] ? '(none recorded)' : implode(' ', $before->targets),
                $after->targets === [] ? '(none recorded)' : implode(' ', $after->targets),
            );
        }

        if ($before->gitHead !== $after->gitHead) {
            $message = sprintf(
                "the two runs are on different commits:\n    before: %s\n    after:  %s\n"
                . "  Every line that moved between them keys as a different mutant, so kills and\n"
                . '  escapes both read as churn. Pass --allow-moved if the move is the point.',
                $before->gitHead === '' ? '(no git)' : substr($before->gitHead, 0, 12),
                $after->gitHead === '' ? '(no git)' : substr($after->gitHead, 0, 12),
            );

            if (($options['allow_moved'] ?? false) === true) {
                $notes[] = 'different base commits accepted with --allow-moved: ' . $message;
            } else {
                $blockers[] = $message;
            }
        }

        // Not a blocker: the timestamps are recorded, so a transposition can be pointed at
        // rather than guessed at, but two captures taken out of clock order are still a real
        // pair of runs. The reader decides.
        $beforeAt = strtotime($before->capturedAt);
        $afterAt  = strtotime($after->capturedAt);
        if ($beforeAt !== false && $afterAt !== false && $afterAt < $beforeAt) {
            $notes[] = sprintf(
                "'%s' was captured BEFORE '%s' (%s vs %s) — check the argument order: transposed,"
                . ' every regression below reads as an improvement.',
                $after->label,
                $before->label,
                $after->capturedAt,
                $before->capturedAt,
            );
        }

        if ($blockers !== []) {
            return new self($blockers, [], [], [], [], [], $notes, false);
        }

        $beforeFiles  = $before->countByFile();
        $afterFiles   = $after->countByFile();
        $beforeMoved  = $before->movedIndex($after->mutants);
        $afterMoved   = $after->movedIndex($before->mutants);
        // A move needs a key that is unambiguous on BOTH sides, so the two sets are used as
        // one. Either shape is undecidable and the asymmetric reading of it is what produced
        // an Infection run's 17 false regressions: one killed `Continue_` before, thirteen escaping
        // after, and the single before mutant answered for every one of them. Which side the
        // duplicates sit on changes nothing about what can be concluded.
        $undecidable = $before->ambiguousMovedKeys($after->mutants)
            + $after->ambiguousMovedKeys($before->mutants);

        $newlyEscaped = [];
        $newlyKilled  = [];
        $vanished     = [];
        $revealed     = [];
        $unreadable   = [];

        foreach ($after->mutants as $key => $mutant) {
            if ($mutant->status !== 'escaped') {
                continue;
            }

            $was = $before->mutants[$key] ?? null;

            // The "files present in both runs" clause is satisfied by construction, a mutant
            // matched in BEFORE is in a file BEFORE mutated, and it is written out anyway,
            // because the day this branch learns to admit an unmatched mutant is the day the
            // denominator effect starts exiting 1.
            if ($was !== null) {
                // A VOID before-side is not a "was killed". The baseline scored it a kill off a
                // PHPUnit that never started, so calling this a regression would report a test
                // that was never run as a test that passed before. Trap 20.
                if ($was->isVoid()) {
                    $unreadable[] = $mutant->describe(
                        '— escapes now; the baseline scored it VOID (no test ran), so it cannot be'
                        . ' called a regression',
                    );
                } elseif ($was->status !== 'escaped' && array_key_exists($mutant->file, $beforeFiles)) {
                    $newlyEscaped[] = $mutant->describe('(was ' . $was->status . ')');
                }
                continue;
            }

            // The same mutant one line over. Without this pairing an edit that shifts a
            // function down reports every mutant in it TWICE, vanished at the old line and
            // revealed at the new one, which buries the one finding that matters.
            $moved = array_key_exists($mutant->movedKey(), $undecidable)
                ? null
                : ($beforeMoved[$mutant->movedKey()] ?? null);

            if ($moved !== null) {
                if ($moved->isVoid()) {
                    $unreadable[] = $mutant->describe(sprintf(
                        '— escapes now; the baseline scored it VOID at line %d (no test ran)',
                        $moved->line,
                    ));
                } elseif ($moved->status !== 'escaped') {
                    $newlyEscaped[] = $mutant->describe(sprintf(
                        '(was %s, at line %d)',
                        $moved->status,
                        $moved->line,
                    ));
                }

                // An escape that only changed line is still the same escape. It is reported
                // once, from the vanished side below, and not again here.
                continue;
            }

            $revealed[] = $mutant->describe('— ' . (
                array_key_exists($mutant->movedKey(), $undecidable)
                    ? 'this same mutant sits at more than one line, so no move can be attributed'
                        . ' to it — read it, but it is not a regression'
                    : MutateResolve::revealedReason($mutant, $beforeFiles, $afterFiles)
            ));
        }

        foreach ($before->withStatus('escaped') as $key => $mutant) {
            $now = $after->mutants[$key] ?? null;

            if ($now !== null) {
                // And a VOID after-side is not a kill your test can claim. This is the direction
                // that flatters: the mutant escaped the baseline, the new run "killed" it, and the
                // kill is a PHPUnit that refused its command line. Trap 20.
                if ($now->isVoid()) {
                    $unreadable[] = $mutant->describe(
                        '— escaped before; this run scored it VOID (no test ran), so it cannot be'
                        . ' called a kill',
                    );
                } elseif ($now->status !== 'escaped') {
                    $newlyKilled[] = $mutant->describe('(now ' . $now->status . ')');
                }
                continue;
            }

            $moved = array_key_exists($mutant->movedKey(), $undecidable)
                ? null
                : ($afterMoved[$mutant->movedKey()] ?? null);

            if ($moved !== null) {
                // A moved escape that is KILLED at its new line is a kill, not a
                // disappearance. Filing it under "vanished" would hide the one thing the test
                // just achieved behind a bucket that means "I could not find this mutant".
                if ($moved->isVoid()) {
                    $unreadable[] = $mutant->describe(sprintf(
                        '— escaped before; this run scored it VOID at line %d (no test ran)',
                        $moved->line,
                    ));
                } elseif ($moved->status === 'escaped') {
                    $vanished[] = $mutant->describe(sprintf(
                        '— the line moved to %d, still escaping',
                        $moved->line,
                    ));
                } else {
                    $newlyKilled[] = $mutant->describe(sprintf(
                        '(now %s, the line moved to %d)',
                        $moved->status,
                        $moved->line,
                    ));
                }

                continue;
            }

            if (array_key_exists($mutant->movedKey(), $undecidable)) {
                $vanished[] = $mutant->describe(
                    '— this same mutant sits at more than one line, so which one it became'
                    . ' cannot be decided',
                );

                continue;
            }

            $vanished[] = $mutant->describe('— ' . (
                array_key_exists($mutant->file, $afterFiles)
                    ? 'no longer generated — the line is no longer covered, or the code changed'
                    : 'its file was not mutated in this run'
            ));
        }

        sort($newlyEscaped);
        sort($newlyKilled);
        sort($vanished);
        sort($revealed);
        sort($unreadable);

        // Said out loud even when no mutant landed in the unreadable bucket, because a run
        // full of void kills that happens to overlap the other side in none of them still has a
        // score nobody should read. The two counts are the ones the summary line subtracted.
        foreach (['before' => $before, 'after' => $after] as $side => $snapshot) {
            $void = $snapshot->voidCount();

            if ($void > 0) {
                $notes[] = sprintf(
                    "the %s run '%s' holds %d VOID kill(s) — mutants PHPUnit never ran a test for, which"
                    . ' Infection scored as kills. Its kill count is that much too high (trap 20).',
                    $side,
                    $snapshot->label,
                    $void,
                );
            }
        }

        return new self(
            [],
            $newlyEscaped,
            $newlyKilled,
            $vanished,
            $revealed,
            $unreadable,
            $notes,
            MutateResolve::timeoutsInflated($before, $after),
        );
    }
}

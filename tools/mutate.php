<?php

declare(strict_types=1);

/**
 * The mutation check, as a tool instead of a procedure.
 *
 * docs/CODING_STANDARDS.md § Testing has always required proving a new test by
 * mutation, break the production line the test claims to cover and see whether the
 * suite notices. Doing that by hand is slow and, worse, biased: a mutant you plant
 * right after writing the test is drawn from the same mental model the test was
 * written against. Infection plants every mutant the AST admits, so it does not get
 * to be selective.
 *
 *     php tools/mutate.php                      # what changed against develop
 *     php tools/mutate.php --base=HEAD~3        # ...against another ref
 *     php tools/mutate.php src/Core/Utils       # ignore git, mutate a path
 *     php tools/mutate.php src/Core/Utils/Json.php --tests=tests/Unit/Core/Utils/JsonTest.php
 *     php tools/mutate.php -j 8                 # ...or -j8 / --threads 8 / --threads=8
 *     php tools/mutate.php --show-mutations     # (anything else goes to Infection)
 *
 * And the same run, stored so a later one can be diffed against it by NAMED MUTANT:
 *
 *     php tools/mutate.php --capture=before src/Core/Utils/ByteFormatter.php
 *     # ...write the test...
 *     php tools/mutate.php --capture=after  src/Core/Utils/ByteFormatter.php
 *     php tools/mutate.php --compare before after
 *     php tools/mutate.php --capture=unpatched --allow-void src/…   # store VOID kills anyway
 *
 * Exit codes: 0 the run completed, 3 the tool could not do its job, including "there was
 * nothing to mutate" and "nothing was covered", NEITHER of which is a pass; anything else
 * is Infection's own exit code. `--compare` has its own three: 0 nothing that was held came
 * loose, 1 a mutant escapes now that was caught before, 2 the two runs cannot be compared.
 *
 * A completed run exits 0 even when mutants escaped. No minMsi is set
 *   in tools/infection.json5, because a fair share of escapes here are unkillable by construction
 *   (log text, and branches the host cannot enter), so a threshold would fail honest work
 *   and teach people to ignore it. This reports; you judge. Read the escaped list,
 *   var/local/infection/escaped.log, do not read the exit code and move on.
 *
 * Four things this wrapper exists to get right. Each was measured, not assumed;
 *   docs/TESTING.md "Mutation testing traps" states each.
 *
 * 1. This is not `--git-diff-filter`. Infection's own help calls it a file filter ("Filter
 *    files to mutate"), but in 0.35.3 it is line-scoped: only mutants sitting on an
 *    added/modified line are generated. Touch a comment at the end of a file and you
 *    get zero mutants and a triumphant 100% MSI. That wrecks the exact case the house
 *    rule is about, writing a test for code you did not change, which would mutate
 *    nothing at all and report clean. So this resolves the changed files itself and
 *    hands them to `--filter`, which really is file-scoped.
 *
 * 2. A CHANGED TEST PULLS IN ITS SUBJECT. `tests/Unit/Core/Utils/ByteFormatterTest.php`
 *    maps back to `src/Core/Utils/ByteFormatter.php` and mutates that. Without this,
 *    the ordinary "I added tests today" workflow mutates nothing.
 *
 * 3. The coverage driver arrives through the ENVIRONMENT, not `-d`. Infection's initial
 *    run needs Xdebug in coverage mode; `-d xdebug.mode=coverage` sets it for that one
 *    process, and PHPUnit re-spawns for every #[RunInSeparateProcess] test, those
 *    children get no driver and their coverage vanishes with no message. Children inherit env
 *    vars. (Also: `XDEBUG_MODE=coverage infection` in a composer script is POSIX-only,
 *    and this is a Windows box.)
 *
 * 4. The run is not believed on its exit code. Infection exits 0 for a run that generated
 *    no mutants, and for a run in which every mutant came back uncovered. Both look like
 *    success from the console. So the summary Infection writes down is read back and
 *    judged here. See `MutateResolve::summaryRefusal()` in tools/mutate-resolve.php, and the
 *    stale-log delete below, without which a CRASHED run reports the previous run's score.
 *
 * And one it no longer needs to work around: Infection force-injects failOnWarning="true"
 *   and stopOnDefect="true" into the PHPUnit config it generates. phpunit.xml.dist sets
 *   failOnWarning too, so a test that raises a warning fails the gate before it can fail a
 *   mutation run's initial run with a misleading "tests must be in a passing state" message.
 *
 * Why --capture/--compare exist at all, and why they key by mutant instead of counting.
 *   Six mutation rounds each diffed escape lists by
 *   hand, and round 3 measured why a COUNT cannot do it: with --only-covering-test-cases,
 *   code no test reaches produces no mutants, so a new test kills mutants AND reveals lines
 *   that had none. LibraryStatisticsCalculator's escapes went 144 -> 158 on a change that was
 *   entirely good. Only a keyed diff tells "my test killed X" from "my test revealed Y",
 *   which is the whole claim a mutation round is making. Snapshots live in the gitignored
 *   var/local/gate/.
 *
 * The command-line parsing, the test<->source mapping and the summary reading live in
 * tools/mutate-resolve.php so they can be unit-tested without running anything.
 */

use App\Core\Process\ProcessEnvironment;
use Infection\StreamWrapper\IncludeInterceptor;
use Infection\TestFramework\PhpUnit\CommandLine\FilterBuilder;

require_once __DIR__ . '/mutate-resolve.php';

exit(mutate_main(array_slice($argv, 1)));

/**
 * @param list<string> $argv
 */
function mutate_main(array $argv): int
{
    $root = str_replace('\\', '/', dirname(__DIR__));

    $infection = $root . '/vendor/infection/infection/bin/infection';
    if (!is_file($infection)) {
        return mutate_fail('Infection is not installed — run `composer install` in this tree.');
    }
    require_once $root . '/vendor/autoload.php';

    if (PHP_OS_FAMILY === 'Windows'
        && (!method_exists(FilterBuilder::class, 'fitWindowsCommandLine')
            || !method_exists(FilterBuilder::class, 'assertWindowsCommandLineFits'))
    ) {
        return mutate_fail('The Windows command-length patch is missing. Run `composer install` in this tree.');
    }

    $lockMethod = new ReflectionMethod(IncludeInterceptor::class, 'stream_lock');
    $interceptorPath = $lockMethod->getFileName();
    $interceptorLines = $interceptorPath === false ? false : @file($interceptorPath);
    $lockBody = $interceptorLines === false ? '' : implode('', array_slice(
        $interceptorLines,
        $lockMethod->getStartLine() - 1,
        $lockMethod->getEndLine() - $lockMethod->getStartLine() + 1,
    ));
    if (!str_contains($lockBody, 'return flock($this->fp, $operation);')) {
        return mutate_fail('The include-interceptor lock patch is missing. Run `composer install` in this tree.');
    }

    // tools/infection.json5 writes its logs here; a fresh worktree has no var/local/ at all
    // (it is gitignored), and Infection does not create a log file's parent directory.
    $logDirectory = $root . '/var/local/infection';
    if (!is_dir($logDirectory) && !mkdir($logDirectory, 0o777, true) && !is_dir($logDirectory)) {
        return mutate_fail('could not create var/local/infection.');
    }

    try {
        $invocation = MutateResolve::parseArguments($argv);
    } catch (MutateUsageException $error) {
        // Not swallowed: this is the reporting boundary for a command line the tool will
        // not act on, and the message it carries is written to be read by whoever typed it.
        return mutate_fail($error->getMessage());
    }

    $snapshotDirectory = MutateResolve::snapshotDir($root, $invocation->snapshotDir);

    // Reads two stored runs and runs nothing. Before everything below, because none of it,
    // Infection's presence, a log directory, a source to mutate, is any of its business.
    if ($invocation->compare !== []) {
        return mutate_compare_snapshots(
            $snapshotDirectory,
            $invocation->compare[0],
            $invocation->compare[1],
            $invocation->allowMoved,
        );
    }

    foreach ($invocation->extraTests as $test) {
        if (!file_exists($root . '/' . $test)) {
            return mutate_fail(sprintf(
                "--tests=%s does not exist.\n"
                . 'A test path that is not there narrows the initial run to nothing and every mutant'
                . ' then reports as uncovered.',
                $test,
            ));
        }
    }

    // Refused before the run rather than after. A capture is minutes of Infection; discovering at
    // the end that the label was already taken means either losing the run or clobbering a
    // baseline someone else is mid-comparison with. Labels ARE reused across sessions in this
    // repository, `before` and `after` most of all, so the collision is the common case.
    $snapshotPath = $invocation->captureLabel === null
        ? null
        : MutateResolve::snapshotPath($snapshotDirectory, $invocation->captureLabel);

    if ($snapshotPath !== null && !$invocation->overwrite && is_file($snapshotPath)) {
        return mutate_fail(mutate_snapshot_collision_message($snapshotPath, (string) $invocation->captureLabel));
    }

    // An explicit path wins over git entirely.
    if ($invocation->paths !== []) {
        $sources = $invocation->paths;
        $unmapped = [];
    } else {
        ['sources' => $sources, 'unmapped' => $unmapped] = mutate_changed_sources($root, $invocation->base);
    }

    if ($sources === []) {
        fwrite(STDERR, MutateResolve::noSourcesMessage($invocation->base, $unmapped));
        return 3;
    }

    // Bound the initial coverage run to the mirrored tests. Left unbounded it is the
    // whole 12k-test suite under Xdebug, to mutate three files.
    $tests = array_values(array_unique(array_merge(
        MutateResolve::mirroredTests($root, $sources),
        $invocation->extraTests,
    )));

    if ($tests === []) {
        fwrite(STDERR, "mutate: no mirrored test file found for any of:\n");
        foreach ($sources as $source) {
            fwrite(STDERR, "  - {$source}\n");
        }
        fwrite(STDERR, "mutate: every mutant would be reported uncovered. Write the test first,\n");
        fwrite(STDERR, "mutate: or name an existing one with --tests=<path>.\n");
        return 3;
    }

    fwrite(STDERR, 'mutate: ' . count($sources) . ' source file(s), ' . count($tests) . " test target(s).\n");

    // Infection runs at PHP's default 128M and OOMs inside nikic/php-parser's pretty
    //   printer partway through a couple of thousand mutants, a bare "Allowed memory
    //   size exhausted" with a parser stack trace and no hint that it is Infection's own
    //   limit. It has no --memory-limit flag of its own, so it has to come from here.
    //   Same reason CLAUDE.md tells you to give PHPStan --memory-limit=2G.
    //
    // 4G, not the 1G that was here, because the parser is no longer the only thing that
    //   runs out. `src/Web/Repositories` (5,143 mutants) completed its whole run and then died
    //   in Infection's own `JsonReporter` line 88, trying to allocate 262MB on top of the 1G it
    //   already held: the report carries `mutatedSourceCode`, the entire mutated file, per
    //   mutant, and the writer builds the whole structure before encoding it. The mutation
    //   result was correct and complete; only the file that records it was lost, which reads
    //   downstream as "this run produced no result to store". Anything that costs a finished
    //   run its report is worth 3 more gigabytes on a box that has 63.
    //
    //   An Infection run found a second way to spend it, and this one is a TEST defect rather
    //   than a big file: the report also carries every KILLED mutant's full PHPUnit
    //   output, and PHPUnit exports the whole haystack into an
    //   `assertStringContainsString()` failure message. `TaskLogStitcherTest` handed it a
    //   32 MB stitched log; the nine mutants that assertion kills wrote 33.5 MB apiece,
    //   289 MB of a 299 MB report, for a four-file 38 KB directory. Fixed in the test
    //   (assert on the bounded slice), and the tell that some other target is paying it
    //   is this wrapper's own "raised memory_limit to N MB to read an M MB JSON report".
    $command = [PHP_BINARY, '-d', 'memory_limit=4G', $infection];
    $command[] = '--configuration=' . $root . '/tools/infection.json5';
    $command[] = '--filter=' . implode(',', $sources);

    // One option, never two: Infection keeps the last --test-framework-options it is
    // given, so appending the user's alongside ours used to drop the mirrored test list
    // and run the whole suite under Xdebug.
    $command[] = '--test-framework-options=' . MutateResolve::testFrameworkOptions(
        $tests,
        $invocation->testFrameworkOptions,
    );

    // Runs only the test CASES covering the mutated line, not every case in every
    // covering file. Measured on src/Core/Utils: 27m12s -> 6m04s.
    $command[] = '--only-covering-test-cases';

    // Not `--threads=max`. In 0.35.3 that resolves to one thread here (the summary
    //   line says "Threads: 1") even though the core counter reports 32, while an
    //   explicit number is honored. It is the difference between 1m19s and 5s on the
    //   same 26 mutants, and nothing warns you, so resolve the number ourselves.
    $threads = $invocation->threads ?? MutateResolve::threadCount();
    $command[] = '--threads=' . $threads;

    $command[] = '--no-interaction';
    $command = array_merge($command, $invocation->passthrough);

    // Delete the previous summary before the run. Infection writes it at the end, so a
    //   crashed or killed run leaves the last one in place, and reading that back is how
    //   a run that never happened reports the score of one that did.
    $summaryPath = $logDirectory . '/summary.log';
    $mutantsPath = $logDirectory . '/mutants.json';
    foreach ([$summaryPath, $mutantsPath] as $stale) {
        if (is_file($stale) && !unlink($stale)) {
            return mutate_fail('could not delete the previous ' . $stale . '.');
        }
    }

    // The env var, not -d. See note 3 at the top of this file.
    $env = ProcessEnvironment::forChild(['XDEBUG_MODE' => 'coverage']);
    if ($env->isFailure()) {
        return mutate_fail($env->getMessage());
    }

    // Infection's coverage and mutated copies go to a folder of this tree under the system temp,
    //   because tools/infection.json5 names no tmpDir and Infection then uses the temp it is given.
    //   Nothing reads them after the run, and the folder goes when the run ends.
    $infectionTemp = MutateResolve::infectionTempDir(sys_get_temp_dir(), $root);
    if (!is_dir($infectionTemp) && !mkdir($infectionTemp, 0o777, true) && !is_dir($infectionTemp)) {
        return mutate_fail('could not create ' . $infectionTemp . '.');
    }
    $childEnv = [...$env->getValue(), 'TMP' => $infectionTemp, 'TEMP' => $infectionTemp, 'TMPDIR' => $infectionTemp];

    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $root, $childEnv);

    if (!is_resource($process)) {
        return mutate_fail('could not start Infection.');
    }

    $exitCode = proc_close($process);
    mutate_remove_tree($infectionTemp);

    // The JSON report is read once, here, and used twice, by the summary below (which needs
    //   the void count, a number `summary.log` does not carry) and by the capture after it.
    //   Reading it twice would parse a 140MB file twice; not reading it on a plain run would
    //   leave the void kills invisible to everyone who is not capturing, which is most runs.
    $report = mutate_read_report($mutantsPath, $root);

    if (is_string($report)) {
        return mutate_fail($report);
    }

    $reported = mutate_report($summaryPath, $sources, $exitCode, $report);

    if ($report !== null) {
        mutate_write_escaped_listing($logDirectory . '/escaped-named.log', $report['mutants']);
    }

    if ($snapshotPath === null) {
        return $reported;
    }

    if ($reported !== 0) {
        fwrite(STDERR, "mutate: NO snapshot was written — this run did not produce a result to store.\n");

        return $reported;
    }

    if ($report === null) {
        return mutate_fail(sprintf(
            "Infection wrote no %s, so there is nothing to store.\n"
            . 'Check that tools/infection.json5 still names `"json"` under `logs` — without it a capture'
            . ' has only counts, and counts cannot be diffed by mutant.',
            $mutantsPath,
        ));
    }

    return mutate_capture($root, $snapshotPath, $invocation, $sources, $threads, $report);
}

/**
 * Reads Infection's JSON report, or null when it wrote none, or a failure message string.
 *
 * The memory limit is raised before the read, because the read is what dies. See
 * MutantSnapshot::jsonMemoryLimit(): the report holds the whole mutated file per mutant, so a
 * 2,263-line source produced 260 MB of JSON and the default 128M limit turned a completed run
 * into an allocation fatal with no snapshot and no diagnosis.
 *
 * @return array{stats: array<string,int|float>, mutants: array<string,MutantRecord>}|string|null
 */
function mutate_read_report(string $mutantsPath, string $root): array|string|null
{
    if (!is_file($mutantsPath)) {
        return null;
    }

    $reportBytes = filesize($mutantsPath);
    $reportBytes = $reportBytes === false ? 0 : $reportBytes;

    $raisedLimit = MutantSnapshot::jsonMemoryLimit($reportBytes, (string) ini_get('memory_limit'));

    if ($raisedLimit !== null) {
        ini_set('memory_limit', (string) $raisedLimit);

        if (MutantSnapshot::jsonRaiseIsWorthReporting($reportBytes)) {
            fwrite(STDERR, sprintf(
                "mutate: raised memory_limit to %dMB to read a %dMB JSON report.\n",
                intdiv($raisedLimit, 1048576),
                intdiv($reportBytes, 1048576),
            ));
        }
    }

    try {
        return MutantSnapshot::parseInfectionJson((string) file_get_contents($mutantsPath), $root);
    } catch (MutateParseException $error) {
        // Refuses to go on with a report it could not parse. A half-read result is a wrong
        // answer that looks like a right one.
        return sprintf(
            "Infection's JSON report could not be read, so this run has no readable result.\n%s\nRaw output kept at: %s",
            $error->getMessage(),
            $mutantsPath,
        );
    }
}

/**
 * Writes the run's escaped mutants, named unambiguously, beside Infection's own `escaped.log`.
 *
 * @param array<string,MutantRecord> $mutants
 */
function mutate_write_escaped_listing(string $path, array $mutants): void
{
    $listing = MutateResolve::escapedListing($mutants);

    file_put_contents($path, $listing === [] ? "" : implode("\n", $listing) . "\n");
}

/**
 * Stores a completed run under `var/local/gate/mutate-<label>.json`.
 *
 * Only reached after `mutate_report()` returned 0, because that function
 * is what refuses a run that generated nothing, covered nothing, or wrote a summary that could
 * not be read. A snapshot of one of those is worse than no snapshot, it is a baseline that
 * makes the NEXT run look like an improvement over a run that never happened.
 *
 * @param list<string>                                                              $sources
 * @param array{stats: array<string,int|float>, mutants: array<string,MutantRecord>} $report
 */
function mutate_capture(
    string $root,
    string $snapshotPath,
    MutateInvocation $invocation,
    array $sources,
    int $threads,
    array $report,
): int {
    ['stats' => $stats, 'mutants' => $mutants] = $report;

    $void = 0;
    foreach ($mutants as $mutant) {
        if ($mutant->isVoid()) {
            ++$void;
        }
    }

    if (!$invocation->allowVoid) {
        $refusal = MutateResolve::voidRefusal(
            $void,
            count($mutants),
            (string) $invocation->captureLabel,
            $sources,
        );

        if ($refusal !== null) {
            fwrite(STDERR, $refusal);

            return 3;
        }
    }

    $snapshot = new MutantSnapshot(
        (string) $invocation->captureLabel,
        date('c'),
        $root,
        $sources,
        $threads,
        mutate_git($root, ['rev-parse', 'HEAD'])[0] ?? '',
        mutate_git($root, ['rev-parse', '--abbrev-ref', 'HEAD'])[0] ?? '',
        count(mutate_git($root, ['status', '--porcelain'])),
        $stats,
        $mutants,
    );

    $directory = dirname($snapshotPath);
    if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
        return mutate_fail('could not create ' . $directory . '.');
    }

    if (!mutate_write_json($snapshotPath, $snapshot->toArray())) {
        return mutate_fail('could not write ' . $snapshotPath . '.');
    }

    fwrite(STDERR, sprintf(
        "mutate: snapshot '%s' -> %s (%d mutants, %d escaped%s).\n",
        $snapshot->label,
        $snapshotPath,
        count($snapshot->mutants),
        count($snapshot->withStatus('escaped')),
        $void > 0 ? sprintf(', %d VOID kills stored with --allow-void', $void) : '',
    ));

    return 0;
}

/**
 * Diffs two stored runs by named mutant.
 */
function mutate_compare_snapshots(string $directory, string $beforeRef, string $afterRef, bool $allowMoved): int
{
    $snapshots = [];

    foreach (['before' => $beforeRef, 'after' => $afterRef] as $side => $reference) {
        $path = MutateResolve::snapshotPath($directory, $reference);

        if (!is_file($path)) {
            return mutate_fail(sprintf(
                "no snapshot at %s.\nCapture it first: `php tools/mutate.php --capture=%s <targets…>`.",
                $path,
                $reference,
            ));
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (!is_array($decoded)) {
            return mutate_fail('could not read snapshot ' . $path . ' — it is not readable JSON.');
        }

        try {
            $snapshots[$side] = MutantSnapshot::fromArray($decoded);
        } catch (MutateParseException $error) {
            return mutate_fail(sprintf("snapshot %s could not be read.\n%s", $path, $error->getMessage()));
        }
    }

    $result = MutantComparison::of($snapshots['before'], $snapshots['after'], ['allow_moved' => $allowMoved]);

    foreach (MutateResolve::comparisonLines($snapshots['before'], $snapshots['after'], $result) as $line) {
        echo $line . "\n";
    }

    return $result->exitCode();
}

/**
 * The refusal for a label that already names a snapshot.
 */
function mutate_snapshot_collision_message(string $path, string $label): string
{
    $existing = json_decode((string) file_get_contents($path), true);
    $git      = is_array($existing) && is_array($existing['git'] ?? null) ? $existing['git'] : [];

    return sprintf(
        "a snapshot named '%s' is already there:\n"
        . "  %s\n"
        . "  captured %s at %s\n"
        . "Overwriting it silently is how the baseline you are mid-comparison with disappears —\n"
        . "'before' and 'after' get reused every session. Pick another label, or pass --overwrite.",
        $label,
        $path,
        is_array($existing) && is_string($existing['captured_at'] ?? null) ? $existing['captured_at'] : '(unknown)',
        is_string($git['head'] ?? null) && $git['head'] !== '' ? substr($git['head'], 0, 12) : '(no git)',
    );
}

/**
 * Writes a snapshot, LF-terminated, via a temporary file in the same directory.
 *
 * @param array<string,mixed> $snapshot
 */
function mutate_write_json(string $path, array $snapshot): bool
{
    $json = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if ($json === false) {
        // Said out loud, because it is not a disk problem and "could not write" sends you to
        // look for one. `json_encode()` refuses the whole document for a single malformed UTF-8
        // string, so one mutant's text can cost a four-minute run its entire snapshot, which is
        // exactly what a byte-wise truncation of a multi-byte character did on the first run.
        fwrite(STDERR, sprintf(
            "mutate: the snapshot could not be encoded as JSON — %s.\n"
            . "mutate: this is the content, not the disk; one malformed string refuses the whole file.\n",
            json_last_error_msg(),
        ));

        return false;
    }

    $temporary = $path . '.' . getmypid() . '.tmp';

    if (file_put_contents($temporary, $json . "\n") === false) {
        return false;
    }

    return rename($temporary, $path);
}

/**
 * Reads back what Infection wrote down and judges it.
 *
 * @param list<string>                                                            $sources
 * @param array{stats: array<string,int|float>, mutants: array<string,MutantRecord>}|null $report
 */
function mutate_report(string $summaryPath, array $sources, int $exitCode, ?array $report = null): int
{
    $text = is_file($summaryPath) ? (string) file_get_contents($summaryPath) : '';

    try {
        $summary = MutateResolve::parseSummary($text);
    } catch (MutateParseException $error) {
        // A non-zero exit already explains itself, Infection said why on the console, and
        // an unwritten summary is the consequence, not the finding. A zero exit with an
        // unreadable summary is the dangerous one: it looks like a clean run.
        if ($exitCode !== 0) {
            return $exitCode;
        }

        return mutate_fail(sprintf(
            "Infection exited 0 but its summary could not be read.\n%s",
            $error->getMessage(),
        ));
    }

    // null, not 0, when there is no JSON report: 0 would print "0 kills are VOID" over a
    //   run in which nothing counted them, which is the one claim this line exists to prevent.
    $void = null;

    if ($report !== null) {
        $void = 0;
        foreach ($report['mutants'] as $mutant) {
            if ($mutant->isVoid()) {
                ++$void;
            }
        }
    }

    fwrite(STDERR, "\n");
    foreach (MutateResolve::summaryLines($summary, $void) as $line) {
        fwrite(STDERR, $line . "\n");
    }

    $refusal = MutateResolve::summaryRefusal($summary, $sources);

    if ($refusal !== null) {
        fwrite(STDERR, $refusal);
        return 3;
    }

    return $exitCode;
}

/**
 * Prints a refusal and returns the tool's own failure code.
 */
/** Deletes a folder and what is in it, best effort, because a leftover costs only disk. */
function mutate_remove_tree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        /** @var SplFileInfo $entry */
        $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }
    @rmdir($directory);
}

function mutate_fail(string $message): int
{
    fwrite(STDERR, 'mutate: ' . $message . "\n");

    return 3;
}

/**
 * Source files to mutate: every changed src/*.php, plus the subject of every changed
 * test. Includes working-tree edits and untracked files, not just committed ones.
 *
 * @return array{sources: list<string>, unmapped: list<string>} repo-relative, forward slashes
 */
function mutate_changed_sources(string $root, string $base): array
{
    // The merge base, not the branch tip. `git diff develop` is symmetric: once the trunk
    //   moves ahead, which it does constantly here, other sessions merge into it, every
    //   file they changed reads as changed by you. One run picked up 20 files and 2111
    //   mutants when this branch had touched two. The common ancestor asks the question
    //   actually meant: what did this branch change?
    $mergeBase = mutate_git($root, ['merge-base', $base, 'HEAD']);
    $against = $mergeBase[0] ?? $base;

    $changed = array_merge(
        mutate_git($root, MutateResolve::changedFilesCommand($against)),
        mutate_git($root, array_merge(['ls-files', '--others', '--exclude-standard', '--'], MutateResolve::sourceRoots())),
    );

    return MutateResolve::partitionChanged($root, $changed);
}

/**
 * @param list<string> $args
 * @return list<string>
 */
function mutate_git(string $root, array $args): array
{
    $command = array_merge(['git', '-C', $root], $args);

    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
    );

    if (!is_resource($process)) {
        return [];
    }

    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    $lines = preg_split('/\R/', trim($out)) ?: [];

    return array_values(array_filter(
        array_map(static fn(string $line): string => str_replace('\\', '/', trim($line)), $lines),
        static fn(string $line): bool => $line !== '',
    ));
}

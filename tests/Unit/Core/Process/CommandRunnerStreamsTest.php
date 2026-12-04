<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\ClockHeldUntilFile;
use Tests\Support\Process\OutlivingPhpChild;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * The two halves of {@see CommandRunner} that a "run a command and read its output" test
 * cannot reach: the non-blocking poll loop behind `runWithTimeout()`, and the
 * child-process locale that only exists off Windows.
 *
 * The poll loop
 *
 * {@see CommandRunner::run()} reads both pipes to EOF with two blocking calls, so its
 * tests exercise no loop at all. `runWithTimeout()` is a different program: on POSIX it
 * sets both pipes non-blocking, polls them, accumulates chunks, watches the clock,
 * terminates on expiry, drains what is left, and reconciles two sources of exit code.
 * (Windows cannot do the first of those, and takes the second shape described below.)
 * Every existing
 * test hands it a child that writes one short line and exits, which passes through that
 * machinery in a single iteration, so nothing in it was ever held. Measured: the stdout
 * and stderr pipe indexes could be swapped, `$stdout .= $chunk` could become `$stdout =
 * $chunk`, the trailing drain could be deleted and the exit-code ternary inverted, all
 * with the suite green.
 *
 * The instrument is a child that writes to both streams, in several chunks,
 * spread over time, which is what makes an accumulating loop distinguishable from a
 * single read. The children below flush and sleep deliberately for that reason.
 *
 *  Which loop runs depends on the host, and this file says which.
 *
 * On Windows `stream_set_blocking()` fails on a `proc_open()` pipe (measured, PHP 8.5.7,
 * 2026-09-02: it returns `false` and `stream_get_meta_data()['blocked']` stays `true`), so a
 * read inside the loop parks until the child exits. That platform fact has not changed and
 * `testWhetherAPipeCanBeMadeNonBlockingIsAPlatformFactAndIsPinnedBothWays()` still pins it
 * in both directions. What changed is its consequence. `runWithTimeout()` no longer gives a
 * Windows child pipes at all: it redirects both streams to files, so the loop polls
 * `proc_get_status()` and the clock and nothing in it can block. The deadline therefore
 * works on both platforms and none of the tests below skip.
 *
 * So the assertions here hold on both hosts, and each host proves its own arm:
 *
 *  - POSIX runs the pipe loop. Accumulation, the pipe indexes and the trailing drain.
 *  - Windows runs the file-backed one. The two redirect files, the deadline, the kill,
 *    and the removal of the files afterwards.
 *
 * Neither arm's mutants are killable from the other platform, as runs on a Windows host and
 * on a Debian 13 lab clone measured.
 *
 * The locale
 *
 * `resolveEnvironment()` returns its argument untouched on Windows, so the UTF-8 defaults
 * it exists for run only on the Linux deployment. That is a branch this project's
 * development box cannot enter, and it is the one that matters. A child inheriting a
 * `C`/`POSIX` locale mangles every non-ASCII media filename handed to it. The rule now
 * lives in {@see CommandRunner::localeEnvironment()} with the platform as an argument, so
 * both answers are pinned here rather than one being frozen to this host.
 */
#[Group('slow')]
final class CommandRunnerStreamsTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use CreatesTemporaryDirectories;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    private CommandRunner $exec;

    /**
     * The temp root the Windows arm's redirect files land in. This test owns it, so it can
     * assert what is left in it, which is how "the files are removed afterwards" is held.
     */
    private string $tempRoot;

    private string $processTempDir;

    /** The child a deadline test runs, which tearDown() ends if its deadline did not. */
    private ?OutlivingPhpChild $child = null;

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->tempRoot = $this->createTemporaryDirectory('command-runner-streams') . '/command-runner-streams';
        $tempPaths = TempPathProviderFactory::under($this->tempRoot, 'streams');
        $this->processTempDir = $this->tempRoot . '/scratch-streams';
        $this->exec = new CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), $this->logger, ToolAvailabilityFactory::configured(), $tempPaths, new \Tests\Support\Process\NoCommandDeadline());
    }

    /**
     * Ends a child its deadline left running and waits for its redirect files, so the temp
     * folder is removed even when an assertion failed.
     */
    protected function tearDown(): void
    {
        if ($this->child !== null) {
            $this->child->end($this->tempRoot);

            return;
        }
        if (is_dir($this->tempRoot)) {
            @file_put_contents($this->tempRoot . '/stop', 'stop');
        }
        OutlivingPhpChild::awaitRelease($this->tempRoot);
    }

    /**
     * A runner like {@see $exec} whose clock holds still until `$file` exists.
     *
     * A limit then counts from the moment the child says it is ready. A PHP child measured
     * past 1 s to its first line beside four parallel suites, which a one-second deadline
     * counted from the spawn cut before the child did anything.
     */
    private function runnerHeldUntil(string $file): CommandRunner
    {
        return new CommandRunner(
            new ClockHeldUntilFile($file),
            $this->logger,
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under($this->tempRoot, 'streams'),
            new \Tests\Support\Process\NoCommandDeadline(),
        );
    }

    /** Where a child says it has started, in a temp root that exists. */
    private function startedMarker(): string
    {
        if (!is_dir($this->tempRoot)) {
            mkdir($this->tempRoot, 0777, true);
        }

        return $this->tempRoot . '/the-child-started';
    }

    /** PHP that writes the current `hrtime()` reading, in seconds, to `$file`. */
    private static function stamp(string $file): string
    {
        return 'file_put_contents(' . var_export($file, true) . ', (string) (hrtime(true) / 1e9));';
    }

    private function deleteTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);

            return;
        }

        foreach ((array) scandir($path) as $item) {
            if ($item === '.' || $item === '..' || !is_string($item)) {
                continue;
            }
            $this->deleteTree($path . '/' . $item);
        }
        @rmdir($path);
    }

    /**
     * What the redirect files left behind, as filenames. Empty on POSIX because that arm
     * never creates any, and empty on Windows because that arm removes the two it made.
     * which is the assertion, in both directions.
     *
     * @return list<string>
     */
    private function leftoverTempFiles(): array
    {
        if (!is_dir($this->processTempDir)) {
            return [];
        }

        return array_values(array_filter(
            (array) scandir($this->processTempDir),
            static fn(mixed $item): bool => is_string($item) && $item !== '.' && $item !== '..',
        ));
    }

    /** A PHP child running the given one-liner. */
    private function php(string $code): CommandLine
    {
        return CommandLine::fromPrefix(PhpCliCommand::prefix())->with('-r', $code);
    }

    //  localeEnvironment(): the rule, on both platforms

    /**
     * @param array<string, string>|null $environment
     * @return \Closure(): (array<string, string>|null)
     */
    private function inherit(?array $environment): \Closure
    {
        return static fn(): ?array => $environment;
    }

    /**
     * On Windows the caller's environment is handed straight back. Including `null`,
     * which means "inherit", and which `proc_open()` understands natively. Nothing is
     * read and nothing is added: `C.UTF-8` is not a locale name Windows has, and setting
     * `LC_ALL` there would be inventing a value for a variable the platform ignores.
     */
    public function testOnWindowsTheEnvironmentIsPassedThroughUntouched(): void
    {
        self::assertNull(CommandRunner::localeEnvironment(null, $this->inherit(['LANG' => 'x']), true));
        self::assertSame(
            ['PATH' => '/usr/bin'],
            CommandRunner::localeEnvironment(['PATH' => '/usr/bin'], $this->inherit(null), true),
        );
    }

    /** …and the inherit probe is never even asked, on the platform that cannot use it. */
    public function testOnWindowsTheProcessEnvironmentIsNeverRead(): void
    {
        $asked = false;
        CommandRunner::localeEnvironment(null, static function () use (&$asked): array {
            $asked = true;

            return [];
        }, true);

        self::assertFalse($asked, 'reading the whole environment per command is not free');
    }

    /**
     *  Off Windows, a child with no explicit environment inherits this process's. And
     * gains both UTF-8 locale variables. This is the branch that keeps mkvmerge and
     * ffmpeg from mangling a filename with an accent in it, and no test on this host can
     * reach it through `run()`.
     */
    public function testOffWindowsAnInheritedEnvironmentGainsBothUtf8Locales(): void
    {
        $resolved = CommandRunner::localeEnvironment(null, $this->inherit(['PATH' => '/usr/bin']), false);

        self::assertSame(
            ['PATH' => '/usr/bin', 'LC_ALL' => 'C.UTF-8', 'LANG' => 'C.UTF-8'],
            $resolved,
            'the inherited environment is kept and both locales added',
        );
    }

    /** An explicit environment is used as given, and gains the same two defaults. */
    public function testOffWindowsAnExplicitEnvironmentAlsoGainsTheLocales(): void
    {
        $resolved = CommandRunner::localeEnvironment(['FFREPORT' => 'file=x'], $this->inherit(null), false);

        self::assertSame(
            ['FFREPORT' => 'file=x', 'LC_ALL' => 'C.UTF-8', 'LANG' => 'C.UTF-8'],
            $resolved,
        );
    }

    /** An explicit environment never inherits, so the probe is not run for one. */
    public function testAnExplicitEnvironmentDoesNotReadTheProcessEnvironment(): void
    {
        $asked = false;
        CommandRunner::localeEnvironment(['A' => 'b'], static function () use (&$asked): array {
            $asked = true;

            return ['SECRET' => 'leak'];
        }, false);

        self::assertFalse($asked, "an explicit environment is the whole environment; nothing may leak into it");
    }

    /**
     * A caller that set its own locale keeps it. This supplies a default, it does not
     * impose one, and a task that deliberately runs a tool under `C` must be able to.
     */
    public function testACallerSuppliedLocaleIsNotOverwritten(): void
    {
        $resolved = CommandRunner::localeEnvironment(
            ['LC_ALL' => 'en_US.UTF-8', 'LANG' => 'en_US.UTF-8'],
            $this->inherit(null),
            false,
        );

        self::assertSame(['LC_ALL' => 'en_US.UTF-8', 'LANG' => 'en_US.UTF-8'], $resolved);
    }

    /**
     *  `empty()` rather than `isset()`, and the difference is a real deployment: a
     * systemd unit with a bare `Environment=LC_ALL` hands the process an LC_ALL that is
     * *set* and empty. That is not a locale, and treating it as one reproduces the exact
     * mangling this code exists to prevent. With the variable present, so nothing looks
     * wrong.
     *
     * @param array<string, string> $supplied
     */
    #[DataProvider('emptyLocaleProvider')]
    public function testAnEmptyLocaleIsReplacedRatherThanRespected(string $_case, array $supplied): void
    {
        $resolved = CommandRunner::localeEnvironment($supplied, $this->inherit(null), false);

        self::assertSame('C.UTF-8', $resolved['LC_ALL'] ?? null);
        self::assertSame('C.UTF-8', $resolved['LANG'] ?? null);
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function emptyLocaleProvider(): iterable
    {
        yield 'both empty'  => ['both', ['LC_ALL' => '', 'LANG' => '']];
        yield 'LC_ALL only' => ['lc_all', ['LC_ALL' => '', 'LANG' => 'C.UTF-8']];
        yield 'LANG only'   => ['lang', ['LC_ALL' => 'C.UTF-8', 'LANG' => '']];
        yield 'both "0"'    => ['zero', ['LC_ALL' => '0', 'LANG' => '0']];
    }

    /**
     * Each variable is defaulted independently: a caller that set one and not the other
     * keeps the one it set and gains the one it did not.
     */
    public function testTheTwoLocaleVariablesAreDefaultedIndependently(): void
    {
        $resolved = CommandRunner::localeEnvironment(['LANG' => 'de_DE.UTF-8'], $this->inherit(null), false);

        self::assertSame('C.UTF-8', $resolved['LC_ALL'] ?? null, 'the unset one is filled');
        self::assertSame('de_DE.UTF-8', $resolved['LANG'] ?? null, 'and the set one is left alone');
    }

    /**
     * An environment that could not be read at all is `null`. "inherit whatever
     * `proc_open()` gives you". Rather than an empty array, which would launch the child
     * with no `PATH` and no `HOME`. This process can never produce that state
     * (`getenv()` has no failure return), which is exactly why it is asserted here.
     */
    public function testAnUnreadableEnvironmentInheritsRatherThanEmptyingTheChildsEnvironment(): void
    {
        self::assertNull(CommandRunner::localeEnvironment(null, $this->inherit(null), false));
    }

    //  runWithTimeout(): the poll loop

    /**
     *  Output from both streams, in several chunks, spread over more than one poll
     * iteration. And all of it arrives, in the right buckets, concatenated rather than
     * replaced.
     *
     * The child writes 6 chunks over roughly 0.6 s against a 100 ms poll interval, so the
     * loop necessarily runs several times and each pass appends. A loop that assigned
     * instead of appending would return only the last chunk of each stream; one that read
     * the wrong pipe index would return one stream twice.
     */
    public function testOutputFromBothStreamsAcrossManyPollsIsAccumulatedWhole(): void
    {
        $result = $this->exec->runWithTimeout($this->php(
            'for ($i = 1; $i <= 3; $i++) {'
            . ' fwrite(STDOUT, "out$i "); fwrite(STDERR, "err$i "); '
            . ' @fflush(STDOUT); @fflush(STDERR); usleep(200000); }',
        ), 30);

        self::assertTrue($result->isSuccess(), 'the child exits 0');
        $output = $this->exec->output();

        foreach (['out1', 'out2', 'out3', 'err1', 'err2', 'err3'] as $fragment) {
            self::assertStringContainsString(
                $fragment,
                $output,
                'every chunk of both streams must survive the poll loop',
            );
        }
    }

    /**
     * stdout comes before stderr in the combined output. The two accumulators are
     * concatenated in that order, and a task reading `output()` for a tool's answer wants
     * the answer before the warnings.
     */
    public function testStdoutPrecedesStderrInTheCombinedOutput(): void
    {
        $result = $this->exec->runWithTimeout($this->php(
            'fwrite(STDERR, "ERRSIDE"); @fflush(STDERR); usleep(150000); fwrite(STDOUT, "OUTSIDE");',
        ), 30);
        self::assertTrue($result->isSuccess());

        $output = $this->exec->output();
        self::assertStringContainsString('OUTSIDE', $output);
        self::assertStringContainsString('ERRSIDE', $output);
        self::assertLessThan(
            strpos($output, 'ERRSIDE'),
            strpos($output, 'OUTSIDE'),
            'stdout is the answer and stderr the commentary, even when stderr arrived first',
        );
    }

    /**
     *  Output written immediately before exit is drained after the loop has ended.
     *
     * The loop leaves as soon as `proc_get_status()` reports the child gone, which can
     * happen with bytes still sitting in the pipe. A child that writes and exits in the
     * same breath is the normal case for a fast tool. Without the trailing drain, the
     * answer is silently empty; with a drain that reads the wrong pipe, half of it is.
     */
    public function testOutputWrittenJustBeforeExitIsStillDrained(): void
    {
        $result = $this->exec->runWithTimeout($this->php(
            'fwrite(STDOUT, "FINAL-OUT"); fwrite(STDERR, "FINAL-ERR"); exit(0);',
        ), 30);

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('FINAL-OUT', $this->exec->output());
        self::assertStringContainsString('FINAL-ERR', $this->exec->output());
    }

    /**
     * The exit code comes from `proc_get_status()` while the child is still reapable, not
     * from `proc_close()` afterwards. Once the process has been waited on, `proc_close()`
     * can no longer report its status. So a ternary that preferred the closed code would
     * turn every non-zero exit into a success on some platforms.
     */
    public function testANonZeroExitIsReportedFromTheStatusCapturedBeforeClosing(): void
    {
        $result = $this->exec->runWithTimeout($this->php('fwrite(STDOUT, "x"); exit(3);'), 30);

        self::assertTrue($result->isCommandFailure());
        self::assertSame(3, $this->exec->returnCode());
        self::assertStringContainsString('3', (string) $result->getMessage());
    }

    /** Exit code 0 is a success, and 0 is not "no code captured". */
    public function testAZeroExitIsASuccessAndNotMistakenForAnAbsentCode(): void
    {
        $result = $this->exec->runWithTimeout($this->php('exit(0);'), 30);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $this->exec->returnCode());
    }

    //  The deadline, and the two shapes it takes

    /**
     *  The canary. On Windows `stream_set_blocking($pipe, false)` fails on a
     * `proc_open()` pipe: it returns false and the stream stays blocked, so a read inside
     * a supervision loop parks until the child exits and the clock is examined only after
     * the wait it was supposed to bound. Measured on 2026-09-02, before the fix: a
     * 30-second child given a 1-second deadline returned success, after 30.08 s.
     *
     * The premise is unchanged and still asserted; only its consequence moved.
     * {@see CommandRunner::runWithTimeout()} now redirects a Windows child's streams to
     * files instead, so there is no read in the loop to park on and the deadline holds
     * (measured after the fix, same box: 1.26 s). This is the assertion that says *why*
     * that second arm exists. If a future PHP makes a Windows pipe non-blocking, this
     * fails, and whoever sees it can weigh collapsing the two arms back into one.
     * Asserting it in the other direction on POSIX keeps it from becoming a Windows-only
     * file.
     */
    public function testWhetherAPipeCanBeMadeNonBlockingIsAPlatformFactAndIsPinnedBothWays(): void
    {
        $process = proc_open(
            [PHP_BINARY, '-r', 'usleep(1000);'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process);
        fclose($pipes[0]);

        $accepted = stream_set_blocking($pipes[1], false);
        $stillBlocked = stream_get_meta_data($pipes[1])['blocked'];

        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        if (DIRECTORY_SEPARATOR === '\\') {
            self::assertFalse($accepted, 'Windows cannot make a proc_open() pipe non-blocking…');
            self::assertTrue($stillBlocked, '…and the stream stays blocking, so no deadline can fire.');

            return;
        }

        self::assertTrue($accepted, 'POSIX must accept it — the deadline is built on it');
        self::assertFalse($stillBlocked);
    }

    /**
     *  A child that outlives its deadline is terminated, reported as a timeout, and
     * given the sentinel exit code. And the timeout message wins over the non-zero
     * return code, because "it was killed" and "it failed with -1" are different findings
     * and only the first is true.
     *
     * Runs on both platforms. It used to skip on Windows, where the answer was a *wrong*
     * one rather than a weaker one: `Result::success()` after the child's full 30 seconds.
     *
     * The child proves the kill on its own clock by never marking itself late. The wall time
     * also holds the child's exit and the release of its files, up to 4 s more on Windows by
     * design, so it only has to end well before the child's own life would have.
     */
    public function testAChildThatOutlivesItsDeadlineIsKilledAndReportedAsATimeout(): void
    {
        $this->child = new OutlivingPhpChild($this->createTemporaryDirectory('outliving-child'));
        $runner = $this->runnerHeldUntil($this->child->startedFile());
        $result = $runner->runWithTimeout($this->php($this->child->code()), 1);
        $elapsed = hrtime(true) / 1e9 - $this->child->startedAt();

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('timed out after 1s', (string) $result->getMessage());
        self::assertSame(-1, $runner->returnCode(), 'the timeout sentinel, not a real exit code');
        self::assertStringNotContainsString('finished', $runner->output());
        self::assertFalse($this->child->outlivedItsDeadline(), 'the deadline must end the child');
        self::assertLessThan(OutlivingPhpChild::LIFE_SECONDS - 5.0, $elapsed, 'the deadline must end the wait');
    }

    /**
     * Whatever the child managed to say before it was killed is still reported. From
     * both streams.
     *
     * The timeout path builds its output in its own statement, separate from the normal
     * path's, so "stdout survives a kill" does not imply "stderr does". A tool that is
     * about to hang usually says why on stderr first. That sentence is the whole
     * diagnostic value of a timed-out run, and dropping the stderr half leaves a failure
     * that reports only silence. Measured on Linux: asserting stdout alone leaves the
     * `ConcatOperandRemoval` that deletes `$stderr` from that line escaping.
     */
    public function testOutputProducedBeforeATimeoutIsStillReturned(): void
    {
        $started = $this->startedMarker();
        $runner = $this->runnerHeldUntil($started);
        $result = $runner->runWithTimeout($this->php(
            'fwrite(STDOUT, "BEFORE-KILL"); fwrite(STDERR, "DYING-WORDS");'
            . ' @fflush(STDOUT); @fflush(STDERR); ' . self::stamp($started) . ' sleep(30);',
        ), 1);

        self::assertTrue($result->isCommandFailure());
        $output = $runner->output();
        self::assertStringContainsString('BEFORE-KILL', $output);
        self::assertStringContainsString('DYING-WORDS', $output);
        self::assertLessThan(
            strpos($output, 'DYING-WORDS'),
            strpos($output, 'BEFORE-KILL'),
            'the killed run orders the two streams the way every other path does',
        );
    }

    /**
     *  The deadline kills the child; it does not merely stop waiting for it.
     *
     * Returning a timeout while the child runs on is the failure mode that looks fixed:
     * the caller is freed, the message is right, and a mediainfo left chewing on a dead
     * SMB mount still holds the handle and the memory.
     *
     * So this asks the child, not the clock: it writes a marker file three seconds in,
     * and the marker must never appear. Removing `proc_terminate()` from either arm leaves
     * every other assertion in this file green and fails only this one.
     */
    public function testTheDeadlineKillsTheChildRatherThanMerelyStoppingTheWait(): void
    {
        if (!is_dir($this->tempRoot)) {
            mkdir($this->tempRoot, 0777, true);
        }
        $marker = $this->tempRoot . '/the-child-outlived-its-deadline';

        $result = $this->exec->runWithTimeout($this->php(
            'sleep(3); file_put_contents(' . var_export($marker, true) . ', "ALIVE");',
        ), 1);

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('timed out after 1s', (string) $result->getMessage());

        // Past the child's own three seconds, with room to spare: if it were still alive
        // it would have written by now.
        sleep(4);
        self::assertFileDoesNotExist($marker, 'a deadline that does not kill is not a deadline');
    }

    /**
     *  The SIGKILL retry, on the only child that can tell it apart from the SIGTERM.
     *
     * An Infection run left this as a named gap: `if ($statusAfterTerminate['running'])` guards a
     * second `proc_terminate($process, 9)`, and every child in this suite dies on the first
     * signal, so nothing distinguished "retry the kill" from "do not". Negating that guard
     * left every other test in this file green.
     *
     * The child here installs a SIGTERM handler that does nothing, so `proc_terminate()`'s
     * polite signal is *declined* and only SIGKILL, which no handler may intercept. Ends
     * it. And the clock cannot be the assertion: with the retry skipped the deadline still
     * returns a timeout at the same moment, because the loop breaks either way. Only the
     * child can say, so it is asked the same way
     * {@see testTheDeadlineKillsTheChildRatherThanMerelyStoppingTheWait()} asks: a marker
     * file three seconds in, which must never appear.
     *
     * The wait is a busy loop rather than `sleep(3)` deliberately. With
     * `pcntl_async_signals(true)` the ignored SIGTERM still *interrupts* a sleep, which
     * returns early. So a sleeping child would write the marker the instant it was
     * signaled, and this test would fail against correct code.
     *
     * POSIX only: `proc_terminate()` on Windows is `TerminateProcess()`, which is not a
     * signal and which no child may decline, so there is nothing there for a retry to be
     * the second attempt at.
     */
    public function testAChildThatIgnoresSigtermIsStillKilledByTheRetry(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped(
                'Windows has no SIGTERM: proc_terminate() there is TerminateProcess(), which a child cannot decline.',
            );
        }

        if (!function_exists('pcntl_signal')) {
            self::markTestSkipped('ext-pcntl is what lets the child decline the first signal.');
        }

        if (!is_dir($this->tempRoot)) {
            mkdir($this->tempRoot, 0777, true);
        }
        $marker = $this->tempRoot . '/the-child-declined-sigterm';

        $startedAt = microtime(true);
        $result = $this->exec->runWithTimeout($this->php(
            'pcntl_async_signals(true);'
            . ' pcntl_signal(SIGTERM, static function (): void {});'
            . ' $end = microtime(true) + 3.0;'
            . ' while (microtime(true) < $end) { usleep(50000); }'
            . ' file_put_contents(' . var_export($marker, true) . ', "DECLINED");',
        ), 1);
        $elapsed = microtime(true) - $startedAt;

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('timed out after 1s', (string) $result->getMessage());
        self::assertSame(-1, $this->exec->returnCode());
        // The deadline plus the 200 ms grace before the retry. Measured 1.3 s on a 2-vCPU
        // Debian 13 lab clone; the bound is loose enough for a contended box.
        self::assertLessThan(5.0, $elapsed, 'the retry must not add a wait of its own');

        // Past the child's own three seconds. It ignored the SIGTERM, so if the retry did
        // not fire it is alive and has written by now.
        sleep(4);
        self::assertFileDoesNotExist($marker, 'a child that declines SIGTERM must still be killed');
    }

    /**
     *  The two streams are captured separately across a run that spans many polls.
     * six chunks alternating between them over roughly 0.8 s.
     *
     * This is the assertion that pins two redirect files on the Windows arm rather
     * than one. Pointing stdout and stderr at the same file (`1 => ['file', $f, 'w'],
     * 2 => ['file', $f, 'a']`) is the shape that first suggests itself, and it captures
     * every byte. Interleaved in the order the child happened to flush them. Then
     * `output()` reads `out1 err1 out2 err2 …`, and the contract every other test in this
     * file states, that stdout is the answer and stderr the commentary, is quietly gone.
     * A tool's JSON document arrives with warnings spliced through it.
     *
     * On POSIX the same child holds the pipe arm's accumulation over many iterations.
     */
    public function testBothStreamsSurviveAChunkedRunAndStayInTheirOwnBuckets(): void
    {
        $startedAt = microtime(true);
        $result = $this->exec->runWithTimeout($this->php(
            'for ($i = 1; $i <= 3; $i++) {'
            . ' fwrite(STDOUT, "OUT$i "); @fflush(STDOUT); usleep(130000);'
            . ' fwrite(STDERR, "ERR$i "); @fflush(STDERR); usleep(130000); }',
        ), 30);
        $elapsed = microtime(true) - $startedAt;

        self::assertTrue($result->isSuccess(), 'the child exits 0');
        self::assertGreaterThan(
            0.6,
            $elapsed,
            'the child must outlive several poll intervals, or this proves nothing',
        );

        $output = $this->exec->output();
        foreach (['OUT1', 'OUT2', 'OUT3', 'ERR1', 'ERR2', 'ERR3'] as $fragment) {
            self::assertSame(
                1,
                substr_count($output, $fragment),
                'every chunk of both streams arrives exactly once',
            );
        }

        // The child alternated; the output must not. All of stdout, then all of stderr.
        self::assertLessThan(
            strpos($output, 'ERR1'),
            strpos($output, 'OUT3'),
            'the two streams are captured apart and concatenated, not interleaved as written',
        );
    }

    /**
     *  Nothing is left behind, whatever the outcome. A normal exit, a deadline, or a
     * spawn that never happened.
     *
     * The Windows arm writes two files per command under the app's own temp directory. A
     * missed unlink there is invisible until an install that has run for a month has a
     * temp directory with a file for every mediainfo call it ever made. And the spawn
     * failure path is the one that hides best, because it is measurably where the files
     * are created *before* `proc_open()` refuses (measured 2026-09-02: both exist after a
     * `CreateProcess failed` return).
     *
     * On POSIX there are no such files and the directory is never even created, which is
     * the same assertion read the other way.
     */
    public function testNoRedirectFilesSurviveAnyOutcome(): void
    {
        $exited = $this->exec->runWithTimeout($this->php('fwrite(STDOUT, "done"); exit(0);'), 30);
        self::assertTrue($exited->isSuccess());
        self::assertSame([], $this->leftoverTempFiles(), 'after a normal exit');

        $killed = $this->exec->runWithTimeout($this->php('sleep(30);'), 1);
        self::assertTrue($killed->isCommandFailure());
        self::assertSame([], $this->leftoverTempFiles(), 'after a deadline');

        $missing = $this->createTemporaryDirectory('no-such-program') . '/no-such-program';
        $refused = $this->exec->runWithTimeout(CommandLine::create($missing), 5);
        self::assertTrue($refused->isCommandFailure());
        self::assertSame([], $this->leftoverTempFiles(), 'after a spawn that never happened');
    }

    /**
     * A deadline run returns only once its redirect files are gone, even while another
     * process still holds them.
     *
     * On Windows an unlinked file stays listed until its last handle closes, and a killed
     * child is reported gone before Windows has closed its handles. That gap measured
     * 306 ms under a 16-process suite and failed the test above intermittently. A holder
     * that inherits both redirect handles and outlives the kill holds the same gap open on
     * purpose, so this fails every time against a runner that does not wait for it.
     *
     * The holder is a grandchild whose parent has already exited. The tree kill finds a tree
     * by parent pid, so it cannot reach the holder, as it cannot reach anything that left the
     * child's tree before the deadline.
     *
     * Each process says what it has done through a lock it holds and a file beside it. The
     * runner's clock holds until the holder holds the files with its parent gone from the
     * process list, which is what the tree kill reads. An exiting parent frees its lock before
     * it leaves that list, and a kill in between ended the holder too under load. The
     * holder lets go 300 ms after the killed child's lock frees. A chain of three PHP starts
     * measured past the runner's 2 s release wait beside four parallel suites, so neither end
     * of the hold is a wall-clock guess.
     */
    public function testADeadlineRunWaitsForAHeldRedirectFileToBeReleased(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('The POSIX arm reads pipes and writes no redirect files.');
        }

        if (!is_dir($this->tempRoot)) {
            mkdir($this->tempRoot, 0777, true);
        }
        $marker = $this->tempRoot . '/the-grandchild-released-its-handles';
        $holding = $this->tempRoot . '/the-grandchild-holds-the-files';
        $root = $this->tempRoot;
        $path = static fn(string $name): string => var_export($root . '/' . $name, true);
        $wait = static fn(string $condition): string => ' while (!(' . $condition . ') && microtime(true) < $end) { usleep(10000); }';

        $holder = '$end = microtime(true) + 120;'
            . $wait('is_file(' . $path('parent.locked') . ')')
            . ' $parent = fopen(' . $path('parent.lock') . ', "c");'
            . $wait('flock($parent, LOCK_EX | LOCK_NB)')
            . ' $pid = (int) file_get_contents(' . $path('parent.pid') . ');'
            . $wait('!str_contains((string) shell_exec(\'tasklist /NH /FO CSV /FI "PID eq \' . $pid . \'"\'), \'"\' . $pid . \'"\')')
            . ' file_put_contents(' . var_export($holding, true) . ', (string) (hrtime(true) / 1e9));'
            . $wait('is_file(' . $path('child.locked') . ')')
            . ' $child = fopen(' . $path('child.lock') . ', "c");'
            . $wait('flock($child, LOCK_EX | LOCK_NB)')
            . ' usleep(300000); file_put_contents(' . var_export($marker, true) . ', (string) (hrtime(true) / 1e9));';
        $orphaningParent = 'proc_open([PHP_BINARY, "-r", ' . var_export($holder, true) . '],'
            . ' [1 => STDOUT, 2 => STDERR], $pipes, null, null, ["bypass_shell" => true]);'
            . ' file_put_contents(' . $path('parent.pid') . ', (string) getmypid());'
            . ' $lock = fopen(' . $path('parent.lock') . ', "c"); flock($lock, LOCK_EX);'
            . ' file_put_contents(' . $path('parent.locked') . ', "1");';
        $killed = $this->runnerHeldUntil($holding)->runWithTimeout($this->php(
            'proc_open([PHP_BINARY, "-r", ' . var_export($orphaningParent, true) . '],'
            . ' [1 => STDOUT, 2 => STDERR], $pipes, null, null, ["bypass_shell" => true]);'
            . ' $lock = fopen(' . $path('child.lock') . ', "c"); flock($lock, LOCK_EX);'
            . ' file_put_contents(' . $path('child.locked') . ', "1");'
            . ' $end = microtime(true) + 120;' . $wait('is_file(' . $path('stop') . ')'),
        ), 1);
        $returnedAt = hrtime(true) / 1e9;

        self::assertTrue($killed->isCommandFailure());
        self::assertStringContainsString('timed out after 1s', (string) $killed->getMessage());
        self::assertFileExists($holding, 'the grandchild held the files, or this proves nothing');
        $heldAt = (float) file_get_contents($holding);
        // The holder lets go once the killed child has exited, which took more than the
        // runner's 2 s release wait with processes starting and ending beside it. The wait
        // then gives up, as it is meant to, so either the files are gone or it waited its 2 s
        // after the 1 s deadline.
        $left = $this->leftoverTempFiles();
        self::assertTrue(
            $left === [] || $returnedAt - $heldAt >= 3.0,
            'after a deadline whose grandchild held the files, it returned with ' . implode(', ', $left) . ' still held',
        );
        self::assertLessThan(60.0, $returnedAt - $heldAt, 'the wait for the files is bounded, short of the 120 s the holder may live');
        OutlivingPhpChild::awaitFile($marker);
        OutlivingPhpChild::awaitRelease($this->processTempDir);
        self::assertFileExists($marker, 'the files were released by the grandchild ending');
        self::assertGreaterThan(
            $heldAt + 1.0,
            (float) file_get_contents($marker),
            'the grandchild must outlive the deadline, or this proves nothing',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function endings(): iterable
    {
        yield 'deadline' => ['deadline'];
        yield 'stop' => ['stop'];
    }

    /**
     * On Windows a deadline and a stop end the child's grandchild along with the child.
     *
     * The grandchild stands in for the program behind a Chocolatey shim or a `.cmd`
     * wrapper. A grandchild the kill misses keeps the media file and both redirect files
     * open, and a decoder keeps decoding, for the rest of its lifetime.
     *
     * The parent records the PID from the spawn without waiting for the grandchild's PHP startup.
     * Both processes sleep beyond the deadline and the elapsed-time bound. The deadline, the
     * stop and the bound all count from the moment the parent says the grandchild exists.
     */
    #[DataProvider('endings')]
    public function testOnWindowsTheEndOfARunEndsTheChildsWholeTree(string $ending): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('POSIX ends the child alone, as runWithTimeout() documents.');
        }

        $started = $this->startedMarker();
        $pidFile = $this->tempRoot . '/grandchild.pid';
        $grandchild = 'sleep(60);';
        $command = $this->php(
            '$process = proc_open([PHP_BINARY, "-r", ' . var_export($grandchild, true) . '],'
            . ' [1 => STDOUT, 2 => STDERR], $pipes, null, null, ["bypass_shell" => true]);'
            . ' file_put_contents(' . var_export($pidFile, true) . ', (string) proc_get_status($process)["pid"]);'
            . ' ' . self::stamp($started) . ' sleep(60);',
        );

        $runner = $this->runnerHeldUntil($started);
        $result = $ending === 'deadline'
            ? $runner->runWithTimeout($command, 3)
            : $runner->runWatched($command, 30, static function (): void {}, static fn(): bool => is_file($started));
        $elapsed = hrtime(true) / 1e9 - (float) file_get_contents($started);

        self::assertSame($ending === 'deadline', $runner->timedOut());
        self::assertSame($ending === 'deadline', $result->isCommandFailure());
        $pid = (int) file_get_contents($pidFile);
        self::assertGreaterThan(0, $pid, 'the grandchild started, or this proves nothing');
        self::assertFalse(ProcessUtils::isAlive($pid), 'the grandchild must end with the child');
        self::assertSame([], $this->leftoverTempFiles(), 'nothing holds the redirect files');
        // Short of the 60 s the child and the grandchild sleep. The kill, the exit wait and the
        // release wait take up to 4 s past the 3 s deadline by design.
        self::assertLessThan(30.0, $elapsed);
    }

    //  runWatched(): output while the child runs, and a stop on request

    /**
     * A watched run hands over what the child wrote while the child is still running.
     *
     * The Windows arm reads its redirect files as they grow. Handing everything over from
     * the final drain would pass every byte-count assertion and still leave a task's
     * progress blank until its child exits.
     */
    public function testAWatchedRunHandsOverOutputBeforeTheChildExits(): void
    {
        $earlyAt = null;
        $result = $this->exec->runWatched(
            $this->php('fwrite(STDERR, "EARLY"); @fflush(STDERR); usleep(1500000); fwrite(STDOUT, "LATE");'),
            30,
            static function (string $stdout, string $stderr) use (&$earlyAt): void {
                if (str_contains($stderr, 'EARLY')) {
                    $earlyAt = microtime(true);
                }
            },
            static fn(): bool => false,
        );
        $returnedAt = microtime(true);

        self::assertTrue($result->isSuccess());
        self::assertNotNull($earlyAt, 'the early stderr line is handed over');
        self::assertGreaterThan(1.0, $returnedAt - $earlyAt, 'it is handed over while the child sleeps');
    }

    /**
     * Every byte of both streams reaches the watcher once, in its own stream, across many
     * polls and a flood larger than any pipe buffer.
     */
    public function testAWatchedRunHandsOverEveryByteOnce(): void
    {
        $flood = 1024 * 1024;
        $delivered = ['', ''];
        $result = $this->exec->runWatched(
            $this->php(
                'for ($i = 1; $i <= 3; $i++) {'
                . ' fwrite(STDOUT, "OUT$i "); @fflush(STDOUT); usleep(130000);'
                . ' fwrite(STDERR, "ERR$i "); @fflush(STDERR); usleep(130000); }'
                . ' fwrite(STDERR, str_repeat("e", ' . $flood . ')); fwrite(STDOUT, "LAST");',
            ),
            30,
            static function (string $stdout, string $stderr) use (&$delivered): void {
                $delivered[0] .= $stdout;
                $delivered[1] .= $stderr;
            },
            static fn(): bool => false,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame('OUT1 OUT2 OUT3 LAST', $delivered[0]);
        self::assertSame('ERR1 ERR2 ERR3 ' . str_repeat('e', $flood), $delivered[1]);
        self::assertSame(trim($delivered[0] . $delivered[1]), $this->exec->output(), 'output() holds both streams whole');
    }

    /**
     * A stop request ends the child and answers a no-op, which is neither a failure nor a
     * timeout.
     *
     * The child is asked rather than the clock, as the deadline tests ask it: it marks itself
     * late at 4 s of its own life, and the mark must never appear. The stop is asked for only
     * once the child runs, so a slow start cannot end it before it has started.
     */
    public function testAStopRequestEndsTheChildAndAnswersANoOp(): void
    {
        $child = $this->child = new OutlivingPhpChild($this->createTemporaryDirectory('outliving-child'));
        $started = $child->startedFile();

        $debug = [];
        $this->logger->method('debug')->willReturnCallback(static function (string|array $message) use (&$debug): void {
            $debug[] = $message;
        });
        $asked = 0;
        $result = $this->exec->runWatched(
            $this->php($child->code()),
            60,
            static function (string $stdout, string $stderr): void {},
            static function () use (&$asked, $started): bool {
                return is_file($started) && ++$asked >= 3;
            },
        );
        $elapsed = hrtime(true) / 1e9 - $child->startedAt();

        self::assertTrue($result->isNoOp(), 'a stop is not a failure: ' . $result->getMessage());
        $this->assertNormalResult($result, 'The command was stopped by its caller.');
        $stopped = array_values(array_filter($debug, static fn(string|array $line): bool => is_string($line) && str_starts_with($line, 'Stopped command: ')));
        self::assertCount(1, $stopped);
        self::assertStringContainsString($started, $stopped[0]);
        self::assertFalse($this->exec->timedOut());
        self::assertSame(3, $asked, 'the loop stops asking once it is told to stop');
        self::assertFalse($child->outlivedItsDeadline(), 'a stop that does not kill is not a stop');
        self::assertLessThan(OutlivingPhpChild::LIFE_SECONDS - 5.0, $elapsed, 'the stop ends the wait');
    }

    /**
     * `timedOut()` answers for the last run only. A deadline sets it, and the next run of
     * any kind clears it.
     */
    public function testTimedOutDescribesOnlyTheLastRun(): void
    {
        $expired = $this->exec->runWatched(
            $this->php('sleep(30);'),
            1,
            static function (string $stdout, string $stderr): void {},
            static fn(): bool => false,
        );
        self::assertTrue($expired->isCommandFailure());
        self::assertTrue($this->exec->timedOut());

        $finished = $this->exec->run($this->php('echo "done";'));
        self::assertTrue($finished->isSuccess());
        self::assertFalse($this->exec->timedOut());
    }

    /**
     * The blocking path orders the two streams the same way the polling one does. It is a
     * separate concatenation in a separate method, and `run()` is the entry point every
     * media tool actually uses.
     */
    public function testTheBlockingPathAlsoPutsStdoutBeforeStderr(): void
    {
        $result = $this->exec->run($this->php(
            'fwrite(STDERR, "ERRSIDE"); fwrite(STDOUT, "OUTSIDE");',
        ));

        self::assertTrue($result->isSuccess());
        $output = $this->exec->output();
        self::assertLessThan(
            strpos($output, 'ERRSIDE'),
            strpos($output, 'OUTSIDE'),
            'output() is the answer followed by the commentary, on both paths',
        );
    }

    /**
     * stdout() holds the answer alone, on the blocking path and the polling one. ffprobe
     * exits 0 with valid JSON on stdout and a decoder warning on stderr, and the warning
     * appended to the JSON made it undecodable.
     */
    public function testStdoutHoldsOnlyWhatTheChildWroteToStdoutOnBothPaths(): void
    {
        $child = $this->php('fwrite(STDOUT, "{\"streams\":[]}"); fwrite(STDERR, "[eac3 @ 0x1] exponent 25 is out-of-range");');

        self::assertTrue($this->exec->run($child)->isSuccess());
        self::assertSame('{"streams":[]}', $this->exec->stdout());
        self::assertStringContainsString('out-of-range', $this->exec->output());

        self::assertTrue($this->exec->runWithTimeout($child, 30)->isSuccess());
        self::assertSame('{"streams":[]}', $this->exec->stdout());
        self::assertStringContainsString('out-of-range', $this->exec->output());
    }

    /** clearOutput() releases stdout with the merged output, so the next reader cannot see it. */
    public function testClearOutputAlsoClearsStdout(): void
    {
        self::assertTrue($this->exec->run($this->php('fwrite(STDOUT, "ANSWER");'))->isSuccess());
        self::assertSame('ANSWER', $this->exec->stdout());

        $this->exec->clearOutput();

        self::assertSame('', $this->exec->stdout());
    }

    /**
     * `run()` returns for a child that fills stderr before it writes stdout.
     *
     * Reading stdout to EOF and only then stderr deadlocks here: the child blocks on a
     * stderr write once the pipe buffer is full, and the parent blocks waiting for stdout
     * to close. FFmpeg is that child, because everything it says goes to stderr. 2 MB is
     * past the 4 KB Windows pipe and the 64 KB Linux one.
     *
     * The `run()` under test happens in a separate PHP process, supervised by
     * `runWithTimeout()`, so a deadlock fails this test rather than hanging the suite.
     */
    public function testRunReturnsForAChildThatFillsStderrBeforeWritingStdout(): void
    {
        $stderrBytes = 2 * 1024 * 1024;
        $child = 'fwrite(STDERR, str_repeat("e", ' . $stderrBytes . ')); fwrite(STDOUT, "STDOUT-AFTER-STDERR");';
        $harness = 'require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';'
            . ' $runner = new \App\Core\Process\CommandRunner(new \App\Core\Utils\SystemMonotonicClock(), new \Tests\Support\Logging\SpyLogger(),'
            . ' \Tests\Support\ToolAvailabilityFactory::configured(),'
            . ' \Tests\Support\TempPathProviderFactory::under(' . var_export($this->tempRoot, true) . ', "inner"),'
            . ' new \Tests\Support\Process\NoCommandDeadline());'
            . ' $result = $runner->run(\App\Core\Process\CommandLine::fromPrefix(\App\Core\Process\PhpCliCommand::prefix())'
            . '->with("-r", ' . var_export($child, true) . '));'
            . ' echo json_encode(["success" => $result->isSuccess(), "length" => strlen($runner->output()),'
            . ' "head" => substr($runner->output(), 0, 19)]);';

        $supervised = $this->exec->runWithTimeout($this->php($harness), 30);

        self::assertTrue($supervised->isSuccess(), 'run() must return rather than deadlock: ' . $supervised->getMessage());
        $report = json_decode($this->exec->output(), true);
        self::assertSame(
            ['success' => true, 'length' => 19 + $stderrBytes, 'head' => 'STDOUT-AFTER-STDERR'],
            $report,
            'every byte of both streams arrives, stdout first',
        );
    }

    /**
     * The exit code and the program's own complaint are in the failure message, on both
     * paths. A caller that shows a task outcome shows this sentence, and the program's last
     * error line is what tells its reader what to fix. Progress lines are left out.
     */
    public function testTheFailureMessageCarriesTheExitCodeAndTheErrorOnBothPaths(): void
    {
        $code = 'fwrite(STDERR, "Progress: 50%\rstarting\nError: the file is damaged\n"); exit(7);';
        // The message names the program by its file name, which is `php8.5` where a
        // distribution installs PHP under its version.
        $label = (string) preg_replace('/\.(exe|cmd|bat)$/i', '', basename(str_replace('\\', '/', PhpCliCommand::prefix()[0])));

        $blocking = $this->exec->run($this->php($code));
        self::assertTrue($blocking->isCommandFailure());
        self::assertSame($label . ' failed with exit code 7: Error: the file is damaged', $blocking->getMessage());

        $polling = $this->exec->runWithTimeout($this->php($code), 30);
        self::assertTrue($polling->isCommandFailure());
        self::assertSame($label . ' failed with exit code 7: Error: the file is damaged', $polling->getMessage());

        $silent = $this->exec->run($this->php('exit(7);'));
        self::assertTrue($silent->isCommandFailure());
        self::assertSame($label . ' failed with exit code 7.', $silent->getMessage());
    }

    /**
     * A child that produces nothing produces the empty string, not whitespace: both the
     * blocking and the polling path trim the combined output, and a caller comparing
     * `output() === ''` to decide "the tool said nothing" is the reason.
     */
    public function testACommandThatSaysNothingReportsTheEmptyString(): void
    {
        $polled = $this->exec->runWithTimeout($this->php('fwrite(STDOUT, "   \n\n");'), 30);
        self::assertTrue($polled->isSuccess());
        self::assertSame('', $this->exec->output());

        $blocking = $this->exec->run($this->php('fwrite(STDOUT, "  \n"); fwrite(STDERR, "\n ");'));
        self::assertTrue($blocking->isSuccess());
        self::assertSame('', $this->exec->output());
    }

    //  spawnFailureMessage(): the OS's own diagnosis, kept

    /**
     *  A spawn refusal carries the program and the operating system's reason for
     * refusing, separated by a space and with PHP's own `proc_open(): ` prefix stripped.
     *
     * The reason is the whole value of the message: "Failed to start ffmpeg." tells an
     * operator nothing they did not already know, while "…The system cannot find the file
     * specified." names the fix. It reaches the task outcome and the log, so the PHP
     * prefix. Meaningless to whoever reads a task outcome is removed and what follows
     * it is kept.
     */
    public function testASpawnFailureKeepsBothTheProgramAndTheOperatingSystemsReason(): void
    {
        $missing = $this->createTemporaryDirectory('no-such-program') . '/no-such-program';

        $result = $this->exec->run(CommandLine::create($missing));
        $message = $this->exec->output();

        $sentence = 'Failed to start ' . $missing . '.';

        self::assertTrue($result->isCommandFailure());
        self::assertStringStartsWith($sentence, $message);
        self::assertGreaterThan(
            strlen($sentence),
            strlen($message),
            "the OS's own diagnosis is the half worth having, and it must be appended",
        );
        // The separator is asserted at its position rather than anywhere in the string:
        // the detail itself contains ". " often enough that a "contains" check passes
        // against a message whose two halves were run together.
        self::assertSame(
            ' ',
            substr($message, strlen($sentence), 1),
            'exactly one space between the sentence and the detail, not none and not two',
        );
        self::assertNotSame(
            ' ',
            substr($message, strlen($sentence) + 1, 1),
            'and the detail starts immediately after it',
        );
        self::assertStringNotContainsString(
            'proc_open():',
            $message,
            "PHP's own prefix is noise in a task outcome",
        );
        self::assertSame(trim($message), $message, 'no trailing whitespace on either half');
    }

    /**
     *  The mkvmerge invalid-UTF-8 conversion applies to mkvmerge only. The tool is
     * identified by its argv program, and the guard is a conjunction: a command that is
     * not mkvmerge but whose output happens to quote that warning. A log tail, a shell
     * that echoes it, a task reporting on a previous run. Must still be judged by its
     * exit code. Turned into a disjunction, every mkvmerge invocation fails outright
     * whatever it said, and every other tool fails on the text.
     */
    public function testTheInvalidUtf8ConversionAppliesToMkvmergeAndNotToWhoeverQuotesIt(): void
    {
        $warning = 'This text subtitle track contains invalid 8-bit characters outside valid multi-byte UTF-8 sequences.';

        $result = $this->exec->run($this->php('fwrite(STDOUT, ' . var_export($warning, true) . '); exit(0);'));

        self::assertTrue(
            $result->isSuccess(),
            'A successful command that merely quotes the warning is a successful command.',
        );
        self::assertNotSame($warning, $result->getMessage());
    }

    /**
     * And an ordinary mkvmerge-shaped success is still a success: the guard needs the
     * text as well as the tool, so a clean mux must not be reported as a subtitle fault.
     */
    public function testAToolThatIsNotMkvmergeSucceedsQuietly(): void
    {
        $result = $this->exec->run($this->php('fwrite(STDOUT, "Multiplexing took 2 seconds."); exit(0);'));

        self::assertTrue($result->isSuccess());
        self::assertSame('Multiplexing took 2 seconds.', $this->exec->output());
    }

    /**
     *  A broken `temp_dir` is reported as a broken `temp_dir`, not as a missing tool.
     *
     * The Windows arm hands the child two files, so `proc_open()` fails when the directory
     * holding them cannot be written. And it fails with the same return value it uses for
     * a program that is not installed. Left to `spawnFailureMessage()`, a permissions fault
     * one directory away reads as "Failed to start php." and sends whoever is on call to
     * check a binary that is fine.
     *
     * Both causes are covered, and they fail differently: a directory that cannot be
     * CREATED never reaches `proc_open()`. `DirectoryMaker` throws, and that
     * `RuntimeException` used to leave `runWithTimeout()` past every `Result` it returns.
     * while one that exists and cannot be WRITTEN reaches it and comes back as a spawn
     * refusal. The second is made with `icacls`, because a read-only *attribute*
     * means nothing on a Windows directory. Only the ACL does, and PHP's `is_writable()`
     * reads it. The arrange step asserts that for itself, so an `icacls` that silently did
     * nothing fails here rather than handing the test a pass it did not earn.
     *
     * Windows only: the POSIX arm reads pipes and never opens a temp file, so no `temp_dir`
     * can break it. That asymmetry is why the message names the setting. The same command
     * runs on the deployment platform without one.
     */
    public function testAnUnusableTempDirectoryIsNamedRatherThanBlamedOnTheProgram(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('The POSIX arm uses pipes and never opens a redirect file.');
        }

        //  it could not be created: a file is sitting where the directory belongs
        $occupied = $this->tempRoot . '-occupied';
        mkdir($occupied, 0777, true);
        file_put_contents($occupied . '/scratch-blocked', 'not a directory');
        $blocked = new CommandRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->logger,
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under($occupied, 'blocked'),
            new \Tests\Support\Process\NoCommandDeadline(),
        );

        $result = $blocked->runWithTimeout($this->php('exit(0);'), 5);

        self::assertTrue($result->isCommandFailure());
        self::assertSame(1, $blocked->returnCode(), 'not a timeout');
        self::assertStringContainsString('could not be created', $blocked->output());
        self::assertStringContainsString($occupied . '/scratch-blocked', $blocked->output(), 'the path is named');
        self::assertStringNotContainsString('Uncaught', $blocked->output());
        self::assertStringContainsString('temp_dir', $blocked->output(), 'and so is the setting');
        self::assertStringNotContainsString('Failed to start', $blocked->output());

        $this->deleteTree($occupied);

        //  it exists and refuses writes
        $readOnly = $this->tempRoot . '-readonly';
        mkdir($readOnly . '/scratch-locked', 0777, true);
        $locked = str_replace('/', DIRECTORY_SEPARATOR, $readOnly . '/scratch-locked');
        exec(
            'icacls ' . escapeshellarg($locked) . ' /inheritance:r /grant:r '
            . escapeshellarg(get_current_user() . ':(RX)') . ' 2>&1',
            $applied,
            $status,
        );
        clearstatcache();

        try {
            self::assertSame(0, $status, 'icacls must have applied the ACL, or this proves nothing');
            self::assertFalse(is_writable($locked), 'the arrange step must really lock the directory');

            $runner = new CommandRunner(
                new \App\Core\Utils\SystemMonotonicClock(),
                $this->logger,
                ToolAvailabilityFactory::configured(),
                TempPathProviderFactory::under($readOnly, 'locked'),
                new \Tests\Support\Process\NoCommandDeadline(),
            );

            $refused = $runner->runWithTimeout($this->php('exit(0);'), 5);

            self::assertTrue($refused->isCommandFailure());
            self::assertSame(1, $runner->returnCode(), 'not a timeout');
            self::assertStringContainsString('is not writable', $runner->output());
            self::assertStringContainsString($readOnly . '/scratch-locked', $runner->output());
            self::assertStringContainsString('temp_dir', $runner->output());
            self::assertStringNotContainsString('Failed to start', $runner->output());
        } finally {
            exec('icacls ' . escapeshellarg($locked) . ' /reset 2>&1', $restored, $restoreStatus);
            $this->deleteTree($readOnly);
        }
    }

    /** The timeout path reports a refused spawn identically. It is the same helper. */
    public function testTheTimeoutPathReportsASpawnFailureTheSameWay(): void
    {
        $missing = $this->createTemporaryDirectory('no-such-program') . '/no-such-program';

        $result = $this->exec->runWithTimeout(CommandLine::create($missing), 5);

        self::assertTrue($result->isCommandFailure());
        self::assertSame(1, $this->exec->returnCode(), 'a spawn that never happened is not a timeout');
        self::assertStringStartsWith('Failed to start ' . $missing . '.', $this->exec->output());
        self::assertStringNotContainsString('timed out', (string) $result->getMessage());
    }

    //  The empty-program guard, on the whitespace it exists for

    /**
     * The guard trims before comparing, so a program that is only whitespace is refused
     * rather than handed to `proc_open()`. Without the trim it reaches the OS, which
     * refuses it too. But as a spawn failure naming a blank program, which is a worse
     * message for the same fault.
     *
     * @param non-empty-string $program
     */
    #[DataProvider('blankProgramProvider')]
    public function testAWhitespaceOnlyProgramIsRefusedBeforeAnySpawn(string $program): void
    {
        foreach ([$this->exec->run(CommandLine::create($program)), $this->exec->runWithTimeout(CommandLine::create($program), 5)] as $result) {
            self::assertTrue($result->isCommandFailure());
            self::assertSame('Command cannot be empty.', $result->getMessage());
            self::assertSame(1, $this->exec->returnCode());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function blankProgramProvider(): iterable
    {
        yield 'a space'   => [' '];
        yield 'a tab'     => ["\t"];
        yield 'a newline' => ["\n"];
        yield 'mixed'     => [" \t\r\n "];
    }
}

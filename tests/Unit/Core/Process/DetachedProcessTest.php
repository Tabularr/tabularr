<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\AppDataRoot;
use App\Config\Cli\RunEnvironment;
use App\Core\Process\DetachedProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins the one property that matters about a detached spawn: the caller gets control back
 * immediately, while the child keeps running.
 *
 * This is a timing test on purpose. The bug it guards produced no error and no wrong output.
 * the process still started, correctly, with the right environment; it just took the caller
 * down with it until the child exited. For `bin/scheduler.php` and `bin/library-watcher.php`,
 * which never exit, that meant a web server that answered nothing at all. Every assertion one
 * could make about the child would have passed throughout.
 */
final class DetachedProcessTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    /** Generous enough for a cold CreateProcess, far below the child's sleep. */
    private const float MAX_SPAWN_SECONDS = 3.0;

    /**
     * How long to wait for a spawned child to produce output.
     *
     * This is a poll deadline rather than an assertion, so a generous value costs nothing
     * when the child is prompt. It is separate from MAX_SPAWN_SECONDS, which bounds what
     * `spawnWindows()` itself may take and is the actual claim this class makes. Sharing one
     * constant tied the claim to the machine's load: under a parallel runner the child needs
     * longer to start, and a 3 second wait failed a detach that had worked correctly.
     */
    private const float MAX_OUTPUT_WAIT_SECONDS = 60.0;

    /** How long the child lives. Must exceed MAX_SPAWN_SECONDS by a clear margin. */
    private const int CHILD_SLEEP_SECONDS = 12;

    private string $tempDir;
    private string|false $originalDataDir = false;

    protected function setUp(): void
    {
        $this->originalDataDir = getenv(AppDataRoot::ENV_VAR);
        if (stripos(PHP_OS, 'WIN') !== 0) {
            self::markTestSkipped('DetachedProcess::spawnWindows() is the Windows branch; POSIX callers use shell_exec.');
        }

        $this->tempDir = $this->createTemporaryDirectory('detached-process') . '/detached-process';
        if (!mkdir($this->tempDir, 0777, true) && !is_dir($this->tempDir)) {
            self::fail("Could not create temp dir: {$this->tempDir}");
        }
        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempDir);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->originalDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->originalDataDir);
        AppDataRoot::resetForTests();
    }

    public function testSpawnReturnsImmediatelyWhileTheChildIsStillRunning(): void
    {
        // The child outlives this test on purpose, which is the whole assertion below, and
        // it holds its log open the entire time it sleeps.
        $this->temporaryDirectoriesMayOutliveThisTest('the spawned child still holds child.log');

        $marker = $this->tempDir . '/marker.txt';
        $logFile = $this->tempDir . '/child.log';
        $script = $this->writeChildScript($marker);

        $startedAt = microtime(true);
        $result = DetachedProcess::spawnWindows(
            '"' . PHP_BINARY . '" -f "' . $script . '"',
            $logFile,
        );
        $elapsed = microtime(true) - $startedAt;

        self::assertTrue($result->isSuccess(), 'Spawn failed: ' . $result->getMessage());
        self::assertLessThan(
            self::MAX_SPAWN_SECONDS,
            $elapsed,
            sprintf(
                'spawnWindows() took %.2fs for a child that sleeps %ds — it is waiting for the child '
                . 'instead of detaching. A proc_close() call, or a pipe in the descriptor spec, will do this.',
                $elapsed,
                self::CHILD_SLEEP_SECONDS,
            ),
        );

        // Returning fast would also be satisfied by never starting anything, so prove the child
        // is real and independent: it writes the marker before it sleeps.
        self::assertTrue(
            $this->waitForFile($marker, self::MAX_OUTPUT_WAIT_SECONDS),
            'The child never wrote its marker, so nothing was actually spawned.',
        );
    }

    /**
     * A detached process outlives the run that started it, so it learns nothing of that run. One that
     * learned that the run writes no log file would keep its own errors out of every log file.
     *
     * The child writes to the null device, because a child that has written its marker still runs
     * for a moment and holds its log file open until it ends, and Windows deletes no open file, so
     * a log in this test's folder made the folder's removal fail whenever the child ended later.
     */
    public function testAProcessARunStartsLearnsNothingOfTheRun(): void
    {
        $marker = $this->tempDir . '/run.txt';
        $script = $this->tempDir . '/run.php';
        file_put_contents($script, '<?php file_put_contents(' . var_export($marker . '.part', true) . ", json_encode([getenv('TASK_JOB_ID'), getenv('TASK_WRITES_LOG_FILE')])); rename(" . var_export($marker . '.part', true) . ', ' . var_export($marker, true) . ');');
        putenv('TASK_JOB_ID=77');
        putenv(RunEnvironment::WRITES_LOG_FILE . '=0');
        try {
            self::assertSucceeded(DetachedProcess::spawnWindows('"' . PHP_BINARY . '" -f "' . $script . '"', 'NUL'));
        } finally {
            putenv('TASK_JOB_ID');
            putenv(RunEnvironment::WRITES_LOG_FILE);
        }

        self::assertTrue($this->waitForFile($marker, self::MAX_OUTPUT_WAIT_SECONDS), 'The child never wrote its marker.');
        $told = json_decode((string) file_get_contents($marker), true);
        self::assertIsArray($told);
        self::assertSame([], array_filter($told), 'Each variable is empty, which the process reads as not set.');
    }

    public function testEnvironmentIsLayeredOverTheParentRatherThanReplacingIt(): void
    {
        $this->temporaryDirectoriesMayOutliveThisTest(
            'the detached child may still hold its log open, and its exit is not observable from here because the reported pid is the launcher rather than the child',
        );
        $marker = $this->tempDir . '/env.txt';
        $logFile = $this->tempDir . '/child-env.log';
        // Writes "<our var>|<length of PATH>". proc_open replaces the whole environment when
        // given an array, so a naive implementation loses PATH, which breaks any child that
        // shells out. Merging over getenv() is what keeps it.
        $script = $this->tempDir . '/env-child.php';
        file_put_contents(
            $script,
            '<?php file_put_contents(' . var_export($marker, true)
            . ', getenv("SCRIPTS_DETACHED_TEST") . "|" . strlen((string)getenv("PATH")));',
        );

        $result = DetachedProcess::spawnWindows(
            '"' . PHP_BINARY . '" -f "' . $script . '"',
            $logFile,
            ['SCRIPTS_DETACHED_TEST' => 'layered'],
        );
        self::assertTrue($result->isSuccess(), 'Spawn failed: ' . $result->getMessage());
        self::assertTrue($this->waitForFile($marker, self::MAX_OUTPUT_WAIT_SECONDS), 'The child never wrote its marker.');

        [$injected, $pathLength] = explode('|', (string) file_get_contents($marker));
        self::assertSame('layered', $injected, 'The extra environment did not reach the child.');
        self::assertGreaterThan(0, (int) $pathLength, 'PATH was dropped — the environment replaced the parent instead of layering over it.');
    }

    /**
     * A parent holding a variable named with digits alone still spawns.
     *
     * ParaTest's Windows workers carry such a variable whenever the random hex prefix of their
     * argument variable comes out all digits, and every spawn from that worker then failed.
     * The variable itself is left out of the child's environment.
     */
    public function testAParentHoldingADigitNamedVariableStillSpawns(): void
    {
        $this->temporaryDirectoriesMayOutliveThisTest(
            'the detached child may still hold its log open, and its exit is not observable from here because the reported pid is the launcher rather than the child',
        );
        $name = '231898101';
        $marker = $this->tempDir . '/digit-env.txt';
        $script = $this->tempDir . '/digit-env-child.php';
        file_put_contents(
            $script,
            '<?php file_put_contents(' . var_export($marker, true) . ', "ran:" . var_export(getenv(' . var_export($name, true) . '), true));',
        );

        putenv($name . '=digits-only-name');
        try {
            $result = DetachedProcess::spawnWindows('"' . PHP_BINARY . '" -f "' . $script . '"', $this->tempDir . '/digit-env.log');
        } finally {
            putenv($name);
        }

        self::assertTrue($result->isSuccess(), 'Spawn failed: ' . $result->getMessage());
        self::assertTrue($this->waitForFile($marker, self::MAX_OUTPUT_WAIT_SECONDS), 'The child never wrote its marker.');
        self::assertSame('ran:false', file_get_contents($marker));
    }


    /**
     *  BOTH of the child's output streams land in the log file.
     *
     * The log file is the whole of a detached worker's diary: nothing else captures it,
     * because the point of this class is that the parent does not wait and never reads a
     * pipe. So a descriptor table that redirects stdout and leaves stderr inherited
     * produces a worker that looks healthy. The file fills with ordinary progress
     * lines. While every warning, every fatal, and every stack trace it ever emits goes
     * to whatever the web process's stderr happened to be. That is the shape of "the
     * scheduler stopped and the log says nothing".
     *
     * Asserted against a real child because the table is `proc_open`'s to interpret, and
     * the difference between "fd 2 is the log" and "fd 2 is inherited" does not exist
     * anywhere in this process.
     */
    public function testTheChildsStdoutAndStderrBothLandInTheLogFile(): void
    {
        $this->temporaryDirectoriesMayOutliveThisTest(
            'the detached child may still hold its log open, and its exit is not observable from here because the reported pid is the launcher rather than the child',
        );
        $logFile = $this->tempDir . '/streams.log';
        $marker = bin2hex(random_bytes(4));
        $script = $this->tempDir . '/streams-child.php';
        file_put_contents($script, sprintf(
            "<?php\necho %s;\nfwrite(STDERR, %s);\n",
            var_export("OUT-{$marker}\n", true),
            var_export("ERR-{$marker}\n", true),
        ));

        $result = DetachedProcess::spawnWindows('"' . PHP_BINARY . '" -f "' . $script . '"', $logFile);
        self::assertTrue($result->isSuccess(), 'Spawn failed: ' . $result->getMessage());
        self::assertTrue($this->waitForFile($logFile, self::MAX_OUTPUT_WAIT_SECONDS), 'the child wrote no log at all');

        $contents = $this->waitForBoth($logFile, "OUT-{$marker}", "ERR-{$marker}");

        self::assertStringContainsString("OUT-{$marker}", $contents, 'the child\'s stdout was not redirected to the log');
        self::assertStringContainsString(
            "ERR-{$marker}",
            $contents,
            'the child\'s stderr was inherited instead of appended to the log — a detached worker\'s '
            . 'fatals would then go nowhere anyone can read',
        );
    }

    /**
     * The log is APPENDED to, not truncated.
     *
     * `background-runner.php` is respawned across a restart and the two runs share a log
     * file. Opening it for writing instead of appending discards everything the previous
     * run said. Including whatever it said on its way out, which is the only record of
     * why it needed respawning.
     */
    public function testTheLogFileIsAppendedToRatherThanTruncated(): void
    {
        $this->temporaryDirectoriesMayOutliveThisTest(
            'the detached child may still hold its log open, and its exit is not observable from here because the reported pid is the launcher rather than the child',
        );
        $logFile = $this->tempDir . '/appended.log';
        file_put_contents($logFile, "from the previous run\n");

        $marker = bin2hex(random_bytes(4));
        $script = $this->tempDir . '/append-child.php';
        file_put_contents($script, sprintf("<?php\necho %s;\n", var_export("NEW-{$marker}\n", true)));

        $result = DetachedProcess::spawnWindows('"' . PHP_BINARY . '" -f "' . $script . '"', $logFile);
        self::assertTrue($result->isSuccess(), 'Spawn failed: ' . $result->getMessage());

        $contents = $this->waitForBoth($logFile, 'from the previous run', "NEW-{$marker}");

        // Asserted whole, not by `contains`: the child starts writing wherever the shared
        // handle's position was left, and one byte either side of the end is still a log
        // that contains both lines. It has just eaten the previous run's last character
        // or padded a NUL between them.
        self::assertSame("from the previous run\nNEW-{$marker}\n", $contents);
    }

    /**
     *  The child's stdin is the null device, not the parent's.
     *
     * A detached worker must never be able to consume, or block on, whatever the process
     * that launched it was reading. And under the CLI entry points that launch these,
     * the parent's stdin is a real console. Like the stream redirection above, the
     * difference is invisible from inside this process: an un-redirected fd 0 is simply
     * inherited. So the spawn is run one level down, in a child holding a stdin pipe with
     * a known string in it, and the grandchild is asked what it read.
     */
    public function testTheChildsStdinIsTheNullDeviceAndNotTheParents(): void
    {
        $this->temporaryDirectoriesMayOutliveThisTest(
            'the detached child may still hold its log open, and its exit is not observable from here because the reported pid is the launcher rather than the child',
        );
        $logFile = $this->tempDir . '/stdin.log';
        $grandchild = $this->tempDir . '/stdin-child.php';
        file_put_contents(
            $grandchild,
            "<?php\necho 'read:' . var_export(stream_get_contents(STDIN), true);\n",
        );

        $wrapper = $this->tempDir . '/stdin-wrapper.php';
        file_put_contents($wrapper, sprintf(
            "<?php\nrequire %s;\n"
            . "\\App\\Core\\Process\\DetachedProcess::spawnWindows(\n"
            . "    '\"' . PHP_BINARY . '\" -f \"' . %s . '\"',\n"
            . "    %s,\n"
            . ");\n",
            var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true),
            var_export($grandchild, true),
            var_export($logFile, true),
        ));

        $process = proc_open(
            [PHP_BINARY, $wrapper],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process, 'could not spawn the wrapper interpreter');
        fwrite($pipes[0], 'PARENT-INPUT');
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $contents = $this->waitForBoth($logFile, 'read:', "''");

        self::assertStringContainsString("read:''", $contents);
        self::assertStringNotContainsString('PARENT-INPUT', $contents);
    }

    /**
     * Read $path until it holds both needles, or the wait runs out; returns whatever it
     * held last so the assertion can report the real contents.
     */
    private function waitForBoth(string $path, string $first, string $second, float $seconds = self::MAX_OUTPUT_WAIT_SECONDS): string
    {
        $deadline = microtime(true) + $seconds;
        $contents = '';
        do {
            $contents = (string) @file_get_contents($path);
            if (str_contains($contents, $first) && str_contains($contents, $second)) {
                return $contents;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        return $contents;
    }

    /**
     * An environment PHP on Windows cannot pass is refused before `proc_open()`, which
     * would otherwise end this process, and before the log file is opened.
     *
     * It runs in a separate process, so a regression fails this test rather than the run.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnOversizedEnvironmentIsRefusedBeforeTheSpawn(): void
    {
        $log = $this->tempDir . '/oversized.log';

        $result = DetachedProcess::spawnWindowsReturningPid(
            '"' . PHP_BINARY . '" -r "exit(0);"',
            $log,
            ['SCRIPTS_PADDING' => str_repeat('a', 40_000)],
        );

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('SCRIPTS_PADDING with a 40,000-byte value', $result->getMessage());
        self::assertFileDoesNotExist($log);
    }

    public function testFailureIsReportedAsAResultRatherThanThrown(): void
    {
        $result = DetachedProcess::spawnWindows(
            '"' . $this->tempDir . '/does-not-exist.exe"',
            $this->tempDir . '/missing.log',
        );

        self::assertTrue($result->isFailure());
    }

    /** A refused spawn says why Windows refused it, as an elevation the account lacks would. */
    public function testARefusedSpawnCarriesWindowsOwnReason(): void
    {
        $result = DetachedProcess::spawnWindowsReturningPid(
            '"' . $this->tempDir . '/does-not-exist.exe"',
            $this->tempDir . '/missing.log',
        );

        self::assertTrue($result->isCommandFailure());
        self::assertMatchesRegularExpression('/does-not-exist\.exe" \(CreateProcess failed: .+\)$/', $result->getMessage());
    }

    /**
     * The dev server is the one SAPI that owns an inheritable listening socket, so it is
     * the one that must pay for the hop.
     *
     * The SAPI is a parameter precisely so this can be asserted. PHPUnit runs under `cli`,
     * so reading `PHP_SAPI` inline would leave the `cli-server` branch permanently
     * unreachable from here. Green, and covering nothing. (See CODING_STANDARDS,
     * "Never let the development machine decide what a test covers".)
     */
    public function testOnlyTheBuiltInDevServerNeedsTheNonInheritingSpawn(): void
    {
        self::assertTrue(
            DetachedProcess::needsNonInheritingSpawn('cli-server'),
            '`php -S` creates its listening socket inheritable, so a proc_open child captures it.',
        );

        foreach (['cli', 'frankenphp', 'fpm-fcgi', 'apache2handler'] as $sapi) {
            self::assertFalse(
                DetachedProcess::needsNonInheritingSpawn($sapi),
                sprintf(
                    'The %s SAPI would pay ~235ms per spawn for a hop it does not need — it either '
                    . 'has no listening socket or (FrankenPHP/Go) creates it non-inheritable.',
                    $sapi,
                ),
            );
        }
    }

    /** Writes the marker, then sleeps, so "it started" and "it is still running" are separable. */
    private function writeChildScript(string $marker): string
    {
        $script = $this->tempDir . '/child.php';
        file_put_contents(
            $script,
            '<?php file_put_contents(' . var_export($marker, true) . ', (string)getmypid()); sleep('
            . self::CHILD_SLEEP_SECONDS . ');',
        );

        return $script;
    }

    private function waitForFile(string $path, float $timeoutSeconds): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $path);
            if (is_file($path) && filesize($path) > 0) {
                return true;
            }
            usleep(50_000);
        }

        return false;
    }
}

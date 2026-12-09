<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Process;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Proves a detached child does not capture its parent's listening socket.
 *
 * This has to be an integration test, and it has to kill something. The defect is
 * invisible from inside either process: the spawn succeeds, the child runs correctly, the
 * server keeps serving, and every assertion one could make about any of them passes. It
 * only becomes observable once the parent is killed. At which point the port stays in
 * LISTEN owned by a dead pid, and a replacement server on that port accepts nothing
 * because the zombie socket in the surviving child swallows every connection. That is a
 * dev server that cannot restart, diagnosed 2026-08-06 after it was first misread as
 * browser keep-alive poisoning.
 *
 * So the shape is: hold a port, spawn, force-kill the holder, then ask the OS who still
 * owns the port. Two independent probes are used because they fail in opposite
 * directions, a leaked socket still accepts connections *and* blocks a rebind, and one
 * of them agreeing by accident is a lot less likely than both.
 *
 * `testTheDirectSpawnStillLeaksTheSocket` is the control, and it is not documentation: it
 * is what stops this file passing vacuously. Every probe here would report "clean" if the
 * helper never bound the port, if the child never started, or if the kill silently failed.
 * The control enters the same code with the same probes and must come out the other way,
 * so a collapse that would make the real test green shows up as the control going green
 * too.
 */
final class ListenSocketInheritanceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Long enough that the child is unambiguously still alive when the probes run. */
    private const int CHILD_SLEEP_SECONDS = 90;

    /** How long a live holder may take to get its child running on a loaded machine. */
    private const float CHILD_START_SECONDS = 60.0;

    private string $tempDir;

    /** @var list<int> Pids to reap regardless of how the test ends. */
    private array $spawned = [];

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Handle inheritance is a Windows mechanic; POSIX closes fds via ProcessUtils::shellWithFdCleanup().');
        }

        $this->tempDir = $this->createTemporaryDirectory('listen-inheritance') . '/listen-inheritance';
        if (!mkdir($this->tempDir, 0777, true) && !is_dir($this->tempDir)) {
            self::fail('Could not create temp dir: ' . $this->tempDir);
        }
    }

    /**
     * Kills the spawned children and waits for them to actually go.
     *
     * `taskkill` returns once it has asked, not once the process has gone, and a child that
     * is still alive still holds its log file open. On Windows that open handle refuses the
     * unlink, so the temporary directory survives and the leak check fails the test that
     * created it. The wait is what makes the kill mean something: without it the test passed
     * only when the child happened to die first, which a loaded machine makes unlikely.
     * The hop's cmd.exe also holds the child's own output file beside child-hop.log until it
     * exits. The holder records its
     * returned pid so teardown can reap it alongside the PHP child.
     */
    protected function tearDown(): void
    {
        if (isset($this->tempDir)) {
            $hopPid = $this->readChildPid($this->tempDir . '/hop.pid');
            if ($hopPid !== null && !in_array($hopPid, $this->spawned, true)) {
                $this->spawned[] = $hopPid;
            }
        }

        foreach ($this->spawned as $pid) {
            @exec('taskkill /PID ' . $pid . ' /T /F 2>&1', $ignored, $status);
        }

        $deadline = microtime(true) + 30.0;
        foreach ($this->spawned as $pid) {
            while ($this->isAlive($pid) && microtime(true) < $deadline) {
                usleep(50_000);
            }
        }
    }

    /** The fix. A child spawned through the hop inherits nothing, so the port dies with its owner. */
    public function testAHoppedSpawnLeavesThePortWithItsOwner(): void
    {
        $outcome = $this->runScenario('hop');

        self::assertTrue(
            $outcome['childAlive'],
            'The child did not outlive the parent, so this proves nothing about inheritance — '
            . 'a child that simply died would free the port for the wrong reason.',
        );
        self::assertFalse(
            $outcome['connectSucceeds'],
            'Something still accepts connections on the port after its owner was killed: the '
            . 'listening socket was inherited by the detached child.',
        );
        self::assertTrue(
            $outcome['replacementServes'],
            'A replacement server on the port did not receive the connection made to it, which is '
            . 'the restart failure itself: it binds, reports "started", and then serves nothing.',
        );
    }

    /**
     * The control. `proc_open` cannot avoid `bInheritHandles = TRUE`, so the direct path
     * leaks the socket, and must be seen to. If this ever passes, the probes above stopped
     * measuring anything.
     */
    public function testTheDirectSpawnStillLeaksTheSocket(): void
    {
        $outcome = $this->runScenario('direct');

        self::assertTrue($outcome['childAlive'], 'The control child must outlive the parent for the comparison to mean anything.');
        self::assertTrue(
            $outcome['connectSucceeds'],
            'The direct proc_open spawn did NOT leak the listening socket. That is not good news: '
            . 'it means this file can no longer tell a leaked socket from a clean one, and the '
            . 'test above is passing for free.',
        );
        self::assertFalse(
            $outcome['replacementServes'],
            'A replacement server received traffic even though the socket leaked, so that probe no '
            . 'longer reproduces the restart failure and the test above is passing for free.',
        );
    }

    /**
     * Holds a port in a separate process, spawns one long-lived child by `$mode`,
     * force-kills the holder, then reports what is left behind.
     *
     * @return array{childAlive: bool, connectSucceeds: bool, replacementServes: bool}
     */
    private function runScenario(string $mode): array
    {
        $port = $this->reserveFreePort();
        $marker = $this->tempDir . '/child-' . $mode . '.pid';
        $holderProcess = $this->startHolder($mode, $port, $marker);
        $holder = proc_get_status($holderProcess)['pid'];
        $this->spawned[] = $holder;

        $childPid = $this->waitForChildPid($marker, $holderProcess, sprintf('The %s scenario on port %d', $mode, $port));
        $this->spawned[] = $childPid;
        if ($mode === 'hop') {
            $this->spawned[] = $this->waitForChildPid($this->tempDir . '/hop.pid', $holderProcess, 'The hop redirect');
        }

        @exec('taskkill /PID ' . $holder . ' /F 2>&1');
        $this->waitForExit($holder);

        // The socket, if inherited, is released only when the child dies. So every probe
        // has to run while the child is provably still alive.
        $childAlive = $this->isAlive($childPid);

        return [
            'childAlive' => $childAlive,
            'connectSucceeds' => $this->canConnect($port),
            'replacementServes' => $this->replacementServerReceivesTraffic($port),
        ];
    }

    /**
     * Writes and launches the process that holds the port. It calls the real production
     * code. `DetachedProcess` under the `cli` SAPI takes the direct path, which is the
     * control; `NonInheritingSpawn` is the fix. So neither branch is a reimplementation.
     */
    /** @return resource */
    private function startHolder(string $mode, int $port, string $marker)
    {
        $childScript = $this->tempDir . '/child.php';
        file_put_contents(
            $childScript,
            '<?php file_put_contents(' . var_export($marker, true) . ', (string)getmypid()); sleep('
            . self::CHILD_SLEEP_SECONDS . ');',
        );

        $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
        $holderScript = $this->tempDir . '/holder.php';
        file_put_contents($holderScript, <<<PHP
        <?php
        require {$this->export($autoload)};
        // Point the data root at this test's temp directory. NonInheritingSpawn writes its
        // generated script under the runtime dir, and AppDataRoot scaffolds a full root the
        // first time it resolves one — so without this the test grows a `data/` directory
        // inside the worktree, which is the decoy AGENTS.md warns about: a preview server
        // finds it, opens the empty database inside it, and renders every list as blank.
        putenv('TABULARR_DATA_DIR=' . {$this->export($this->tempDir)});
        \$server = stream_socket_server('tcp://127.0.0.1:{$port}', \$errno, \$errstr);
        if (\$server === false) {
            fwrite(STDERR, 'holder could not bind: ' . \$errstr);
            exit(1);
        }
        \$command = '"' . PHP_BINARY . '" -f "' . {$this->export($childScript)} . '"';
        \$log = {$this->export($this->tempDir . '/child-' . $mode . '.log')};
        \$spawn = {$this->export($mode)} === 'hop'
            ? \App\Core\Process\NonInheritingSpawn::spawn(\$command, \$log)
            : \App\Core\Process\DetachedProcess::spawnWindows(\$command, \$log);
        if ({$this->export($mode)} === 'hop' && \$spawn->isSuccess()) {
            file_put_contents({$this->export($this->tempDir . '/hop.pid')}, (string) \$spawn->getValue());
        }
        fwrite(STDERR, \$spawn->getMessage() . PHP_EOL);
        sleep(120);
        PHP);

        $pipes = [];
        $process = proc_open(
            '"' . PHP_BINARY . '" -f "' . $holderScript . '"',
            [0 => ['file', 'NUL', 'r'], 1 => ['file', $this->tempDir . '/holder.log', 'a'], 2 => ['file', $this->tempDir . '/holder.log', 'a']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process, 'Could not start the port holder.');

        return $process;
    }

    /**
     * An ephemeral port the OS just handed out. Hard-coded ports are not usable here:
     * Windows reserves scattered ranges (8342, 8343, 8345, 8347 and 8358 were all refused
     * on a Windows 10 host), and a test that picks one of those fails for a reason unrelated to
     * what it measures.
     */
    private function reserveFreePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($probe, 'Could not reserve a free port: ' . $errstr);
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * Waits for the child's pid, and fails at once if the holder exits before it arrives.
     *
     * A holder that exits early has measured nothing, so its exit code and log are the
     * whole diagnosis. -1073740791 is 0xC0000409, which PHP's `proc_open()` raises on
     * Windows when the environment array holds a value of 32,253 characters or more. The
     * holder inherits the environment of the worker running this test.
     *
     * @param resource $holder
     */
    private function waitForChildPid(string $marker, $holder, string $scenario): int
    {
        $deadline = microtime(true) + self::CHILD_START_SECONDS;
        while (microtime(true) < $deadline) {
            $pid = $this->readChildPid($marker);
            if ($pid !== null) {
                return $pid;
            }

            $status = proc_get_status($holder);
            if (!$status['running']) {
                // A child spawned just before its holder exited still reports.
                usleep(500_000);

                return $this->readChildPid($marker) ?? self::fail(sprintf(
                    "%s never started a child: the port holder exited with code %d (0x%08X) first.\nHolder log:\n%s",
                    $scenario,
                    $status['exitcode'],
                    $status['exitcode'] & 0xFFFFFFFF,
                    $this->holderLog(),
                ));
            }

            usleep(100_000);
        }

        self::fail(sprintf(
            "%s never started a child within %.0f s, and the port holder is still running.\nHolder log:\n%s",
            $scenario,
            self::CHILD_START_SECONDS,
            $this->holderLog(),
        ));
    }

    private function readChildPid(string $marker): ?int
    {
        clearstatcache(true, $marker);
        if (!is_file($marker) || filesize($marker) === 0) {
            return null;
        }

        return (int) file_get_contents($marker);
    }

    private function holderLog(): string
    {
        return (string) @file_get_contents($this->tempDir . '/holder.log');
    }

    private function waitForExit(int $pid): void
    {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline && $this->isAlive($pid)) {
            usleep(100_000);
        }
        self::assertFalse($this->isAlive($pid), 'The port holder survived taskkill /F, so nothing was actually measured.');
    }

    private function isAlive(int $pid): bool
    {
        $output = (string) shell_exec('tasklist /FI "PID eq ' . $pid . '" /FO CSV /NH');

        return str_contains($output, '"' . $pid . '"');
    }

    /** A leaked socket still completes a TCP handshake. That is why the replacement server saw nothing. */
    private function canConnect(int $port): bool
    {
        $client = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1.5);
        if ($client === false) {
            return false;
        }
        fclose($client);

        return true;
    }

    /**
     * Starts a replacement server on the port and asks whether a connection actually
     * reaches it. This is the restart, reproduced.
     *
     * "Could it bind?" looks like the obvious question and is worthless here: PHP sets
     * `SO_REUSEADDR`, which on Windows lets a second socket bind a port that is already
     * being listened on, so the bind succeeds whether or not the socket leaked. (The
     * control test caught exactly that. The probe agreed with itself in both directions.)
     * It is also the reason the original failure was so confusing: the relaunched dev
     * server reported "started" and then served nothing, because the zombie socket in the
     * surviving child was still winning every incoming connection.
     */
    private function replacementServerReceivesTraffic(int $port): bool
    {
        $server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
        if ($server === false) {
            return false;
        }

        $client = @stream_socket_client('tcp://127.0.0.1:' . $port, $clientErrno, $clientErrstr, 1.5);
        $accepted = @stream_socket_accept($server, 2.0);

        if ($client !== false) {
            fclose($client);
        }
        if ($accepted !== false) {
            fclose($accepted);
        }
        fclose($server);

        return $accepted !== false;
    }

    private function export(string $value): string
    {
        return var_export($value, true);
    }
}

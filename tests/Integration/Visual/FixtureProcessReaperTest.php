<?php

declare(strict_types=1);

namespace Tests\Integration\Visual;

use App\Core\Diagnostics\PortListener;
use App\Core\Diagnostics\PortListenerTable;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;

/**
 * The port-freeing half of `tests/Visual/release-fixture-processes.php`, against real
 * processes and a real socket table.
 *
 * It is graded here rather than mocked because both halves of it are claims about the host,
 * not about PHP: that the app's listener table reads a port back into a pid, and that the pid's command
 * line can be read at all. A double would assert the parsing of output nobody had produced.
 *
 * Both directions are covered on purpose. A guard tested only through its refusal is half
 * tested: the run that must still DO the thing is where a too-strict predicate hides, and a
 * reaper that has quietly stopped reaping presents as `is already used` on somebody else's
 * machine weeks later. So one test kills a real `php -S`, and one proves the guard leaves a
 * listener that is not a fixture server alone, with this very test process as the listener,
 * which makes the refusal required rather than merely asserted.
 */
final class FixtureProcessReaperTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    /** @var resource|null */
    private $process = null;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/tests/Visual/release-fixture-processes.php';
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
            $this->server = null;
        }
        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running'] === true) {
                proc_terminate($this->process, 9);
            }
            proc_close($this->process);
            $this->process = null;
        }
    }

    /** A port nothing is listening on right now, found by letting the OS pick one. */
    private function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        self::assertIsResource($probe, "Could not open a probe socket: {$message}");

        $name = stream_socket_get_name($probe, false);
        self::assertIsString($name);
        fclose($probe);

        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        self::assertGreaterThan(0, $port);

        return $port;
    }

    private function waitForListener(int $port, float $seconds = 10.0): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.25);
            if (is_resource($client)) {
                fclose($client);
                return true;
            }
            usleep(100_000);
        }

        return false;
    }

    public function testItKillsAFixtureServerStillHoldingThePort(): void
    {
        $port = $this->freePort();
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // The ABSOLUTE document root is what makes this a fixture server for THIS checkout, and
        // fixture-server.mjs starts the real one the same way. With a relative `-t web` the
        // reaper cannot tell whose it is and, correctly, refuses to kill it.
        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__, 3) . '/web'],
            $descriptors,
            $pipes,
            dirname(__DIR__, 3),
        );
        self::assertIsResource($process, 'Could not start a fixture-shaped php -S.');
        $this->process = $process;
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        if (!$this->waitForListener($port)) {
            self::markTestSkipped("php -S never bound 127.0.0.1:{$port} on this host.");
        }
        $this->requireTheListenerIsReported($port);

        $lines = visual_release_port_listener($port);

        self::assertCount(1, $lines, 'Expected exactly one action on the port: ' . implode(' | ', $lines));
        self::assertStringContainsString('Released visual fixture server', $lines[0]);
        self::assertStringContainsString((string) $port, $lines[0]);

        // The kill is asynchronous. The OS reaps after the call returns, not during it.
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline && visual_listening_pids($port) !== []) {
            usleep(200_000);
        }
        self::assertSame([], visual_listening_pids($port), 'The port is still held after the reap.');
    }

    /**
     * The refusal, made real: the listener here is the PHPUnit process itself.
     *
     * If the predicate ever loosens to "a pid is listening on the port, kill it", this test
     * does not fail politely. It takes the whole run down with it, which is the correct
     * volume for a change that would let the visual fixture kill an unrelated process on a
     * developer's machine.
     */
    public function testItLeavesAListenerThatIsNotAFixtureServerAlone(): void
    {
        $port = $this->freePort();
        $server = stream_socket_server("tcp://127.0.0.1:{$port}", $code, $message);
        self::assertIsResource($server, "Could not bind 127.0.0.1:{$port}: {$message}");
        $this->server = $server;

        $this->requireTheListenerIsReported($port);

        $lines = visual_release_port_listener($port);

        self::assertCount(1, $lines, 'Expected exactly one report about the port: ' . implode(' | ', $lines));
        self::assertStringContainsString('left alone', $lines[0]);
        self::assertStringNotContainsString('Released', $lines[0]);
        self::assertContains((int) getmypid(), $this->listeningPids($port), 'The listener was killed anyway.');
    }

    /**
     * A table that could not be read kills nothing and says so, with the listener still there.
     *
     * The listener is this process, so a reaper that read the failure as "nothing is
     * listening" could not prove itself wrong by killing it. The line is what tells.
     */
    public function testAnUnreadableTableKillsNothing(): void
    {
        $port = $this->freePort();
        $server = stream_socket_server("tcp://127.0.0.1:{$port}", $code, $message);
        self::assertIsResource($server, "Could not bind 127.0.0.1:{$port}: {$message}");
        $this->server = $server;
        $unreadable = new class implements PortListenerTable {
            /** @return Result<list<PortListener>> */
            public function listenersOn(int $port): Result
            {
                return Result::commandFailure('the table changed while it was read');
            }
        };

        $lines = visual_release_port_listener($port, $unreadable);

        self::assertSame(["Port {$port} could not be checked, so nothing was killed: the table changed while it was read"], $lines);
        self::assertContains((int) getmypid(), $this->listeningPids($port));
    }

    /**
     * The pids the host reports on `$port`, failing the test when the table cannot be read.
     *
     * @return list<int>
     */
    private function listeningPids(int $port): array
    {
        $pids = visual_listening_pids($port);
        self::assertNotNull($pids, "The host's listener table could not be read for port {$port}.");

        return $pids;
    }

    private function requireTheListenerIsReported(int $port): void
    {
        if ($this->listeningPids($port) === []) {
            self::markTestSkipped("This host reports nothing listening on {$port}, which a listener holds.");
        }
    }

    /**
     * The refusal that matters most, and the one no amount of care in the reaper's own tree
     * can produce by accident: a fixture server belonging to ANOTHER checkout.
     *
     * This repository is worked in a dozen worktrees at once. Two of them running the visual
     * suite together shared port 8833, and then this reaper, which runs from
     * `pretest:visual`, before the second run has started anything. Would have killed the first
     * run's server out from under it, mid-run, leaving a green suite and an inexplicable one.
     * Ports are derived per checkout now so the two rarely meet at all; this is what holds when
     * they do.
     *
     * The stand-in is a `php -S` whose document root is the system temp: same image, same `-S`,
     * same port, different tree.
     */
    public function testItLeavesAnotherCheckoutsFixtureServerAlone(): void
    {
        $port = $this->freePort();
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', sys_get_temp_dir()],
            $descriptors,
            $pipes,
            sys_get_temp_dir(),
        );
        self::assertIsResource($process, 'Could not start a stand-in for another checkout.');
        $this->process = $process;
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        if (!$this->waitForListener($port)) {
            self::markTestSkipped("php -S never bound 127.0.0.1:{$port} on this host.");
        }
        $this->requireTheListenerIsReported($port);

        $lines = visual_release_port_listener($port);

        self::assertCount(1, $lines, 'Expected exactly one report: ' . implode(' | ', $lines));
        self::assertStringContainsString('another checkout', $lines[0]);
        self::assertNotSame([], $this->listeningPids($port), 'Another checkout\'s server was killed.');
    }

    /** A pid nothing owns answers nothing, rather than an empty string that reads as a match. */
    public function testAnUnknownPidHasNoCommandLine(): void
    {
        // Above every plausible live pid on both hosts this runs on, and below the 32-bit
        // ceiling that would make the query itself invalid.
        self::assertNull(visual_process_command_line(2_000_000_000));
    }

    public function testThisProcessCommandLineIsReadable(): void
    {
        $commandLine = visual_process_command_line((int) getmypid());

        self::assertIsString($commandLine, 'The host would not report a command line for this very process.');
        self::assertStringContainsStringIgnoringCase('php', $commandLine);
    }
}

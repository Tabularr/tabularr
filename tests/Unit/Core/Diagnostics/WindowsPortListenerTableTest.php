<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\IpHelperTcpListeners;
use App\Core\Diagnostics\ProcessImagePath;
use App\Core\Diagnostics\WindowsPortListenerTable;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;
use Tests\Support\Runtime\FakeCommandOutputReader;
use Tests\Support\Runtime\SingleUseTasklistReader;

/**
 * The `netstat -ano -p TCP` fallback and its parser, driven from captured output.
 *
 * Captured rather than live on purpose. The rows that matter most here are ones this or
 * any other single machine may simply not have while the suite runs. An IPv6 listener, a
 * pid-0 system reservation, a non-English state column. And a parser exercised only
 * against whatever happened to be listening is a parser with no pinned behavior at all.
 * The plain IPv4 rows below are real output from a Windows host; the rest are documented
 * `netstat` shapes, which is the point: they are the ones a Windows host cannot supply.
 */
final class WindowsPortListenerTableTest extends TestCase
{
    public function testEnglishBlockingStatesAreAcceptedEvenWhenThePeerIsNotZero(): void
    {
        $output = "TCP 127.0.0.1:7676 127.0.0.1:9 listening 812\n"
            . "TCP 127.0.0.1:7676 127.0.0.1:9 bound 813\n";
        $listeners = $this->table(new FakeCommandOutputReader([]))->parse($output, 7676);

        self::assertSame([812, 813], array_map(static fn($listener): int => $listener->pid, $listeners));
    }

    public function testTasklistWhitespaceDoesNotHideTheImageName(): void
    {
        $reader = new FakeCommandOutputReader([
            'netstat' => Result::successWithString("TCP 127.0.0.1:7676 0.0.0.0:0 LISTENING 812\n"),
            'tasklist' => Result::successWithString(" \t\"php.exe\",\"812\"\r\n"),
        ]);
        $result = $this->table($reader)->listenersOn(7676);

        self::assertTrue($result->isSuccess());
        self::assertSame('php.exe', $result->getValue()[0]->processName);
    }

    /** Real `netstat -ano -p TCP` output from a Windows host, header included. */
    private const string REAL_OUTPUT = <<<'TXT'

    Active Connections

      Proto  Local Address          Foreign Address        State           PID
      TCP    0.0.0.0:135            0.0.0.0:0              LISTENING       1560
      TCP    0.0.0.0:445            0.0.0.0:0              LISTENING       4
      TCP    0.0.0.0:8321           0.0.0.0:0              LISTENING       28148
      TCP    127.0.0.1:6047         127.0.0.1:8321         FIN_WAIT_2      29948
      TCP    127.0.0.1:8321         127.0.0.1:6047         CLOSE_WAIT      28148

    TXT;

    protected function setUp(): void
    {
        // Every answer here comes from netstat, the reader used where FFI cannot reach iphlpapi.
        IpHelperTcpListenersTest::setBinding(false);
    }

    protected function tearDown(): void
    {
        IpHelperTcpListenersTest::setBinding(null);
    }

    /**
     * A table that takes every name from tasklist and asks this computer about no process, because a
     * fixture's pid, such as 28148, can be a real process on the computer that runs the suite, whose
     * path would stand in place of the name the fixture gives. A landing failed so when a php.exe
     * held pid 28148.
     */
    private function table(CommandOutputReader $reader, bool $asksForBoundSockets = false): WindowsPortListenerTable
    {
        return new WindowsPortListenerTable($reader, new IpHelperTcpListeners(), $asksForBoundSockets, new ProcessImagePath(HostPlatform::MacOs));
    }

    /** The pid of this very process stands for a fixture's pid that a real process holds. */
    public function testAFixturesPidIsNeverLookedUpOnTheComputerThatRunsTheTests(): void
    {
        $pid = getmypid();
        $reader = new FakeCommandOutputReader([
            'netstat' => Result::successWithString("TCP 127.0.0.1:7676 0.0.0.0:0 LISTENING {$pid}\n"),
            'tasklist' => Result::successWithString("\"fixture.exe\",\"{$pid}\"\r\n"),
        ]);

        self::assertSame("fixture.exe (pid {$pid})", $this->table($reader)->listenersOn(7676)->getValue()[0]->program());
    }

    /** The table netstat prints when the TCP table changed while it read it, measured with exit 0. */
    private const string EMPTY_TABLE = "\r\nActive Connections\r\n\r\n  Proto  Local Address          Foreign Address        State           PID\r\n";

    public function testATableWithNoRowsIsUnreadableRatherThanFree(): void
    {
        $reader = new FakeCommandOutputReader(['netstat' => Result::successWithString(self::EMPTY_TABLE)]);
        $result = $this->table($reader)->listenersOn(7676);

        self::assertTrue($result->isFailure(), 'A header with no rows must not read as a free port.');
        self::assertStringContainsString('no listening socket at all', $result->getMessage());
    }

    /** The other shape a changing table took under `-q`: bound rows kept and every listener lost. */
    public function testATableWithOnlyBoundRowsIsUnreadableRatherThanFree(): void
    {
        $output = self::EMPTY_TABLE
            . "  TCP    0.0.0.0:65493          0.0.0.0:0              BOUND           92012\r\n"
            . "  TCP    0.0.0.0:65494          0.0.0.0:0              BOUND           92012\r\n";
        $reader = new FakeCommandOutputReader(['netstat' => Result::successWithString($output)]);

        self::assertTrue($this->table($reader)->listenersOn(7676)->isFailure());
    }

    public function testATableWithRowsButNoneOnThePortIsFree(): void
    {
        $reader = new FakeCommandOutputReader(['netstat' => Result::successWithString(self::REAL_OUTPUT)]);
        $result = $this->table($reader)->listenersOn(7676);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testThePortCheckReportsABoundSocketIphlpapiDoesNotList(): void
    {
        $port = $this->portIphlpapiFindsFree();
        $reader = new FakeCommandOutputReader([
            'netstat' => Result::successWithString(self::REAL_OUTPUT . "  TCP    0.0.0.0:{$port}        0.0.0.0:0              BOUND           812\r\n"),
            'tasklist' => Result::successWithString("\"php.exe\",\"812\"\r\n"),
        ]);
        $result = $this->table($reader, true)->listenersOn($port);

        self::assertTrue($result->isSuccess());
        self::assertSame([812], array_map(static fn($listener): int => $listener->pid, $result->getValue()));
    }

    /** `netstat -p TCP` lists IPv4 alone, and a socket bound to `[::]` refuses the server as well. */
    public function testABoundIpv6SocketIsReported(): void
    {
        $port = $this->portIphlpapiFindsFree();
        $reader = new FakeCommandOutputReader([
            'netstat TCP' => Result::successWithString(self::REAL_OUTPUT),
            'netstat TCPv6' => Result::successWithString("  TCP    [::]:{$port}             [::]:0                 BOUND           4320\r\n"),
            'tasklist' => Result::successWithString("\"php.exe\",\"4320\"\r\n"),
        ]);
        $result = $this->table($reader, true)->listenersOn($port);

        self::assertTrue($result->isSuccess());
        self::assertSame([['[::]', 4320]], array_map(static fn($listener): array => [$listener->address, $listener->pid], $result->getValue()));
    }

    /** With no FFI, an IPv6 listener is in the second read alone, and a Windows without IPv6 has no such row. */
    public function testTheFallbackReadsIpv6Too(): void
    {
        $reader = new FakeCommandOutputReader([
            'netstat TCP' => Result::successWithString(self::REAL_OUTPUT),
            'netstat TCPv6' => Result::successWithString("  TCP    [::1]:7676             [::]:0                 LISTENING       4320\r\n"),
            'tasklist' => Result::successWithString("\"php.exe\",\"4320\"\r\n"),
        ]);
        $held = $this->table($reader)->listenersOn(7676);
        $without = $this->table(new FakeCommandOutputReader([
            'netstat TCP' => Result::successWithString(self::REAL_OUTPUT),
            'netstat TCPv6' => Result::successWithString(self::EMPTY_TABLE),
        ]))->listenersOn(7676);

        self::assertTrue($held->isSuccess());
        self::assertSame(['[::1]'], array_map(static fn($listener): string => $listener->address, $held->getValue()));
        self::assertTrue($without->isSuccess());
        self::assertSame([], $without->getValue());
    }

    /** That read can only miss a bound socket, so one that fails leaves the port free, as netstat alone did. */
    public function testAFailedBoundSocketReadLeavesThePortFree(): void
    {
        $port = $this->portIphlpapiFindsFree();
        $reader = new FakeCommandOutputReader(['netstat' => Result::commandFailure('"netstat" exited with status 1.')]);
        $result = $this->table($reader, true)->listenersOn($port);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    /** A caller that reads the table for a pid pays for no netstat read. */
    public function testAPidLookupDoesNotAskNetstat(): void
    {
        $port = $this->portIphlpapiFindsFree();
        $reader = new FakeCommandOutputReader([]);
        $result = $this->table($reader)->listenersOn($port);

        self::assertTrue($result->isSuccess());
        self::assertSame([[], []], [$result->getValue(), $reader->commands]);
    }

    /** A port closed again, which a live iphlpapi read reports free. */
    private function portIphlpapiFindsFree(): int
    {
        if (DIRECTORY_SEPARATOR !== '\\' || !extension_loaded('ffi')) {
            self::markTestSkipped('iphlpapi is read through FFI on Windows only.');
        }
        IpHelperTcpListenersTest::setBinding(null);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    public function testAFailedNetstatIsUnreadable(): void
    {
        $reader = new FakeCommandOutputReader(['netstat' => Result::commandFailure('"netstat" exited with status 1.')]);

        self::assertTrue($this->table($reader)->listenersOn(7676)->isFailure());
    }

    public function testFindsTheListenerAndIgnoresConnectionsOnTheSamePort(): void
    {
        $listeners = $this->table(new FakeCommandOutputReader([]))->parse(self::REAL_OUTPUT, 8321);

        self::assertCount(1, $listeners, 'FIN_WAIT_2/CLOSE_WAIT rows on port 8321 are not listeners.');
        self::assertSame('0.0.0.0', $listeners[0]->address);
        self::assertSame(8321, $listeners[0]->port);
        self::assertSame(28148, $listeners[0]->pid);
    }

    public function testReportsNothingForAFreePort(): void
    {
        self::assertSame([], $this->table(new FakeCommandOutputReader([]))->parse(self::REAL_OUTPUT, 7676));
    }

    public function testReportsABoundPortBeforeAnotherProcessCanListen(): void
    {
        $output = "  TCP    0.0.0.0:2019           0.0.0.0:0              BOUND           6424\n";

        $listeners = $this->table(new FakeCommandOutputReader([]))->parse($output, 2019);

        self::assertCount(1, $listeners);
        self::assertSame(6424, $listeners[0]->pid);
    }

    /**
     * A port number must match exactly, not as a substring.
     *
     * `strpos($line, ':832')` would happily find 8321 while looking for 832. The kind of
     * near-miss that makes a check report a clash the user cannot find.
     */
    public function testDoesNotMatchAPortByPrefix(): void
    {
        self::assertSame([], $this->table(new FakeCommandOutputReader([]))->parse(self::REAL_OUTPUT, 832));
        self::assertSame([], $this->table(new FakeCommandOutputReader([]))->parse(self::REAL_OUTPUT, 83211));
    }

    /**
     * IPv6 rows: the address is bracketed and full of colons, so splitting at the FIRST
     * colon (or trusting parse_url, which hands back the brackets) loses the port.
     */
    public function testParsesIpv6Listeners(): void
    {
        $output = <<<'TXT'
          TCP    [::]:7676              [::]:0                 LISTENING       900
          TCP    [::1]:7676             [::]:0                 LISTENING       901
          TCP    [fe80::1%12]:7676      [::]:0                 LISTENING       902
        TXT;

        $listeners = $this->table(new FakeCommandOutputReader([]))->parse($output, 7676);

        self::assertSame(
            ['[::]', '[::1]', '[fe80::1%12]'],
            array_map(static fn($listener): string => $listener->address, $listeners),
        );
        self::assertSame([900, 901, 902], array_map(static fn($listener): int => $listener->pid, $listeners));
    }

    /**
     *  The state column is localized; the foreign address is not.
     *
     * On a German Windows this column reads `ABHOEREN`, on a French one `A L'ECOUTE`. A
     * parser keyed on the English word finds zero listeners there and reports every port
     * free. The exact direction of wrongness this whole check exists to avoid. What is
     * never localized is that a listening socket has no peer.
     */
    public function testFindsListenersWhenTheStateColumnIsNotInEnglish(): void
    {
        $output = "  TCP    0.0.0.0:7676           0.0.0.0:0              ABHOEREN        1234\n";

        $listeners = $this->table(new FakeCommandOutputReader([]))->parse($output, 7676);

        self::assertCount(1, $listeners);
        self::assertSame(1234, $listeners[0]->pid);
    }

    /** A localized non-listening row must still be rejected: it has a real peer. */
    public function testIgnoresANonEnglishConnectionRow(): void
    {
        $output = "  TCP    127.0.0.1:7676         127.0.0.1:5511         HERGESTELLT     1234\n";

        self::assertSame([], $this->table(new FakeCommandOutputReader([]))->parse($output, 7676));
    }

    public function testIgnoresGarbageAndShortLines(): void
    {
        $output = "\r\nActive Connections\r\n  Proto  Local Address\r\n  UDP    0.0.0.0:7676  *:*\r\n  TCP\r\n";

        self::assertSame([], $this->table(new FakeCommandOutputReader([]))->parse($output, 7676));
    }

    public function testResolvesTheImageNameThroughTasklist(): void
    {
        $reader = new FakeCommandOutputReader([
            'netstat' => Result::successWithString(self::REAL_OUTPUT),
            'tasklist' => Result::successWithString("\"frankenphp.exe\",\"28148\",\"Services\",\"0\",\"180,204 K\"\r\n"),
        ]);

        $result = $this->table($reader)->listenersOn(8321);

        self::assertTrue($result->isSuccess());
        self::assertSame('frankenphp.exe', $result->getValue()[0]->processName);
        self::assertSame(
            'frankenphp.exe (pid 28148)',
            $result->getValue()[0]->program(),
        );
    }

    /**
     * A denied or empty `tasklist` costs the name, never the finding: the pid and address
     * are what an operator acts on, and an unresolved name is rendered rather than hidden.
     */
    public function testStillReportsTheListenerWhenTheImageNameCannotBeResolved(): void
    {
        $reader = new FakeCommandOutputReader([
            'netstat' => Result::successWithString(self::REAL_OUTPUT),
            'tasklist' => Result::commandFailure('access denied'),
        ]);

        $result = $this->table($reader)->listenersOn(8321);

        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getValue()[0]->processName);
        self::assertSame('a program the system does not name (pid 28148)', $result->getValue()[0]->program());
    }

    /** `tasklist` answers a no-match with an INFO sentence, not with CSV. */
    public function testIgnoresTasklistsNoMatchSentence(): void
    {
        $reader = new FakeCommandOutputReader([
            'netstat' => Result::successWithString(self::REAL_OUTPUT),
            'tasklist' => Result::successWithString("INFO: No tasks are running which match the specified criteria.\r\n"),
        ]);

        $result = $this->table($reader)->listenersOn(8321);

        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getValue()[0]->processName);
    }

    /**
     *  A failed read is a failure, never an empty list.
     *
     * "I could not ask the host" rendered as "nothing is listening" would let this check
     * silently stop working and report every port free forever. See CODING_STANDARDS,
     * "a gate that scans nothing reports clean".
     */
    public function testAFailedReadIsAFailureNotAFreePort(): void
    {
        $reader = new FakeCommandOutputReader(['netstat' => Result::commandFailure('netstat is not recognized')]);

        $result = $this->table($reader)->listenersOn(7676);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('netstat is not recognized', $result->getMessage());
    }

    /**
     * A dual-stack server is two rows owned by one process, and must cost one lookup.
     *
     * The stub answers `tasklist` exactly once and fails every call after that, so a
     * per-row lookup would leave the second listener nameless, which is what makes this
     * an assertion about the spawn count rather than about the names.
     */
    public function testResolvesTheImageNameOncePerPidNotOncePerRow(): void
    {
        $output = <<<'TXT'
          TCP    0.0.0.0:7676           0.0.0.0:0              LISTENING       812
          TCP    [::]:7676              [::]:0                 LISTENING       812
        TXT;

        $reader = new SingleUseTasklistReader(
            Result::successWithString($output),
            Result::successWithString("\"frankenphp.exe\",\"812\",\"Services\",\"0\",\"180,204 K\"\r\n"),
        );

        $result = $this->table($reader)->listenersOn(7676);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            ['frankenphp.exe', 'frankenphp.exe'],
            array_map(static fn($listener): string => $listener->processName, $result->getValue()),
        );
        self::assertSame(1, $reader->tasklistCalls, 'One pid is one lookup, however many rows it owns.');
    }

    /** pid 0 is a real Windows answer (System / HTTP.sys), and must read as one. */
    public function testDescribesAPidZeroSystemReservation(): void
    {
        $reader = new FakeCommandOutputReader([
            'netstat' => Result::successWithString("  TCP    0.0.0.0:7676           0.0.0.0:0              LISTENING       0\n"),
        ]);

        $result = $this->table($reader)->listenersOn(7676);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue()[0]->pid);
        self::assertSame('Windows itself, which reserves the port', $result->getValue()[0]->program());
    }

    /**
     * `tasklist` is asked for ONE pid, and the filter has to be spelled the way it
     * expects.
     *
     * A mangled filter is the worst possible failure here, because it is not a failure:
     * `tasklist` with an unusable `/FI` prints the entire process table and exits 0, so
     * the first row parses cleanly and this reports whichever process Windows listed
     * first. Beside the pid the operator is about to kill.
     */
    public function testTasklistIsAskedForExactlyTheOwningPid(): void
    {
        $reader = new FakeCommandOutputReader([
            'netstat' => Result::successWithString("  TCP    0.0.0.0:7676           0.0.0.0:0              LISTENING       812\n"),
            'tasklist' => Result::successWithString("\"frankenphp.exe\",\"812\",\"Services\",\"0\",\"180,204 K\"\r\n"),
        ]);

        $result = $this->table($reader)->listenersOn(7676);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            [
                ['netstat', '-q', '-ano', '-p', 'TCP'],
                ['tasklist', '/FI', 'PID eq 812', '/FO', 'CSV', '/NH'],
            ],
            $reader->commands,
        );
    }

    /**
     * A pid of 0 is answered without asking Windows.
     *
     * pid 0 is System / HTTP.sys, and `tasklist /FI "PID eq 0"` matches nothing. So the
     * guard saves a process spawn per such row and, more to the point, keeps the report
     * honest: the name is unresolvable, not merely missing from one query's output.
     */
    public function testAPidZeroReservationIsNotLookedUp(): void
    {
        $reader = new FakeCommandOutputReader([
            'netstat' => Result::successWithString("  TCP    0.0.0.0:7676           0.0.0.0:0              LISTENING       0\n"),
        ]);

        $result = $this->table($reader)->listenersOn(7676);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['netstat', '-q', '-ano', '-p', 'TCP']], $reader->commands);
    }

    /**
     * An address column that is only a port is not an address.
     *
     * Both halves have to be there: a row that split into an empty address and a real
     * port would be reported as a listener at "" on the port the user asked about.
     * a clash with nothing they could go and look at.
     */
    public function testAnAddressColumnWithNoAddressIsNotAListener(): void
    {
        $output = "  TCP    :7676                  0.0.0.0:0              LISTENING       1234\n";

        self::assertSame([], $this->table(new FakeCommandOutputReader([]))->parse($output, 7676));
    }
}

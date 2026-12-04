<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Diagnostics;

use App\Core\Diagnostics\PortListenerTableFactory;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Core\Diagnostics\IpHelperTcpListenersTest;

/**
 * Asks the real host about a port this process is really holding.
 *
 * The unit tests pin the parsers against captured output, which is what makes them work on
 * every machine, but captured output is a snapshot, and `netstat`/`ss` can change their
 * column layout under a Windows or distro upgrade. This is the test that would notice: it
 * opens a listener, asks the host, and requires the host to point back at this very
 * process.
 *
 * It is also the test that proves the design's central claim end to end. A bind probe
 * cannot do this job on Windows. PHP binds a port that is demonstrably held, because
 * `SO_REUSEADDR` there means "take it" (measurements in
 * {@see \App\Core\Diagnostics\PortListenerTable}). So if this ever passes while the
 * implementation is a bind probe, the implementation is wrong and the test is lying.
 */
final class PortListenerTableRealHostTest extends TestCase
{
    protected function tearDown(): void
    {
        IpHelperTcpListenersTest::setBinding(null);
    }

    public function testTheHostReportsAListenerThisProcessIsHolding(): void
    {
        $this->assertTheHostReportsAListenerThisProcessIsHolding();
    }

    /** The same answer from `netstat`, which Windows reads where FFI cannot reach iphlpapi. */
    public function testTheNetstatFallbackReportsAListenerThisProcessIsHolding(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('The netstat fallback is the Windows table.');
        }
        IpHelperTcpListenersTest::setBinding(false);

        $this->assertTheHostReportsAListenerThisProcessIsHolding();
    }

    /**
     * A socket bound to a port and never listening blocks the server's bind, and only the
     * port check is told about it, through its extra `netstat` read.
     */
    public function testThePortCheckSeesASocketBoundAndNotListening(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\' || !extension_loaded('ffi')) {
            self::markTestSkipped('The socket is bound through ws2_32 over FFI on Windows.');
        }
        [$winsock, $socket, $port] = self::bindWithoutListening();

        try {
            $check = (new PortListenerTableFactory())->forPortCheck()->listenersOn($port);
            $lookup = (new PortListenerTableFactory())->forThisHost()->listenersOn($port);
        } finally {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindWithoutListening())
            $winsock->closesocket($socket);
        }

        self::assertTrue($check->isSuccess() && $lookup->isSuccess());
        self::assertContains(getmypid(), array_map(static fn($listener): int => $listener->pid, $check->getValue()));
        self::assertSame([], $lookup->getValue(), 'A pid lookup reads iphlpapi alone, which lists no bound socket.');
    }

    /**
     * A TCP socket bound to a free loopback port, with no listen() after it.
     *
     * @return array{\FFI, int, int}
     */
    private static function bindWithoutListening(): array
    {
        $winsock = \FFI::cdef(
            'typedef struct { short family; unsigned short port; unsigned int address; char zero[8]; } SOCKADDR_IN;
             typedef struct { unsigned short version; unsigned short highVersion; unsigned short maxSockets; unsigned short maxUdp; char *vendor; char description[257]; char status[129]; } WSADATA;
             int WSAStartup(unsigned short version, WSADATA *data);
             uintptr_t socket(int family, int type, int protocol);
             int bind(uintptr_t socket, SOCKADDR_IN *address, int length);
             int getsockname(uintptr_t socket, SOCKADDR_IN *address, int *length);
             int closesocket(uintptr_t socket);',
            'ws2_32.dll',
        );
        $data = $winsock->new('WSADATA');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        $winsock->WSAStartup(0x0202, \FFI::addr($data));
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        $socket = $winsock->socket(2, 1, 6);
        $address = $winsock->new('SOCKADDR_IN');
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $address->family = 2;
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $address->address = 0x0100007F;
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        self::assertSame(0, $winsock->bind($socket, \FFI::addr($address), \FFI::sizeof($address)), 'The socket did not bind.');
        $length = $winsock->new('int');
        // @phpstan-ignore property.notFound (a scalar FFI\CData exposes its value as cdata)
        $length->cdata = \FFI::sizeof($address);
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        $winsock->getsockname($socket, \FFI::addr($address), \FFI::addr($length));
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $stored = $address->port;
        self::assertIsInt($stored);
        self::assertIsInt($socket);

        return [$winsock, $socket, (($stored & 0xFF) << 8) | ($stored >> 8)];
    }

    private function assertTheHostReportsAListenerThisProcessIsHolding(): void
    {
        // Port 0 lets the OS pick a free one, so this can never collide with something
        // real on the machine running the suite.
        $errorNumber = 0;
        $errorString = '';
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorString);
        if ($socket === false) {
            self::markTestSkipped("Could not open a local listener to test against: [{$errorNumber}] {$errorString}");
        }

        $name = stream_socket_get_name($socket, false);
        self::assertIsString($name, 'A freshly opened server socket must have a local name.');
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        self::assertGreaterThan(0, $port);

        try {
            $result = (new PortListenerTableFactory())->forThisHost()->listenersOn($port);

            if ($result->isFailure()) {
                // `netstat` on Windows and `ss` on POSIX are the two commands this rests
                // on. Neither being present is a real environment answer, not a code
                // failure - and skipping SAYS so rather than passing quietly.
                self::markTestSkipped('The host TCP listener table could not be read: ' . $result->getMessage());
            }

            $listeners = $result->getValue();
            self::assertNotSame([], $listeners, "The host reported nothing listening on {$port}, which this process is holding.");

            $pids = array_map(static fn($listener): int => $listener->pid, $listeners);
            self::assertContains(
                getmypid(),
                $pids,
                'The listener on this port belongs to this process; the host table must say so.',
            );

            foreach ($listeners as $listener) {
                self::assertSame($port, $listener->port);
            }
        } finally {
            fclose($socket);
        }
    }

    /**
     * The complementary half: a port nobody holds must come back empty.
     *
     * Without this, a table that returned "everything, always" would pass the test above.
     */
    public function testAPortNothingHoldsComesBackEmpty(): void
    {
        $errorNumber = 0;
        $errorString = '';
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorString);
        if ($socket === false) {
            self::markTestSkipped("Could not open a local listener to pick a port: [{$errorNumber}] {$errorString}");
        }
        $name = stream_socket_get_name($socket, false);
        self::assertIsString($name);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        // Close it again, so the port that was just demonstrably in use now is not. The
        // socket is gone before the question is asked, which is exactly the transition the
        // start-up check has to see correctly.
        fclose($socket);

        $result = (new PortListenerTableFactory())->forThisHost()->listenersOn($port);
        if ($result->isFailure()) {
            self::markTestSkipped('The host TCP listener table could not be read: ' . $result->getMessage());
        }

        self::assertSame([], $result->getValue(), "Port {$port} was released before asking, so nothing should hold it.");
    }
}

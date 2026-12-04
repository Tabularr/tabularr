<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\PortHolder;
use App\Core\Net\PortSocket;
use App\Core\Net\PortSocketTable;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;

final class PortHolderTest extends TestCase
{
    private const int PORT = 7676;

    private const int CLIENT = 50123;

    private const int SERVER = 100;

    private const int OTHER = 200;

    /** @param list<PortSocket>|null $sockets */
    private static function table(?array $sockets): PortSocketTable
    {
        return new class ($sockets, self::SERVER) implements PortSocketTable {
            /** @param list<PortSocket>|null $sockets */
            public function __construct(private readonly ?array $sockets, private readonly int $server) {}

            public function onPort(int $port): ?array
            {
                return $this->sockets;
            }

            public function isServer(int $owner): bool
            {
                return $owner === $this->server;
            }
        };
    }

    private static function listener(string $address, int $owner): PortSocket
    {
        return new PortSocket(true, $address, self::PORT, '', 0, $owner);
    }

    private static function end(int $owner, string $address = '127.0.0.1', int $client = self::CLIENT): PortSocket
    {
        return new PortSocket(false, $address, self::PORT, $address, $client, $owner);
    }

    public function testTheServersOwnListenerAndConnectionAreTheServer(): void
    {
        $holder = new PortHolder(self::table([self::listener('::', self::SERVER), self::end(self::SERVER, '::ffff:127.0.0.1')]));

        self::assertTrue($holder->serves(self::PORT, self::CLIENT));
    }

    public function testAnotherProgramHoldingThePortInTheGapIsNotTheServer(): void
    {
        $holder = new PortHolder(self::table([self::listener('127.0.0.1', self::OTHER), self::end(self::OTHER)]));

        self::assertFalse($holder->serves(self::PORT, self::CLIENT));
    }

    public function testAnotherProgramBesideTheServerOnTheSamePortIsRefused(): void
    {
        $sockets = [self::listener('::', self::SERVER), self::listener('127.0.0.1', self::OTHER), self::end(self::SERVER)];

        self::assertFalse((new PortHolder(self::table($sockets)))->serves(self::PORT, self::CLIENT));
    }

    public function testAConnectionAcceptedByAProgramThatClosedItsListenerIsRefused(): void
    {
        $sockets = [self::listener('::', self::SERVER), self::end(self::OTHER)];

        self::assertFalse((new PortHolder(self::table($sockets)))->serves(self::PORT, self::CLIENT));
    }

    public function testNoListenerOrNoServerSideIsNoAnswer(): void
    {
        self::assertFalse((new PortHolder(self::table([self::end(self::SERVER)])))->serves(self::PORT, self::CLIENT));
        self::assertFalse((new PortHolder(self::table([self::listener('::', self::SERVER)])))->serves(self::PORT, self::CLIENT));
        self::assertFalse((new PortHolder(self::table([self::listener('::', self::SERVER), self::end(self::SERVER, '127.0.0.1', self::CLIENT + 1)])))->serves(self::PORT, self::CLIENT));
    }

    public function testAConnectionFromAnotherMachineOnTheSameClientPortIsNotTheOneJudged(): void
    {
        $sockets = [self::listener('::', self::SERVER), self::end(self::SERVER), new PortSocket(false, '192.0.2.5', self::PORT, '192.0.2.9', self::CLIENT, self::OTHER)];

        self::assertTrue((new PortHolder(self::table($sockets)))->serves(self::PORT, self::CLIENT));
    }

    public function testATableThatCannotBeReadRefuses(): void
    {
        self::assertFalse((new PortHolder(self::table(null)))->serves(self::PORT, self::CLIENT));
    }

    public function testTheRefusalNamesThePortAnotherProgramHolds(): void
    {
        $holder = new PortHolder(self::table([self::listener('127.0.0.1', self::OTHER), self::end(self::OTHER)]));

        self::assertSame('Another program holds port 7676 on this computer, so nothing was sent to it.', $holder->refusal('127.0.0.1', self::PORT, self::CLIENT));
        self::assertSame('Another program holds port 7676 on this computer, so nothing was sent to it.', $holder->refusal('::1', self::PORT, self::CLIENT));
    }

    /** The system cannot say who answers a connection that leaves this computer, so it is not judged. */
    public function testAConnectionThatLeavesThisComputerIsNotRefused(): void
    {
        $holder = new PortHolder(self::table([self::listener('127.0.0.1', self::OTHER), self::end(self::OTHER)]));

        self::assertNull($holder->refusal('192.0.2.5', self::PORT, self::CLIENT));
    }

    public function testTheServerHoldingThePortIsNoRefusal(): void
    {
        $holder = new PortHolder(self::table([self::listener('::', self::SERVER), self::end(self::SERVER)]));

        self::assertNull($holder->refusal('127.0.0.1', self::PORT, self::CLIENT));
    }

    public function testNoTableTrustsEveryConnection(): void
    {
        self::assertTrue((new PortHolder(null))->serves(self::PORT, self::CLIENT));
    }

    /** This process's own listener and connection, read from the real table of this host. */
    public function testThisProcessesOwnLoopbackServerIsTheServerOnThisHost(): void
    {
        $table = PortHolder::tableForThisHost();
        if (HostPlatform::current() === HostPlatform::Other) {
            self::markTestSkipped('This host has no socket table the Server asks.');
        }
        if (HostPlatform::current()->isWindows() && (!extension_loaded('ffi') || !in_array(ini_get('ffi.enable'), ['1', 'preload'], true) || PHP_SAPI !== 'cli')) {
            self::markTestSkipped('FFI is not enabled here.');
        }

        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertNotFalse($server, $error ?? '');
        $address = (string) stream_socket_get_name($server, false);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        $client = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 2);
        self::assertNotFalse($client, $error ?? '');
        $local = (string) stream_socket_get_name($client, false);
        $clientPort = (int) substr($local, (int) strrpos($local, ':') + 1);

        try {
            self::assertTrue((new PortHolder($table))->serves($port, $clientPort));
            self::assertFalse((new PortHolder($table))->serves($port, $clientPort === 65535 ? 1 : $clientPort + 1));
        } finally {
            fclose($client);
            fclose($server);
        }
    }
}

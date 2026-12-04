<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\LibprocPortSocketTable;
use App\Core\Net\LsofPortSocketTable;
use App\Core\Net\PortHolder;
use App\Core\Net\PortSocket;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;

final class LibprocPortSocketTableTest extends TestCase
{
    /**
     * `struct socket_fdinfo` as `proc_pidfdinfo` filled it on macOS 27 for arm64 on 2026-12-03,
     * which the desktop window's own test reads too: the Server's listeners on 127.0.0.1:7676 and
     * [::1]:7676, a connection from 127.0.0.1:56143, and the Server's side of it.
     *
     * @return array<string, string>
     */
    private static function captured(): array
    {
        $text = (string) file_get_contents(dirname(__DIR__, 4) . '/desktop/src/listener_macos_sockets.txt');
        $lines = array_values(array_filter(
            preg_split('/\R/', $text) ?: [],
            static fn(string $line): bool => $line !== '' && !str_starts_with($line, '#'),
        ));
        $sockets = [];
        for ($index = 0; $index + 1 < count($lines); $index += 2) {
            $sockets[$lines[$index]] = (string) hex2bin($lines[$index + 1]);
        }
        self::assertCount(4, $sockets);

        return $sockets;
    }

    /** @return list<PortSocket> */
    private static function onPort(int $port): array
    {
        $sockets = [];
        foreach (self::captured() as $info) {
            $socket = LibprocPortSocketTable::socket($info, 501);
            if ($socket !== null && $socket->localPort === $port) {
                $sockets[] = $socket;
            }
        }

        return $sockets;
    }

    public function testEachSocketIsReadFromTheKernelsDescriptionOfIt(): void
    {
        $read = array_map(
            static fn(string $info): ?array => ($socket = LibprocPortSocketTable::socket($info, 501)) === null ? null : [
                $socket->listening, $socket->localAddress, $socket->localPort, $socket->remoteAddress, $socket->remotePort, $socket->owner,
            ],
            self::captured(),
        );

        self::assertSame([
            "the Server's listener on 127.0.0.1:7676"  => [true, '127.0.0.1', 7676, '', -1, 501],
            "the Server's listener on [::1]:7676"      => [true, '::1', 7676, '', -1, 501],
            'a connection from 127.0.0.1:56143 to 127.0.0.1:7676' => [false, '127.0.0.1', 56143, '127.0.0.1', 7676, 501],
            "the Server's side of that connection"     => [false, '127.0.0.1', 7676, '127.0.0.1', 56143, 501],
        ], $read);
    }

    public function testThisAccountsListenerAndServerSideServeTheConnection(): void
    {
        $holder = new PortHolder(new FixedTable(self::onPort(7676), 501));

        self::assertTrue($holder->serves(7676, 56143));
        self::assertFalse($holder->serves(7676, 56144), 'No server side of that connection is this account\'s.');
    }

    public function testAConnectionAnotherAccountAcceptedHasNoServerSideHereAndIsRefused(): void
    {
        // Only the listeners are this account's, because macOS lists no other account's sockets.
        $listeners = array_values(array_filter(self::onPort(7676), static fn(PortSocket $socket): bool => $socket->listening));

        self::assertNotNull((new PortHolder(new FixedTable($listeners, 501)))->refusal('127.0.0.1', 7676, 56143));
    }

    public function testAShortAnswerOrAnotherKindOfSocketIsNoSocket(): void
    {
        $listener = self::captured()["the Server's listener on 127.0.0.1:7676"];

        self::assertNull(LibprocPortSocketTable::socket(substr($listener, 0, LibprocPortSocketTable::INFO_SIZE - 1), 501));
        self::assertNull(LibprocPortSocketTable::socket(substr_replace($listener, pack('l', 1), 256, 4), 501), 'A UDP socket was read as TCP.');
        self::assertNull(LibprocPortSocketTable::socket(substr_replace($listener, "\0", 288, 1), 501), 'A socket with neither family was read.');
        self::assertNull(LibprocPortSocketTable::socket(substr_replace($listener, pack('l', 8), 344, 4), 501), 'A closing socket was read.');
    }

    public function testOnlyThisAccountsUidIsTheServer(): void
    {
        $table = new LibprocPortSocketTable(501);

        self::assertTrue($table->isServer(501));
        self::assertFalse($table->isServer(0));
        self::assertFalse($table->isServer(502));
    }

    /** The Server on a Mac asks the kernel, and `lsof` only where FFI cannot load. */
    public function testAMacAsksTheKernelThroughFfiAndLsofOnlyWithoutIt(): void
    {
        self::assertInstanceOf(LibprocPortSocketTable::class, PortHolder::tableFor(HostPlatform::MacOs, true));
        self::assertInstanceOf(LsofPortSocketTable::class, PortHolder::tableFor(HostPlatform::MacOs, false));
        self::assertNotInstanceOf(LibprocPortSocketTable::class, PortHolder::tableFor(HostPlatform::Linux, true));
        if (HostPlatform::current() !== HostPlatform::MacOs) {
            self::assertNull((new LibprocPortSocketTable(501))->onPort(7676), 'libproc was read off a Mac.');
        }
    }

    /**
     * The port check's listeners with their processes are no answer off a Mac, so the check asks
     * its own table there. On a Mac they are proved by the review's run on the rented Mac.
     */
    public function testTheListenersWithTheirProcessesAreNoAnswerOffAMac(): void
    {
        if (HostPlatform::current() === HostPlatform::MacOs) {
            self::markTestSkipped('On a Mac the kernel answers.');
        }

        self::assertNull(LibprocPortSocketTable::listenersOn(7676, 501));
    }
}

/** A table that answers the sockets it was given, each owned by one uid. */
final readonly class FixedTable implements \App\Core\Net\PortSocketTable
{
    /** @param list<PortSocket> $sockets */
    public function __construct(
        private array $sockets,
        private int $uid,
    ) {}

    public function onPort(int $port): array
    {
        return $this->sockets;
    }

    public function isServer(int $owner): bool
    {
        return $owner === $this->uid;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\IpHelperTcpListeners;
use PHPUnit\Framework\TestCase;

/** Reads real listeners out of the Windows TCP table through iphlpapi. */
final class IpHelperTcpListenersTest extends TestCase
{
    protected function tearDown(): void
    {
        self::setBinding(null);
    }

    /** Sets the cached binding: false stands for a process whose FFI cannot reach iphlpapi, null binds again. */
    public static function setBinding(?bool $binding): void
    {
        (new \ReflectionProperty(IpHelperTcpListeners::class, 'iphlpapi'))->setValue(null, $binding);
    }

    public function testWithoutTheBindingThereIsNoAnswer(): void
    {
        self::setBinding(false);

        self::assertNull((new IpHelperTcpListeners())->onPort(135));
    }

    public function testOffWindowsThereIsNoAnswer(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('This is the answer off Windows.');
        }

        self::assertNull((new IpHelperTcpListeners())->onPort(22));
    }

    public function testAnIpv4ListenerIsReportedWithItsAddressAndOwner(): void
    {
        $this->skipWithoutIphlpapi();
        [$server, $port] = self::listen('tcp://127.0.0.1:0');

        try {
            $listeners = (new IpHelperTcpListeners())->onPort($port);
        } finally {
            fclose($server);
        }

        self::assertNotNull($listeners);
        self::assertSame([['127.0.0.1', $port, getmypid()]], array_map(
            static fn($listener): array => [$listener->address, $listener->port, $listener->pid],
            $listeners,
        ));
    }

    public function testAnIpv6ListenerIsWrittenInBracketsAsNetstatWritesIt(): void
    {
        $this->skipWithoutIphlpapi();
        $server = @stream_socket_server('tcp://[::1]:0');
        if ($server === false) {
            self::markTestSkipped('This host has no IPv6 loopback to listen on.');
        }
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        try {
            $listeners = (new IpHelperTcpListeners())->onPort($port);
        } finally {
            fclose($server);
        }

        self::assertNotNull($listeners);
        self::assertSame(['[::1]'], array_map(static fn($listener): string => $listener->address, $listeners));
    }

    /** A closed port is an empty answer, not an unreadable one. */
    public function testAPortNothingHoldsIsEmpty(): void
    {
        $this->skipWithoutIphlpapi();
        [$server, $port] = self::listen('tcp://127.0.0.1:0');
        fclose($server);

        self::assertSame([], (new IpHelperTcpListeners())->onPort($port));
    }

    /** @return array{resource, int} */
    private static function listen(string $address): array
    {
        $server = stream_socket_server($address, $code, $message);
        self::assertIsResource($server, "Could not listen on {$address}: {$message}");
        $name = (string) stream_socket_get_name($server, false);

        return [$server, (int) substr($name, (int) strrpos($name, ':') + 1)];
    }

    private function skipWithoutIphlpapi(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('iphlpapi exists on Windows only.');
        }
        if (!extension_loaded('ffi')) {
            self::markTestSkipped('The FFI extension is what reaches iphlpapi.');
        }
    }
}

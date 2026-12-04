<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\ProcPortSocketTable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ProcPortSocketTableTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('proc-port-table');
        mkdir($this->root . '/net', 0777, true);
        mkdir($this->root . '/self', 0777, true);
        file_put_contents($this->root . '/self/status', "Name:\tphp\nUid:\t998\t998\t998\t998\nGid:\t998\t998\t998\t998\n");
        file_put_contents($this->root . '/passwd', "root:x:0:0:root:/root:/bin/bash\ntabularr:x:996:996::/var/lib/tabularr:/usr/sbin/nologin\n");
    }

    private const string TCP = <<<'TABLE'
          sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
           0: 0100007F:1DFC 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1001        0 41001 1 0000000000000000 100 0 0 10 0
           1: 0100007F:1DFC 0100007F:C350 01 00000000:00000000 00:00000000 00000000  1001        0 41002 1 0000000000000000 20 4 30 10 -1
           2: 0100007F:C350 0100007F:1DFC 01 00000000:00000000 00:00000000 00000000   996        0 41003 1 0000000000000000 20 4 30 10 -1
           3: 0100007F:1DFC 0100007F:C351 06 00000000:00000000 03:00000F9B 00000000     0        0 0 3 0000000000000000
           4: 0100007F:0050 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 3100 1 0000000000000000 100 0 0 10 0
        TABLE;

    private const string TCP6 = <<<'TABLE'
          sl  local_address                         remote_address                        st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
           0: 00000000000000000000000001000000:1DFC 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000   996        0 42001 1 0000000000000000 100 0 0 10 0
           1: 0000000000000000FFFF00000100007F:1DFC 0000000000000000FFFF00000100007F:C352 01 00000000:00000000 00:00000000 00000000   996        0 42002 1 0000000000000000 20 4 30 10 -1
        TABLE;

    public function testListenersAndEstablishedConnectionsOnThePortAreReadWithTheirUids(): void
    {
        $sockets = ProcPortSocketTable::rows(self::TCP, 7676);

        self::assertCount(2, $sockets);
        self::assertTrue($sockets[0]->listening);
        self::assertSame(['127.0.0.1', 7676, 1001], [$sockets[0]->localAddress, $sockets[0]->localPort, $sockets[0]->owner]);
        self::assertFalse($sockets[1]->listening);
        self::assertSame(['127.0.0.1', 50000, 1001], [$sockets[1]->remoteAddress, $sockets[1]->remotePort, $sockets[1]->owner]);
    }

    public function testAnIpv6TableIsReadWordByWord(): void
    {
        $sockets = ProcPortSocketTable::rows(self::TCP6, 7676);

        self::assertSame('::1', $sockets[0]->localAddress);
        self::assertSame('::ffff:127.0.0.1', $sockets[1]->localAddress);
        self::assertSame(50002, $sockets[1]->remotePort);
    }

    public function testBothTablesAreReadAndAnAbsentOneIsSkipped(): void
    {
        file_put_contents($this->root . '/net/tcp', self::TCP);
        $table = new ProcPortSocketTable($this->root, $this->root . '/passwd');
        self::assertCount(2, $table->onPort(7676) ?? []);

        file_put_contents($this->root . '/net/tcp6', self::TCP6);
        self::assertCount(4, $table->onPort(7676) ?? []);
    }

    public function testTheServerIsRootThisProcessesUidOrThePackagesUser(): void
    {
        $table = new ProcPortSocketTable($this->root, $this->root . '/passwd');

        self::assertTrue($table->isServer(0));
        self::assertTrue($table->isServer(998));
        self::assertTrue($table->isServer(996));
        self::assertFalse($table->isServer(1001));
    }

    public function testAMachineWithNoPackageUserTrustsNoOtherUid(): void
    {
        $table = new ProcPortSocketTable($this->root, $this->root . '/missing-passwd');

        self::assertFalse($table->isServer(996));
        self::assertFalse($table->isServer(-1));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\Kernel32ProcessTable;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\WebServerMemory;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ProcessBootLatch;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The background runner reads the web server's memory as a whole, from the process the startup
 * banner's latch names, so the idle release's line gives the web server's own figures.
 */
final class WebServerMemoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testItReadsTheProcessTheBannersLatchNames(): void
    {
        $root = $this->createTemporaryDirectory('web-server-memory');
        mkdir($root . '/proc/4242', 0777, true);
        file_put_contents($root . '/proc/4242/smaps_rollup', "Rss:   500000 kB\nPss:   420000 kB\n");
        file_put_contents($root . '/boot-banner.pid', '4242');

        $memory = $this->memory($root)->read();

        self::assertSame(['bytes' => 420000 * 1024, 'metric' => MemoryMetric::Pss], $memory);
    }

    public function testNothingIsReadWithoutAProcessToRead(): void
    {
        $root = $this->createTemporaryDirectory('web-server-memory');
        mkdir($root . '/proc', 0777, true);

        self::assertNull($this->memory($root)->read(), 'No marker names a process.');

        file_put_contents($root . '/boot-banner.pid', 'not a pid');
        self::assertNull($this->memory($root)->read(), 'A marker that holds no process ID names none.');

        file_put_contents($root . '/boot-banner.pid', '4243');
        self::assertNull($this->memory($root)->read(), 'A process that has ended has no memory to read.');
    }

    private function memory(string $root): WebServerMemory
    {
        return new WebServerMemory(
            new ProcessBootLatch($root . '/boot-banner.pid'),
            new ProcessMemoryReader($root . '/proc'),
            new Kernel32ProcessTable(HostPlatform::Linux),
            HostPlatform::Linux,
        );
    }
}

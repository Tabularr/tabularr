<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Config\AppDataRoot;
use App\Core\Diagnostics\Kernel32ProcessTable;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\WebServerMemory;
use App\Core\Diagnostics\WindowsProcessSource;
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

    /** A Mac has no `/proc`, so the process the latch names is read as its physical footprint. */
    public function testOnAMacItReadsTheFootprintOfTheProcessTheLatchNames(): void
    {
        $root = $this->createTemporaryDirectory('web-server-memory');
        file_put_contents($root . '/boot-banner.pid', '4242');
        $footprints = [4242 => 171 * 1048576];
        $reader = new ProcessMemoryReader($root . '/proc', static fn(int $pid): ?int => $footprints[$pid] ?? null);
        $memory = new WebServerMemory(new ProcessBootLatch($root . '/boot-banner.pid'), $reader, new Kernel32ProcessTable(HostPlatform::MacOs), HostPlatform::MacOs);

        self::assertSame(['bytes' => 171 * 1048576, 'metric' => MemoryMetric::Footprint], $memory->read());

        file_put_contents($root . '/boot-banner.pid', '4243');
        self::assertNull($memory->read(), 'A process the Mac does not let this one read stays unknown.');
    }

    /**
     * On Windows the web server is the FrankenPHP process that serves this data root's Caddyfile,
     * because a computer can run a second Tabularr beside it, and a data root's folder may hold a
     * space or letters beyond ASCII, written in either case, since Windows paths ignore case.
     */
    public function testOnWindowsItReadsTheServerOfThisDataRootAmongTwoInstalls(): void
    {
        $processes = [
            ['ProcessId' => 11, 'Name' => 'frankenphp.exe', 'WorkingSetSize' => 111, 'CommandLine' => '"C:\\Program Files\\Tabularr\\runtime\\frankenphp\\frankenphp.exe" php-cli C:\\Program Files\\Tabularr\\bin\\background-runner.php'],
            ['ProcessId' => 12, 'Name' => 'frankenphp.exe', 'WorkingSetSize' => 500, 'CommandLine' => '"C:\\Program Files\\Tabularr\\runtime\\frankenphp\\frankenphp.exe" run --config C:\\ProgramData\\Tabularr\\runtime\\Caddyfile'],
            ['ProcessId' => 13, 'Name' => 'frankenphp.exe', 'WorkingSetSize' => 900, 'CommandLine' => '"D:\\Apps\\Tabularr 2\\frankenphp.exe" run --config "D:\\DONNÉES\\Tabularr Été\\runtime\\Caddyfile"'],
            ['ProcessId' => 14, 'Name' => 'frankenphp.exe', 'WorkingSetSize' => 700, 'CommandLine' => null],
        ];

        self::assertSame(['bytes' => 500, 'metric' => MemoryMetric::Rss], $this->onWindows('C:\\ProgramData\\Tabularr', $processes));
        self::assertSame(['bytes' => 900, 'metric' => MemoryMetric::Rss], $this->onWindows('D:/données/tabularr été/', $processes));
        self::assertNull($this->onWindows('E:\\Tabularr', $processes), 'No server serves this data root.');
        self::assertNull($this->onWindows('C:\\ProgramData\\Tabularr', null), 'The process table cannot be read here.');
    }

    /**
     * The reading for a data root on Windows, from a process table that lists `$processes`.
     *
     * @param list<array{ProcessId: int, Name: string, WorkingSetSize: int, CommandLine: string|null}>|null $processes
     * @return array{bytes: int, metric: MemoryMetric}|null
     */
    private function onWindows(string $dataRoot, ?array $processes): ?array
    {
        $previous = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $dataRoot);
        AppDataRoot::resetForTests();
        try {
            $table = new class ($processes) implements WindowsProcessSource {
                /** @param list<array{ProcessId: int, Name: string, WorkingSetSize: int, CommandLine: string|null}>|null $processes */
                public function __construct(private readonly ?array $processes) {}

                public function phpProcesses(int $selfPid, string $binaryName): ?array
                {
                    return $this->processes;
                }
            };

            return (new WebServerMemory(new ProcessBootLatch(sys_get_temp_dir() . '/no-marker-' . bin2hex(random_bytes(4))), new ProcessMemoryReader('/nonexistent'), $table, HostPlatform::Windows))->read();
        } finally {
            putenv($previous === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $previous);
            AppDataRoot::resetForTests();
        }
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

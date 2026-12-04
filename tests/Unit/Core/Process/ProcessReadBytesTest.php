<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\ProcessReadBytes;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The system's count of the bytes a child process asked for, against a child that reads a
 * file of a known size and then waits to be looked at.
 */
final class ProcessReadBytesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int FILE_BYTES = 3_000_000;

    public function testItCountsTheBytesAChildAskedFor(): void
    {
        if (!ProcessReadBytes::isAvailable()) {
            self::markTestSkipped('This machine has no count of the bytes a process read.');
        }
        $directory = $this->createTemporaryDirectory('read-bytes');
        $file = $directory . '/input.bin';
        file_put_contents($file, str_repeat('x', self::FILE_BYTES));
        $done = $directory . '/done';

        $process = proc_open(
            [PHP_BINARY, '-r', '$f = fopen($argv[1], "rb"); while (!feof($f)) { fread($f, 65536); } fclose($f); touch($argv[2]); sleep(20);', '--', $file, $done],
            [1 => ['file', HostPlatform::current()->isWindows() ? 'NUL' : '/dev/null', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process);
        try {
            $counter = ProcessReadBytes::open(proc_get_status($process)['pid']);
            self::assertNotNull($counter);
            for ($tries = 0; $tries < 1000 && !is_file($done); $tries++) {
                usleep(10_000);
            }
            self::assertFileExists($done);

            $bytes = $counter->bytes();

            self::assertNotNull($bytes);
            self::assertGreaterThanOrEqual(self::FILE_BYTES, $bytes);
            // The child also read PHP itself and its configuration, which is far less than the file again.
            self::assertLessThan(2 * self::FILE_BYTES, $bytes);
        } finally {
            proc_terminate($process, 9);
            proc_close($process);
        }

        if (HostPlatform::current()->isWindows()) {
            self::assertSame($bytes, $counter->bytes(), 'The Windows handle still answers after the process ended.');
            $counter->close();
        }
        self::assertNull($counter->bytes(), 'A closed handle, or a reaped process on Linux, has no count.');
    }

    public function testThereIsNoCounterForAProcessThatDoesNotExist(): void
    {
        self::assertNull(ProcessReadBytes::open(0));
        self::assertNull(ProcessReadBytes::open(-5));
    }

    public function testAMacHasNoCount(): void
    {
        if (HostPlatform::current() !== HostPlatform::MacOs) {
            self::markTestSkipped('Only a Mac lacks the count.');
        }

        self::assertFalse(ProcessReadBytes::isAvailable());
        self::assertNull(ProcessReadBytes::open(getmypid() ?: 1));
    }
}

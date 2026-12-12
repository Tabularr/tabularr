<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\ProcessImagePath;
use PHPUnit\Framework\TestCase;

/**
 * The full path of the program a process runs, which the report of a held port names so a person
 * can tell Tabularr's own copy from another program of the same name.
 */
final class ProcessImagePathTest extends TestCase
{
    /** Sets the cached kernel32 binding: false stands for a Windows process whose FFI cannot reach kernel32, null binds again. */
    public static function setBinding(?bool $binding): void
    {
        (new \ReflectionProperty(ProcessImagePath::class, 'kernel32'))->setValue(null, $binding);
    }

    public function testThisProcessIsThePhpThatRunsTheTests(): void
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            self::markTestSkipped('macOS answers no path, and the report names the program by its name there.');
        }
        if (PHP_OS_FAMILY === 'Windows' && (!extension_loaded('ffi') || ini_get('ffi.enable') === '0')) {
            self::markTestSkipped('Windows answers through FFI, which this PHP does not allow.');
        }

        $pid = getmypid();
        self::assertIsInt($pid);
        $path = (new ProcessImagePath())->of($pid);

        self::assertNotSame('', $path);
        self::assertSame(strtolower((string) realpath(PHP_BINARY)), strtolower((string) realpath($path)));
    }

    public function testAProcessThatDoesNotExistHasNoPath(): void
    {
        self::assertSame('', (new ProcessImagePath())->of(0));
        self::assertSame('', (new ProcessImagePath())->of(-1));
        self::assertSame('', (new ProcessImagePath())->of(2147483644));
    }

    /** A path outside the Basic Multilingual Plane is decoded from UTF-16 whole. */
    public function testUtf16IsDecodedWithItsSurrogatePairs(): void
    {
        $units = array_map(
            static fn(mixed $unit): int => is_int($unit) ? $unit : -1,
            array_values(unpack('v*', (string) iconv('UTF-8', 'UTF-16LE', 'C:\Médias\🎬\frankenphp.exe')) ?: []),
        );

        self::assertSame('C:\Médias\🎬\frankenphp.exe', ProcessImagePath::fromUtf16($units));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\WindowsProcessTree;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Ends real process trees on Windows, through kernel32 and through its `taskkill` fallback. */
final class WindowsProcessTreeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The exit code of a process this ends, through kernel32 or through `taskkill /F`. */
    private const int KILLED_EXIT_CODE = 1;

    /**
     * The kernel32 binding this process made, kept for every test to put back. Production binds
     * once per process. A binding dropped between tests and made again crashed this file with
     * an access violation in PHP 8.5.7, while a kept one never did.
     */
    private static \FFI|false|null $binding = null;

    protected function setUp(): void
    {
        if (self::$binding === null) {
            // Asking for a start time binds kernel32 on Windows and does nothing elsewhere.
            WindowsProcessTree::startedAtOf(max(1, (int) getmypid()));
            self::$binding = self::kernel32();
        }
    }

    protected function tearDown(): void
    {
        self::setKernel32(self::$binding);
    }

    public function testOffWindowsNothingIsEnded(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('This is the Windows answer, tested below.');
        }

        self::assertFalse(WindowsProcessTree::terminate(1));
    }

    /** The child and the grandchild it started both end, and the grandchild is gone on return. */
    public function testAChildAndItsGrandchildEnd(): void
    {
        $this->skipWithoutKernel32();

        $this->assertTheTreeEnds();
    }

    /** A process whose FFI cannot reach kernel32 ends the same tree through `taskkill`. */
    public function testWithoutKernel32TaskkillEndsTheTree(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('taskkill exists on Windows only.');
        }
        self::setKernel32(false);

        $this->assertTheTreeEnds();
    }

    /** A pid that no process has is already gone. */
    public function testAPidWithNoProcessIsAlreadyGone(): void
    {
        $this->skipWithoutKernel32();

        self::assertTrue(WindowsProcessTree::terminate(4_000_000));
    }

    /** A sibling of the tree is left alone. */
    public function testAProcessOutsideTheTreeRunsOn(): void
    {
        $this->skipWithoutKernel32();
        $spawn = static fn() => proc_open(
            [PHP_BINARY, '-r', 'sleep(60);'],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        $ended = $spawn();
        $sibling = $spawn();
        self::assertIsResource($ended);
        self::assertIsResource($sibling);

        try {
            self::assertTrue(WindowsProcessTree::terminate((int) proc_get_status($ended)['pid']));
            // The kernel32 path waits for each process it ends, so the ended one is gone on return.
            $status = proc_get_status($ended);
            self::assertSame([false, self::KILLED_EXIT_CODE], [$status['running'], $status['exitcode']], 'the process was ended');
            self::assertTrue(proc_get_status($sibling)['running']);
        } finally {
            proc_terminate($sibling);
            proc_close($sibling);
            proc_close($ended);
        }
    }

    private function assertTheTreeEnds(): void
    {
        $pidFile = $this->createTemporaryDirectory('process-tree') . '/grandchild.pid';
        // The pid is renamed into place, so the file is never seen empty or half written.
        $child = proc_open(
            [PHP_BINARY, '-r', '$grandchild = proc_open([PHP_BINARY, "-r", "sleep(60);"], [], $pipes, null, null, ["bypass_shell" => true]);'
                . ' file_put_contents($argv[1] . ".tmp", (string) proc_get_status($grandchild)["pid"]); rename($argv[1] . ".tmp", $argv[1]); sleep(60);',
                '--', $pidFile],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($child);
        // PHP caches no stat of a missing file, so is_file() sees the rename when it lands.
        while (!is_file($pidFile) && proc_get_status($child)['running']) {
            usleep(10_000);
        }
        $grandchild = (int) file_get_contents($pidFile);
        self::assertGreaterThan(0, $grandchild, 'the grandchild started, or this proves nothing');

        self::assertTrue(WindowsProcessTree::terminate((int) proc_get_status($child)['pid']));

        while (($status = proc_get_status($child))['running']) {
            usleep(10_000);
        }
        // A child whose sleep ran out exits 0, and a grandchild that started first may be gone by then.
        self::assertSame(self::KILLED_EXIT_CODE, $status['exitcode'], 'the child was ended, not left to finish');
        self::assertFalse(ProcessUtils::isAlive($grandchild), 'the grandchild must end with the child');
        proc_close($child);
    }

    /** Sets the cached binding: false stands for a process whose FFI cannot reach kernel32. */
    private static function setKernel32(\FFI|false|null $binding): void
    {
        (new \ReflectionProperty(WindowsProcessTree::class, 'kernel32'))->setValue(null, $binding);
    }

    private static function kernel32(): \FFI|false|null
    {
        $binding = (new \ReflectionProperty(WindowsProcessTree::class, 'kernel32'))->getValue();
        self::assertTrue($binding === null || $binding === false || $binding instanceof \FFI);

        return $binding;
    }

    private function skipWithoutKernel32(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('kernel32 exists on Windows only.');
        }
        if (!extension_loaded('ffi')) {
            self::markTestSkipped('The FFI extension is what reaches kernel32.');
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsStandardHandles;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A Windows process keeps its standard handles from its children, so a child that runs on,
 * such as a share child waiting on a silent share, holds none of its parent's log files.
 */
final class WindowsStandardHandlesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** `SYNCHRONIZE`, the right a wait on a process handle needs. */
    private const int SYNCHRONIZE = 0x00100000;

    /** A bound for a grandchild that never ends. Windows signals its end once its files are closed. */
    private const int END_LIMIT_MILLISECONDS = 300_000;

    public function testNothingIsAskedOffWindows(): void
    {
        self::assertNull(WindowsStandardHandles::keepFromChildren(HostPlatform::Linux));
        self::assertNull(WindowsStandardHandles::keepFromChildren(HostPlatform::MacOs));
    }

    /**
     * A child whose stdout is a file clears its standard handles and starts a grandchild that
     * runs on. The file is gone once deleted while the grandchild runs, and stays listed until
     * the grandchild ends when it inherited the file. The child script also runs without the
     * call, to show the test can fail.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    #[RequiresPhpExtension('ffi')]
    public function testAGrandchildHoldsNoneOfAChildsStandardHandles(): void
    {
        $folder = $this->createTemporaryDirectory('standard-handles');

        [$cleared, $deletedWithout] = $this->childStartingAGrandchild($folder, 'without', false);
        [$clearedWith, $deletedWith] = $this->childStartingAGrandchild($folder, 'with', true);

        self::assertSame('', $cleared, 'The child that did not ask cleared nothing.');
        self::assertFalse($deletedWithout, 'A grandchild held the stdout it inherited.');
        self::assertSame('3', $clearedWith);
        self::assertTrue($deletedWith, 'The grandchild held none of the child\'s handles.');
    }

    /**
     * Runs a child with its stdout in a file, which starts a grandchild and exits, then answers
     * what the child printed and whether the file was gone at once when deleted. The grandchild
     * runs until this process unlocks the hold file, and is gone when this returns.
     *
     * @return array{0: string, 1: bool}
     */
    private function childStartingAGrandchild(string $folder, string $name, bool $keep): array
    {
        $script = $folder . '/' . $name . '.php';
        $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
        $holdPath = $folder . '/' . $name . '.hold';
        $hold = fopen($holdPath, 'c');
        self::assertIsResource($hold);
        self::assertTrue(flock($hold, LOCK_EX));
        file_put_contents($script, "<?php\nrequire " . var_export($autoload, true) . ";\n"
            . ($keep ? "echo \\App\\Core\\Process\\WindowsStandardHandles::keepFromChildren();\n" : '')
            . "\$pipes = [];\n"
            . "\$grandchild = proc_open([PHP_BINARY, '-n', '-r', 'flock(fopen(\$argv[1], \"c\"), LOCK_EX);', '--', " . var_export($holdPath, true) . "], [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], \$pipes, null, null, ['bypass_shell' => true]);\n"
            . "echo ' ', is_resource(\$grandchild) ? proc_get_status(\$grandchild)['pid'] : 'no grandchild';\n");
        $output = $folder . '/' . $name . '.out';
        $pipes = [];
        $child = proc_open([PHP_BINARY, $script], [0 => ['file', 'NUL', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', 'NUL', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        self::assertIsResource($child);
        proc_close($child);
        [$printed, $pid] = explode(' ', (string) file_get_contents($output)) + ['', ''];
        $grandchild = (int) $pid;
        self::assertGreaterThan(0, $grandchild, 'The child started no grandchild.');
        $kernel32 = \FFI::cdef('void *OpenProcess(uint32_t access, int inherit, uint32_t pid); uint32_t WaitForSingleObject(void *handle, uint32_t milliseconds); int CloseHandle(void *handle);', 'kernel32.dll');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        $handle = $kernel32->OpenProcess(self::SYNCHRONIZE, 0, $grandchild);
        self::assertInstanceOf(\FFI\CData::class, $handle);
        self::assertFalse(\FFI::isNull($handle), 'The grandchild ended before the file was deleted.');

        // A file another process holds stays listed after its delete until that process closes
        // it, and `file_exists()` already answers false for it, so the folder is listed.
        @unlink($output);
        $deleted = !in_array(basename($output), scandir($folder) ?: [], true);
        flock($hold, LOCK_UN);
        fclose($hold);
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        self::assertSame(0, $kernel32->WaitForSingleObject($handle, self::END_LIMIT_MILLISECONDS), 'The grandchild did not end.');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        $kernel32->CloseHandle($handle);

        return [$printed, $deleted];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\Win32PathError;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Win32 code comes from the status of one NT call. These are the codes
 * `GetFileAttributesW` and `GetLastError` gave for the same paths, measured on Windows 10 on
 * 2026-11-11 against the two-call reading for a drive, an administrative share, a missing
 * host, a long path, a Unicode name and a relative path.
 */
final class Win32PathErrorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Calls that seed the heap so a later call's struct type is built where an earlier one was
     * freed, while its fields land elsewhere. In a fresh PHP 8.5 process on Windows, a scope
     * declared per call failed at call 2,074 for seed 1 and 1,365 for seed 3.
     */
    private const string CHURN_SCRIPT = <<<'PHP'
        <?php
        require $argv[1];
        $warnings = [];
        set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        $answers = [];
        foreach ([1, 2, 3, 4] as $seed) {
            mt_srand($seed);
            $hold = [];
            for ($i = 0; $i < 3000; $i++) {
                $code = \App\Core\Utils\Win32PathError::codeOf($argv[2] . '/no-such-' . $i);
                $answers[var_export($code, true)] = ($answers[var_export($code, true)] ?? 0) + 1;
                $hold = [];
                $fields = mt_rand(0, 12);
                if ($fields > 0) {
                    $body = implode(' ', array_map(static fn (int $f): string => "uint8_t f$f;", range(1, $fields)));
                    $hold[] = \FFI::cdef("typedef struct { $body } S;");
                }
                for ($j = mt_rand(0, 6); $j > 0; $j--) {
                    $hold[] = str_repeat(chr(65 + $j), 60);
                }
            }
        }
        echo json_encode(['answers' => $answers, 'warnings' => array_values(array_unique($warnings))]);
        PHP;
    protected function setUp(): void
    {
        if (!HostPlatform::current()->isWindows() || !extension_loaded('ffi')) {
            self::markTestSkipped('Only Windows with FFI reads a Win32 error.');
        }
    }

    public function testAFolderThatOpensAnswersZero(): void
    {
        self::assertSame(0, Win32PathError::codeOf(sys_get_temp_dir()));
    }

    public function testAMissingFileInAFolderThatIsThereAnswersFileNotFound(): void
    {
        self::assertSame(2, Win32PathError::codeOf(sys_get_temp_dir() . '/no-such-file-' . getmypid() . '.mkv'));
    }

    public function testAMissingFolderAnswersPathNotFound(): void
    {
        self::assertSame(3, Win32PathError::codeOf(sys_get_temp_dir() . '/no-such-folder-' . getmypid() . '/a.mkv'));
    }

    public function testAPathPastMaxPathIsAskedWhole(): void
    {
        $long = sys_get_temp_dir() . '/' . str_repeat('abcdefghij/', 30) . 'a.mkv';

        self::assertSame(3, Win32PathError::codeOf($long));
    }

    public function testAUnicodeNameIsAskedInUtf16(): void
    {
        self::assertSame(2, Win32PathError::codeOf(sys_get_temp_dir() . "/\u{65E5}\u{672C}-" . getmypid() . '.mkv'));
    }

    public function testARelativePathIsAskedAgainstTheWorkingFolder(): void
    {
        self::assertSame(2, Win32PathError::codeOf('no-such-relative-' . getmypid() . '.mkv'));
    }

    /**
     * PHP's FFI remembers the struct type and field each assignment last resolved. The run is a
     * fresh process, so its heap, and the calls whose types reuse freed memory, are the same
     * every time.
     */
    public function testEveryCallAnswersWhileTheHeapReusesEarlierCallsMemory(): void
    {
        $directory = $this->createTemporaryDirectory('win32-path-error');
        $script = $directory . '/churn.php';
        file_put_contents($script, self::CHURN_SCRIPT);

        $output = shell_exec(implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            '-f',
            $script,
            dirname(__DIR__, 4) . '/vendor/autoload.php',
            $directory,
        ])));

        self::assertIsString($output);
        self::assertSame(['answers' => ['2' => 12000], 'warnings' => []], json_decode($output, true), $output);
    }
}

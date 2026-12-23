<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\AllocatorTrimGap;
use App\Core\Diagnostics\LibcMallocTrimmer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Platform\HostPlatform;
use App\Core\Process\PhpCliCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\TemporaryDirectory;

/**
 * The trimmer's contract on a platform where glibc's malloc_trim cannot exist:
 * report unavailable (null), quietly, every time. Never throw, never pretend a
 * trim ran. The Linux happy path is exercised for real on a production server
 * (see docs/PROCESS_LIFECYCLE.md "Memory in a long-lived process"); what a unit test on
 * a Windows development host can and must pin is the graceful degradation.
 */
final class LibcMallocTrimmerTest extends TestCase
{
    public function testUnavailablePlatformReportsNullAndNeverThrows(): void
    {
        if (PHP_OS_FAMILY === 'Linux') {
            self::markTestSkipped('This case is the non-Linux degradation path.');
        }

        $trimmer = new LibcMallocTrimmer(self::createStub(LoggerInterface::class));

        self::assertNull($trimmer->trim());
        // Probed once, then settled: repeated calls stay null without re-probing.
        self::assertNull($trimmer->trim());
    }

    /**
     *  The probe runs ONCE per instance, and this is the half of the contract the
     * platform gate hides.
     *
     * `bind()` parses a C header, and the instance is a singleton in a FrankenPHP worker
     * that never restarts. Re-probing per call would repeat that on every request for
     * the life of the process. But the latch only does anything on the side of the gate
     * that gets as far as probing, so on a non-Linux box neither a latch that never sets
     * nor one that never checks is visible: both answer null. Stating the family is what
     * puts this machine on the other side of it.
     *
     * The debug line is the observation because it is the only thing `bind()` emits on a
     * host that is not glibc-on-Linux. Exactly one, for exactly one probe.
     */
    public function testTheAllocatorIsProbedOnceAndTheAnswerIsKept(): void
    {
        if (PHP_OS_FAMILY === 'Linux') {
            self::markTestSkipped('On Linux the bind may succeed, and then there is no debug line to count.');
        }

        $logger = new SpyLogger();
        $trimmer = new LibcMallocTrimmer($logger, platform: HostPlatform::Linux);

        self::assertNull($trimmer->trim());
        self::assertNull($trimmer->trim());
        self::assertNull($trimmer->trim());

        self::assertCount(
            1,
            $this->debugLines($logger),
            'the bind was attempted more than once, or never at all',
        );
    }

    /**
     * And on a platform the allocator cannot exist on, the gate returns before anything
     * else is asked. No FFI probe, no log line, no work.
     *
     * That silence is the point: an unavailable trimmer is the expected state on half
     * the platforms this app runs on, and a debug line per reclaim on every Windows and
     * musl install is noise in the one log someone reads to diagnose memory.
     */
    public function testANonLinuxHostIsNotProbedAtAll(): void
    {
        $logger = new SpyLogger();
        $trimmer = new LibcMallocTrimmer($logger, platform: HostPlatform::Windows);

        self::assertNull($trimmer->trim());
        self::assertSame(AllocatorTrimGap::NoTrimCall, $trimmer->gap());

        self::assertSame([], $logger->entries, 'the platform gate must return before anything is probed');
    }

    /**
     * Linux names the gap the bind hit. Without FFI it is the extension, and with FFI on a
     * host that has no `libc.so.6` it is the missing malloc_trim.
     */
    public function testALinuxBindThatFailsNamesWhatIsMissing(): void
    {
        if (PHP_OS_FAMILY === 'Linux') {
            self::markTestSkipped('On Linux the bind may succeed, and then there is no gap.');
        }

        $trimmer = new LibcMallocTrimmer(new SpyLogger(), platform: HostPlatform::Linux);

        self::assertSame(
            extension_loaded('ffi') ? AllocatorTrimGap::NoMallocTrim : AllocatorTrimGap::NoFfi,
            $trimmer->gap(),
        );
        self::assertNull($trimmer->trim());
    }

    /**
     * FFI that is loaded and switched off refuses the bind with the message that names
     * `ffi.enable`, and the gap says so rather than calling the extension missing. A child PHP
     * runs it, because `ffi.enable` is a startup setting. FrankenPHP's `php-cli` takes no `-d`
     * before PHP 8.6, so there the child reads the setting from a php.ini that `PHPRC` names,
     * which keeps FFI because that runtime builds it in.
     */
    public function testFfiSwitchedOffIsNamedAsTheSwitch(): void
    {
        if (!extension_loaded('ffi')) {
            self::markTestSkipped('This PHP has no FFI, so it cannot be switched off.');
        }

        $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
        $code = 'require $argv[1]; $trimmer = new App\Core\Diagnostics\LibcMallocTrimmer('
            . 'new Tests\Support\Logging\SpyLogger(), App\Core\Platform\HostPlatform::Linux);'
            . 'var_export($trimmer->trim()); echo " ", $trimmer->gap()?->value;';
        $prefix = PhpCliCommand::prefix();
        $directory = null;
        if (($prefix[1] ?? null) === 'php-cli') {
            $directory = TemporaryDirectory::create('ffi-switched-off');
            file_put_contents($directory . '/php.ini', "ffi.enable=0\n");
            $child = new Process([...$prefix, '-r', $code, $autoload], env: ['PHPRC' => $directory . '/php.ini']);
        } else {
            $child = new Process([...$prefix, '-d', 'ffi.enable=0', '-r', $code, $autoload]);
        }
        $child->setTimeout(60);
        $child->run();
        if ($directory !== null) {
            TemporaryDirectory::remove($directory);
        }

        self::assertSame('NULL ' . AllocatorTrimGap::FfiDisabled->value, $child->getOutput(), $child->getErrorOutput());
    }

    /**
     * @return list<string>
     */
    private function debugLines(SpyLogger $logger): array
    {
        $lines = [];
        foreach ($logger->entries as $entry) {
            if ($entry['level'] === LogLevel::Debug) {
                $lines[] = is_array($entry['message']) ? implode(' ', $entry['message']) : $entry['message'];
            }
        }

        return $lines;
    }
}

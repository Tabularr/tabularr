<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\MacProcessPath;
use PHPUnit\Framework\TestCase;

/**
 * libproc names a process's executable on a Mac. Elsewhere, and for a pid no process has, the
 * answer is empty, so {@see \App\Core\Process\PhpCliCommand} goes on to its other ways of asking.
 */
final class MacProcessPathTest extends TestCase
{
    public function testNoPidBelowOneHasAnExecutable(): void
    {
        self::assertSame('', MacProcessPath::of(0));
        self::assertSame('', MacProcessPath::of(-1));
    }

    /** On a Mac with FFI this process is named, and anywhere else the answer is empty. */
    public function testThisProcessIsNamedOnAMacAlone(): void
    {
        $path = MacProcessPath::of((int) getmypid());

        if (HostPlatform::current() !== HostPlatform::MacOs || !extension_loaded('ffi')) {
            self::assertSame('', $path);

            return;
        }
        self::assertFileExists($path);
        self::assertSame(realpath(PHP_BINARY), realpath($path), 'The PHP that runs this test is this process.');
    }
}

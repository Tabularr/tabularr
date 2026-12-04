<?php

declare(strict_types=1);

namespace App\Core\Files {
    /**
     * Refuses the probe's sync while the test says so, as a full disk does, in this test's own process.
     *
     * @param resource $stream
     */
    function fsync($stream): bool
    {
        if (\Tests\Unit\Web\WebKernelSessionFolderRetryTest::$refusedSyncs > 0) {
            \Tests\Unit\Web\WebKernelSessionFolderRetryTest::$refusedSyncs--;

            return false;
        }

        return \fsync($stream);
    }
}

namespace Tests\Unit\Web {
    use App\Web\WebKernel;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Support\Temp\CreatesTemporaryDirectories;

    /**
     * Pins that a session folder whose write failed once is asked again on the next request, and
     * that one refusing deletes is not.
     *
     * The web worker lives for days, and a folder that refused one write while its disk was full
     * stayed refused until a restart, so sessions moved to another folder or every page failed.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class WebKernelSessionFolderRetryTest extends TestCase
    {
        use CreatesTemporaryDirectories;

        public static int $refusedSyncs = 0;

        public function testAFolderThatRefusedAWriteOnceIsAskedAgain(): void
        {
            $folder = $this->createTemporaryDirectory('session-retry') . '/sessions';
            $kernel = (new \ReflectionClass(WebKernel::class))->newInstanceWithoutConstructor();
            $ensure = new \ReflectionMethod($kernel, 'ensureWritableDirectory');

            self::$refusedSyncs = 1;
            self::assertFalse($ensure->invoke($kernel, $folder), 'the arrange step refuses the first write');
            self::assertTrue($ensure->invoke($kernel, $folder));
            self::assertSame([], glob($folder . '/.write-probe-*') ?: [], 'no probe file is left');
        }

        /**
         * A session folder that takes new files and refuses their delete is refused once for the
         * process, so a request does not leave one more probe file each time.
         */
        public function testAFolderThatRefusesDeletesIsAskedOnce(): void
        {
            require_once __DIR__ . '/../../Support/Files/ProbeDeleteRefused.php';
            $folder = $this->createTemporaryDirectory('session-nodelete') . '/sessions';
            $kernel = (new \ReflectionClass(WebKernel::class))->newInstanceWithoutConstructor();
            $ensure = new \ReflectionMethod($kernel, 'ensureWritableDirectory');

            self::assertFalse($ensure->invoke($kernel, $folder));
            self::assertFalse($ensure->invoke($kernel, $folder));
            self::assertFalse($ensure->invoke($kernel, $folder));
            self::assertCount(1, glob($folder . '/.write-probe-*') ?: [], 'one probe file for three requests');
        }
    }
}

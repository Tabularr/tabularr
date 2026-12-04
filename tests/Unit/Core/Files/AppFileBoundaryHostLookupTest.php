<?php

declare(strict_types=1);

namespace App\Core\Files {
    /** Counts the Winsock name lookups the comparison makes, in this test's own process. */
    function gethostname(): string
    {
        \Tests\Unit\Core\Files\AppFileBoundaryHostLookupTest::$winsockLookups++;

        return 'lab-host';
    }

    /** Counts the reads of the computer's name that load no Winsock, in this test's own process. */
    function php_uname(string $mode = 'a'): string
    {
        if ($mode === 'n') {
            \Tests\Unit\Core\Files\AppFileBoundaryHostLookupTest::$nameReads++;

            return 'LAB-HOST';
        }

        return \php_uname($mode);
    }
}

namespace Tests\Unit\Core\Files {
    use App\Core\Files\AppFileBoundary;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * Pins that comparing a share path reads the computer's name once, and on Windows never
     * through Winsock.
     *
     * A Windows run over paths on an administrative share that had called gethostname() ended
     * with 0xC0000409 in nlansp_c.dll after its work, in five of 30 runs on a guest, whether it
     * called it 179 times or once. Without the call none of 30 did.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class AppFileBoundaryHostLookupTest extends TestCase
    {
        public static int $winsockLookups = 0;

        public static int $nameReads = 0;

        public function testAShareThatIsNoAdministrativeShareAsksNoHostName(): void
        {
            self::assertSame('//nas/media/show/episode.mkv', AppFileBoundary::comparisonKey('//nas/media/Show/Episode.mkv'));
            self::assertSame('//127.0.0.1/crash/temp', AppFileBoundary::comparisonKey('\\\\127.0.0.1\\crash\\temp'));
            self::assertSame(0, self::$winsockLookups + self::$nameReads);
        }

        /** A library on another computer's administrative share is compared on every path, so the name is read once. */
        public function testTheComputersNameIsReadOncePerProcess(): void
        {
            self::assertSame('//other/d$/media/a.mkv', AppFileBoundary::comparisonKey('//other/d$/Media/a.mkv'));
            self::assertSame('//other/d$/media/b.mkv', AppFileBoundary::comparisonKey('//other/d$/Media/b.mkv'));
            self::assertSame('d:/media/c.mkv', AppFileBoundary::comparisonKey('//lab-host/d$/Media/c.mkv'));
            self::assertSame(1, self::$winsockLookups + self::$nameReads);
        }

        public function testWindowsReadsTheNameWithoutWinsock(): void
        {
            if (DIRECTORY_SEPARATOR !== '\\') {
                self::markTestSkipped('Only Windows loads Winsock for gethostname().');
            }

            self::assertSame('d:/media/c.mkv', AppFileBoundary::comparisonKey('//LAB-HOST/d$/Media/c.mkv'));
            self::assertSame(0, self::$winsockLookups);
        }

        public function testTheComputersOwnAdministrativeShareStillReadsAsItsDrive(): void
        {
            self::assertSame('c:/users', AppFileBoundary::comparisonKey('//lab-host/c$/Users'));
            self::assertSame('c:/users', AppFileBoundary::comparisonKey('//localhost/c$/Users'));
            self::assertSame('//other/c$/users', AppFileBoundary::comparisonKey('//other/c$/Users'));
        }
    }
}

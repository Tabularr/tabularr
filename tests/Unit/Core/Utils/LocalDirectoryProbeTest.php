<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\LocalDirectoryProbe;
use PHPUnit\Framework\TestCase;

/**
 * The seam itself. The one place in this app that is allowed to ask the real filesystem
 * a question, so the callers above it do not have to.
 *
 * Its collaborators are mocked everywhere else, which means nothing else would notice if
 * this stopped answering; these are the few assertions that touch a real disk on purpose.
 */
final class LocalDirectoryProbeTest extends TestCase
{
    public function testAnExistingDirectoryIsFoundAndAMissingOneIsNot(): void
    {
        $probe = new LocalDirectoryProbe();

        self::assertTrue($probe->exists(sys_get_temp_dir()));
        self::assertFalse($probe->exists(sys_get_temp_dir() . '/tabularr-no-such-folder-9d1f'));
    }

    public function testAnEmptyPathIsNeverADirectory(): void
    {
        // `is_dir('')` is false already, but so is `is_dir(' ')` for a different reason;
        // both arrive here from a blank field and must answer the same way.
        self::assertFalse((new LocalDirectoryProbe())->exists(''));
        self::assertFalse((new LocalDirectoryProbe())->exists('   '));
    }

    /**
     *  The trailing slash a bare drive letter needs.
     *
     * `is_dir('C:')` asks about *the current directory on drive C*, which is a different
     * question and answers false for a drive that is mounted perfectly well. A path
     * mapping's local half is very often exactly `Z:`. The mount, so one rule covers
     * every library beneath it. So without this the most common rule of all reports
     * itself as missing.
     *
     * This asserts the answer, which on the development host is `true` for `C:` and `C:/` alike. The
     * rule itself is pinned where it is visible, on the path the probe is *asked* about:
     * {@see LocalDirectoryProbeEdgesTest::testTheProbeIsAskedAboutTheDriveRootNotTheCurrentDirectoryOnTheDrive()}.
     */
    public function testABareDriveLetterAsksAboutTheDriveRoot(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Drive letters are a Windows spelling.');
        }

        self::assertTrue((new LocalDirectoryProbe())->exists('C:'));
    }
}

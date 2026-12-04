<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\WindowsLongPath;
use PHPUnit\Framework\TestCase;

/**
 * The rewrite that lets an external tool open a path past MAX_PATH.
 *
 * Every expectation here was measured against MediaInfo 23.11 on Windows before it was
 * written down. See the class docblock for the table. The measurements that matter most
 * are the two negatives: forward slashes under `\\?\` do NOT work (the prefix disables the
 * normalization that would have accepted them), and the plain prefix on a UNC path does
 * not either.
 *
 * `isWindows` is passed explicitly throughout so the behavior under test is the Windows
 * one whichever platform runs the suite. Production is Linux, and this code exists for
 * the other one.
 */
final class WindowsLongPathTest extends TestCase
{
    /** Exactly at the limit: the last length the ANSI APIs accept, so nothing is rewritten. */
    private const string AT_LIMIT = 'Z:\\Videos\\Anime\\';

    private static function pathOfLength(int $length, string $prefix = 'Z:\\Videos\\Anime\\'): string
    {
        return $prefix . str_repeat('a', $length - strlen($prefix) - 4) . '.mkv';
    }

    public function testShortPathsAreUntouched(): void
    {
        $short = 'Z:/Videos/Anime/A.mkv';

        self::assertSame($short, WindowsLongPath::forToolArgument($short, true));
    }

    /**
     *  The boundary, measured rather than assumed: 259 characters is the longest path
     * that works unaided (MAX_PATH counts the terminating NUL), and 260 is the first that
     * silently reads nothing.
     */
    public function testTheBoundaryIsMaxPathMinusTheNul(): void
    {
        $lastGoodPath = self::pathOfLength(259, self::AT_LIMIT);
        self::assertSame(259, strlen($lastGoodPath));
        self::assertSame($lastGoodPath, WindowsLongPath::forToolArgument($lastGoodPath, true));

        $firstBadPath = self::pathOfLength(260, self::AT_LIMIT);
        self::assertSame(260, strlen($firstBadPath));
        self::assertSame('\\\\?\\' . $firstBadPath, WindowsLongPath::forToolArgument($firstBadPath, true));
    }

    /**
     * Separators are flipped as part of the rewrite. Stored paths use forward slashes, and
     * `\\?\` with a forward slash in it opens nothing at all. This is the half of the fix
     * that is easiest to leave out and impossible to notice.
     */
    public function testForwardSlashesBecomeBackslashesUnderThePrefix(): void
    {
        $long = str_replace('\\', '/', self::pathOfLength(300, self::AT_LIMIT));

        $result = WindowsLongPath::forToolArgument($long, true);

        self::assertStringStartsWith('\\\\?\\Z:\\', $result);
        self::assertStringNotContainsString('/', $result);
    }

    /** A UNC path has its own spelling; the plain prefix on one is not a valid name. */
    public function testUncPathsGetTheUncForm(): void
    {
        $long = self::pathOfLength(300, '\\\\RaiDrive-Administrator\\media\\Videos\\Anime\\');

        // Built from the input rather than retyped: the whole rewrite is "\\ becomes
        // \\?\UNC\", and an expectation that restates the path by hand tests the typing.
        self::assertSame(
            '\\\\?\\UNC\\' . ltrim($long, '\\'),
            WindowsLongPath::forToolArgument($long, true),
        );
    }

    public function testForwardSlashUncPathsAlsoGetTheUncForm(): void
    {
        $long = str_replace('\\', '/', self::pathOfLength(300, '\\\\server\\share\\'));

        self::assertStringStartsWith('\\\\?\\UNC\\server\\share\\', WindowsLongPath::forToolArgument($long, true));
    }

    public function testAnAlreadyPrefixedPathIsLeftAlone(): void
    {
        $prefixed = '\\\\?\\' . self::pathOfLength(300, self::AT_LIMIT);

        self::assertSame($prefixed, WindowsLongPath::forToolArgument($prefixed, true));
    }

    /**
     * `\\?\` requires a fully-qualified path. Prefixing anything else would turn a path
     * that might work into one that certainly does not.
     */
    public function testARelativePathIsLeftAlone(): void
    {
        $relative = str_repeat('a/', 200) . 'file.mkv';

        self::assertSame($relative, WindowsLongPath::forToolArgument($relative, true));
    }

    /**
     * POSIX has no MAX_PATH and no `\\?\`. Production is Linux, where a long path is
     * ordinary. Rewriting one there would invent a file that does not exist.
     */
    public function testPosixPathsAreNeverRewritten(): void
    {
        $long = '/srv/library/media/' . str_repeat('a', 300) . '.mkv';

        self::assertSame($long, WindowsLongPath::forToolArgument($long, false));
    }

    public function testEmptyStringIsNotRewritten(): void
    {
        self::assertSame('', WindowsLongPath::forToolArgument('', true));
    }

    /** PHP opens a long share path only in the device form, which round-trips to the stored one. */
    public function testALongSharePathTakesTheDeviceFormForPhpAndComesBack(): void
    {
        $long = '//nas/media/Series/' . str_repeat('a', 260) . '.mkv';
        $php = WindowsLongPath::forPhp($long, true);

        self::assertSame('//./UNC/nas/media/Series/' . str_repeat('a', 260) . '.mkv', $php);
        self::assertSame($long, WindowsLongPath::fromPhp($php));
        self::assertSame($php, WindowsLongPath::forPhp('\\\\nas\\media\\Series\\' . str_repeat('a', 260) . '.mkv', true));
    }

    /**
     * PHP prefixes a long drive-letter path itself, a short share path opens as it is, and a
     * POSIX host has no such limit, so each is left as given.
     */
    public function testOnlyALongSharePathOnWindowsIsRewrittenForPhp(): void
    {
        $longDrive = 'C:/media/' . str_repeat('a', 300) . '.mkv';
        $shortShare = '//nas/media/Movies/A.mkv';
        $longShare = '//nas/media/' . str_repeat('a', 300) . '.mkv';

        self::assertSame($longDrive, WindowsLongPath::forPhp($longDrive, true));
        self::assertSame($shortShare, WindowsLongPath::forPhp($shortShare, true));
        self::assertSame($longShare, WindowsLongPath::forPhp($longShare, false));
        self::assertSame($longDrive, WindowsLongPath::fromPhp($longDrive));
    }

    /** A walk root takes the device form at any length, because the paths below it grow. */
    public function testALimitOfZeroRewritesEveryShareRoot(): void
    {
        self::assertSame('//./UNC/nas/media/Movies', WindowsLongPath::forPhp('//nas/media/Movies', true, 0));
        self::assertSame('C:/media/Movies', WindowsLongPath::forPhp('C:/media/Movies', true, 0));
        self::assertSame('//./UNC/nas/media', WindowsLongPath::forPhp('//./UNC/nas/media', true, 0));
    }
}

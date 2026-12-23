<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Models\LogLevel;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class PathNormalizerTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    public function testToUnixConvertsBackslashes(): void
    {
        $this->assertSame('a/b/c', PathNormalizer::toUnix('a\\b\\c', HostPlatform::Windows));
        $this->assertSame('a/b/c', PathNormalizer::toUnix('a/b/c', HostPlatform::Windows));
    }

    /**
     * On Linux and macOS a backslash is a character a name may hold, so a folder named
     * `Back\Slash Show` stays one folder, while a path in the Windows form, as a Windows service
     * reports it, still turns its backslashes into slashes on every host.
     */
    #[DataProvider('posixHosts')]
    public function testABackslashStaysInAPosixName(HostPlatform $host): void
    {
        $path = '/srv/media/tv/Back\\Slash Show (2021)/Season 01/Part\\One.mkv';

        self::assertSame($path, PathNormalizer::toUnix($path, $host));
        self::assertSame(['srv', 'media', 'tv', 'Back\\Slash Show (2021)', 'Season 01', 'Part\\One.mkv'], PathNormalizer::segments($path, $host));
        self::assertSame('Part\\One.mkv', PathNormalizer::baseName($path, $host));
        self::assertSame('D:/TV/Show/Season 01', PathNormalizer::toUnix('D:\\TV\\Show\\Season 01', $host));
        self::assertSame('//nas/media/TV', PathNormalizer::toUnix('\\\\nas\\media\\TV', $host));
    }

    /** @return iterable<string, array{HostPlatform}> */
    public static function posixHosts(): iterable
    {
        yield 'Linux' => [HostPlatform::Linux];
        yield 'macOS' => [HostPlatform::MacOs];
    }

    /** A path another program gave is read by its own start, whatever system Tabularr runs on. */
    public function testTheNameInAnotherProgramsPathIsReadByThePathsStart(): void
    {
        self::assertSame('AC\\DC.mkv', PathNormalizer::serviceBaseName('/tv/AC\\DC.mkv'));
        self::assertSame('Show', PathNormalizer::serviceBaseName('D:\\TV\\Show\\'));
        self::assertSame('Show', PathNormalizer::serviceBaseName('\\\\nas\\TV\\Show'));
        self::assertSame('', PathNormalizer::serviceBaseName(''));
    }

    /** On Windows every backslash is a separator, as it was before. */
    public function testEveryBackslashIsASeparatorOnWindows(): void
    {
        self::assertSame(['Media', 'Back', 'Slash Show'], PathNormalizer::segments('\\Media\\Back\\Slash Show\\', HostPlatform::Windows));
        self::assertSame('Slash Show', PathNormalizer::baseName('C:\\Media\\Back\\Slash Show', HostPlatform::Windows));
        self::assertSame('', PathNormalizer::baseName('/', HostPlatform::Windows));
    }

    /**
     * A name a person types holds a separator when it holds a slash, or a backslash on Windows,
     * because a Linux or macOS name may hold a backslash and a rename may keep it.
     */
    public function testANameHoldsABackslashAsASeparatorOnlyOnWindows(): void
    {
        self::assertFalse(PathNormalizer::holdsASeparator('Back\\Slash Show - S01E01.mkv', HostPlatform::Linux));
        self::assertFalse(PathNormalizer::holdsASeparator('Back\\Slash Show - S01E01.mkv', HostPlatform::MacOs));
        self::assertTrue(PathNormalizer::holdsASeparator('Back\\Slash Show - S01E01.mkv', HostPlatform::Windows));
        self::assertTrue(PathNormalizer::holdsASeparator('Season 01/S01E01.mkv', HostPlatform::Linux));
        self::assertTrue(PathNormalizer::holdsASeparator('Season 01/S01E01.mkv', HostPlatform::Windows));
        self::assertFalse(PathNormalizer::holdsASeparator('S01E01.mkv', HostPlatform::Windows));
    }

    /** A new name in the same folder is a rename, and any other folder is a move. */
    public function testSameFolderComparesTheFoldersOnly(): void
    {
        self::assertSame(
            [true, true, false, false, false],
            [
                PathNormalizer::sameFolder('/media/tv/Show/A [x].mkv', '/media/tv/Show/A.mkv'),
                PathNormalizer::sameFolder('C:\\Media\\Show\\A.mkv', 'C:/Media/Show/B.mkv'),
                PathNormalizer::sameFolder('/media/tv/Show/A.mkv', '/media/tv/Show/Season 01/A.mkv'),
                PathNormalizer::sameFolder('/media/tv/Show/A.mkv', '/media/tv/Other/A.mkv'),
                PathNormalizer::sameFolder('/media/tv/Show/A.mkv', '/media/tv/show/A.mkv'),
            ],
        );
    }

    public function testStripTrailingSlashCollapsesRootToEmpty(): void
    {
        $this->assertSame('/media/tv', PathNormalizer::stripTrailingSlash('/media/tv/'));
        $this->assertSame('', PathNormalizer::stripTrailingSlash('/'));
        $this->assertSame('/media/tv', PathNormalizer::stripTrailingSlash('/media/tv'));
    }

    public function testNormalizeIsIdempotent(): void
    {
        $once = PathNormalizer::normalize('D:\\media\\tv\\');
        $this->assertSame('D:/media/tv', $once);
        $this->assertSame($once, PathNormalizer::normalize($once));
    }

    /**
     * A name is stored as the filesystem spells it. Trimming it stored a file that does not
     * exist, and every later scan re-added it or renamed it to itself, as the lab found.
     */
    #[DataProvider('namesTheFilesystemAllows')]
    public function testNormalizeKeepsEveryCharacterOfAName(string $name): void
    {
        $path = '/media/Show (2020)/' . $name;

        self::assertSame(
            [$path, 'D:/media/Show (2020)/' . $name],
            [PathNormalizer::normalize($path), PathNormalizer::normalize('D:\\media\\Show (2020)\\' . $name)],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function namesTheFilesystemAllows(): iterable
    {
        yield 'trailing space' => ['S01E19 - Trailing Space.mkv '];
        yield 'leading space' => [' S01E20 - Leading Space.mkv'];
        yield 'trailing dot' => ['S01E21 - Trailing Dot.mkv.'];
        yield 'trailing tab' => ["S01E22 - Tab.mkv\t"];
        yield 'folder with a trailing space' => ['Season 01 /S01E01.mkv'];
    }

    /** Two names that differ only by a trailing space or dot stay two paths. */
    public function testNamesThatDifferOnlyByASpaceOrADotStayApart(): void
    {
        $names = ['/m/E01.mkv', '/m/E01.mkv ', '/m/E01.mkv.', '/m/ E01.mkv', '/m/Show', '/m/Show '];

        self::assertSame($names, array_map(PathNormalizer::normalize(...), $names));
        self::assertSame(
            [false, false, false],
            [
                PathNormalizer::equalsOnDisk('/m/E01.mkv', '/m/E01.mkv '),
                PathNormalizer::isDescendantOrSelf('/m/Show /E01.mkv', '/m/Show'),
                PathNormalizer::isAncestorOrEqualOnDisk('/m/Show', '/m/Show /E01.mkv'),
            ],
        );
    }

    /** A path of whitespace alone names nothing, and the filesystem root keeps its old answer. */
    public function testWhitespaceAloneNormalizesToNothing(): void
    {
        self::assertSame(
            ['', '', '', true, false],
            [
                PathNormalizer::normalize('   '),
                PathNormalizer::normalize("\t\n"),
                PathNormalizer::normalize('/'),
                PathNormalizer::isBlank(" \t"),
                PathNormalizer::isBlank('/media/ '),
            ],
        );
    }

    /** A given path keeps the space at the end of its last name and drops a line break and a leading space. */
    public function testAPathAsGivenKeepsASpaceAtTheEndOfAName(): void
    {
        self::assertSame(
            ['/media/Show /', '/media/Show /e1.mkv ', '/media/Show', ''],
            [
                PathNormalizer::asGiven('/media/Show /'),
                PathNormalizer::asGiven("  /media/Show /e1.mkv \r\n"),
                PathNormalizer::asGiven("/media/Show\n"),
                PathNormalizer::asGiven(" \t\n"),
            ],
        );
    }

    /**
     * A name joins a folder with `/` whatever the host, so a share folder and a sidecar's name
     * read as one spelling in a sentence and in the stored row.
     */
    public function testJoinUsesTheCanonicalSeparatorForEveryRoot(): void
    {
        self::assertSame('//nas/media/Show/Season 01/E01.en.ass', PathNormalizer::join('//nas/media/Show/Season 01', 'E01.en.ass'));
        self::assertSame('//nas/media/Show/Season 01/E01.en.ass', PathNormalizer::join('\\\\nas\\media\\Show\\Season 01\\', 'E01.en.ass'));
        self::assertSame('C:/Media/E01.mkv', PathNormalizer::join('C:\\Media', 'E01.mkv'));
        self::assertSame('/E01.mkv', PathNormalizer::join('/', 'E01.mkv'));
        self::assertSame('/tv/Show /E01.mkv ', PathNormalizer::join('/tv/Show ', 'E01.mkv '));
        self::assertSame('E01.mkv', PathNormalizer::join('  ', 'E01.mkv'));
    }

    public function testIsAbsoluteRecognizesPosixDriveAndUncForms(): void
    {
        $this->assertTrue(PathNormalizer::isAbsolute('/media/shows'));
        $this->assertTrue(PathNormalizer::isAbsolute('C:\\Media'));
        $this->assertTrue(PathNormalizer::isAbsolute('C:/'));
        $this->assertTrue(PathNormalizer::isAbsolute('\\\\nas\\media'));
        $this->assertFalse(PathNormalizer::isAbsolute('relative/path'));
    }

    public function testIsDescendantOrSelf(): void
    {
        $this->assertTrue(PathNormalizer::isDescendantOrSelf('/media/tv', '/media/tv'));
        $this->assertTrue(PathNormalizer::isDescendantOrSelf('/media/tv/Show/ep.mkv', '/media/tv'));
        $this->assertTrue(PathNormalizer::isDescendantOrSelf('D:\\media\\tv\\Show', 'D:/media/tv/'));
        $this->assertFalse(PathNormalizer::isDescendantOrSelf('/media/tvshows', '/media/tv'));
        $this->assertFalse(PathNormalizer::isDescendantOrSelf('/media', '/media/tv'));
        $this->assertFalse(PathNormalizer::isDescendantOrSelf('/media/tv', ''));
    }

    public function testPathsOverlapIsCaseInsensitiveAndSymmetric(): void
    {
        $this->assertTrue(PathNormalizer::pathsOverlap('/media/TV', '/media/tv/Show'));
        $this->assertTrue(PathNormalizer::pathsOverlap('/media/tv/Show', '/media/TV'));
        $this->assertTrue(PathNormalizer::pathsOverlap('/media/tv', '/media/tv'));
        $this->assertFalse(PathNormalizer::pathsOverlap('/media/tv', '/media/movies'));
        $this->assertFalse(PathNormalizer::pathsOverlap('/media/tv', ''));
    }

    //  On-disk identity (case-folds on a case-insensitive FS)
    // These replace the retired PathComparison. Case-fold assertions are gated on
    // DIRECTORY_SEPARATOR so the suite is correct on both Windows and Linux.

    private function isCaseInsensitiveFs(): bool
    {
        return DIRECTORY_SEPARATOR === '\\';
    }

    public function testOnDiskKeyCanonicalisesSeparatorsAndTrailingSlash(): void
    {
        $this->assertSame(
            PathNormalizer::onDiskKey('D:/media/tv/Show'),
            PathNormalizer::onDiskKey('D:\\media\\tv\\Show\\'),
        );
    }

    public function testOnDiskKeyFoldsCaseOnlyOnCaseInsensitiveFs(): void
    {
        if ($this->isCaseInsensitiveFs()) {
            $this->assertSame('/media/tv/show', PathNormalizer::onDiskKey('/media/TV/Show'));
            return;
        }
        $this->assertSame('/media/TV/Show', PathNormalizer::onDiskKey('/media/TV/Show'));
    }

    /** A stated host decides the fold, whatever machine runs the test. */
    public function testOnDiskKeyFoldsForAStatedWindowsHostOnly(): void
    {
        $this->assertSame('d:/tv/show/ep.mkv', PathNormalizer::onDiskKey('D:\\TV\\Show\\EP.mkv', HostPlatform::Windows));
        $this->assertSame('D:/TV/Show/EP.mkv', PathNormalizer::onDiskKey('D:\\TV\\Show\\EP.mkv', HostPlatform::Linux));
    }

    /**
     *  The fold is UTF-8 aware, because the filesystems it models are.
     *
     * It was byte-wise `strtolower()`, which folds ASCII and nothing else. So `Médias`
     * and `MÉDIAS`, one directory to NTFS, were two to us. A library whose accented
     * spelling differed from the share's therefore owned none of its own files, and the
     * scan would then tell the user to check library paths that look identical on screen.
     */
    public function testOnDiskKeyFoldsNonAsciiCaseToo(): void
    {
        if (!$this->isCaseInsensitiveFs()) {
            $this->assertSame('/media/MÉDIAS', PathNormalizer::onDiskKey('/media/MÉDIAS'));
            return;
        }

        $this->assertSame(
            PathNormalizer::onDiskKey('/media/médias/été'),
            PathNormalizer::onDiskKey('/media/MÉDIAS/ÉTÉ'),
        );
        $this->assertTrue(PathNormalizer::equalsOnDisk('/media/Médias', '/media/MÉDIAS'));
        $this->assertTrue(PathNormalizer::isAncestorOrEqualOnDisk('/media/MÉDIAS', '/media/médias/Show/ep.mkv'));
    }

    /**
     * pathsOverlap() folds on EVERY platform. It is a config-time guard against writing
     * the same tree twice, where refusing an overlap a case-sensitive filesystem would
     * have tolerated is the safe direction.
     */
    public function testPathsOverlapFoldsNonAsciiOnEveryPlatform(): void
    {
        $this->assertTrue(PathNormalizer::pathsOverlap('/media/MÉDIAS', '/media/médias/Show'));
    }

    public function testEqualsOnDiskIgnoresSeparatorAndTrailingSlash(): void
    {
        $this->assertTrue(PathNormalizer::equalsOnDisk('D:/media/tv/Show', 'D:\\media\\tv\\Show\\'));
        $this->assertFalse(PathNormalizer::equalsOnDisk('/media/tv/Show', '/media/tv/Other'));
    }

    public function testEqualsOnDiskCaseSensitivityFollowsPlatform(): void
    {
        $this->assertSame(
            $this->isCaseInsensitiveFs(),
            PathNormalizer::equalsOnDisk('/media/tv/Show', '/media/tv/show'),
        );
    }

    /** A Windows service path is keyed folded on every host, and a POSIX one keeps its case. */
    public function testServicePathKeyFoldsOnlyAWindowsPath(): void
    {
        self::assertSame(PathNormalizer::servicePathKey('D:\\Media\\TV\\Show'), PathNormalizer::servicePathKey('d:/media/tv/show'));
        self::assertSame(PathNormalizer::servicePathKey('//NAS/Media/Show'), PathNormalizer::servicePathKey('//nas/media/show'));
        self::assertSame('d:/média/tv', PathNormalizer::servicePathKey('D:/MÉDIA/TV/'));
        self::assertNotSame(PathNormalizer::servicePathKey('/media/TV/Show'), PathNormalizer::servicePathKey('/media/tv/show'));
        self::assertSame('/media/TV/Show', PathNormalizer::servicePathKey('/media/TV/Show/'));
    }

    /**
     * A service builds a series folder from its composed title while Finder stores the
     * folder decomposed, so both service keys compose on every host. Measured with Sonarr
     * 4.0.20 on macOS 27 on 2026-11-11.
     */
    public function testBothServiceKeysComposeTheUnicodeForm(): void
    {
        $composed = "/tv/Pok\u{e9}mon Concierge/Season 01";
        $decomposed = "/tv/Poke\u{301}mon Concierge/Season 01";

        self::assertSame(PathNormalizer::servicePathKey($composed), PathNormalizer::servicePathKey($decomposed));
        self::assertSame($composed, PathNormalizer::servicePathKey($decomposed));
        self::assertSame(PathNormalizer::remoteMatchKey($composed), PathNormalizer::remoteMatchKey($decomposed));
        self::assertSame("d:/tv/pok\u{e9}mon concierge", PathNormalizer::servicePathKey("D:\\TV\\Poke\u{301}mon Concierge"));
    }

    /** A name that is not valid UTF-8 has no Unicode form, so it keeps its bytes. */
    public function testComposedKeepsBytesThatAreNotUtf8(): void
    {
        self::assertSame("/tv/caf\xE9", PathNormalizer::composed("/tv/caf\xE9"));
        self::assertSame('/tv/Show', PathNormalizer::composed('/tv/Show'));
    }

    public function testIsWindowsPathRecognizesADriveOrAUncShare(): void
    {
        self::assertTrue(PathNormalizer::isWindowsPath('D:/Media'));
        self::assertTrue(PathNormalizer::isWindowsPath('d:'));
        self::assertTrue(PathNormalizer::isWindowsPath('//nas/media'));
        self::assertFalse(PathNormalizer::isWindowsPath('/media/tv'));
        self::assertFalse(PathNormalizer::isWindowsPath('D:media'));
    }

    /** A share or a drive-letter path goes to its service with backslashes, and a POSIX path as it is. */
    public function testSpelledForServiceUsesBackslashesForAWindowsPathOnly(): void
    {
        self::assertSame('\\\\nas\\media\\Show', PathNormalizer::spelledForService('//nas/media/Show'));
        self::assertSame('D:\\Media\\Show', PathNormalizer::spelledForService('D:/Media/Show'));
        self::assertSame('/srv/media/Show', PathNormalizer::spelledForService('/srv/media/Show'));
    }

    public function testIsAncestorOrEqualOnDisk(): void
    {
        $this->assertTrue(PathNormalizer::isAncestorOrEqualOnDisk('/media/tv', '/media/tv'));
        $this->assertTrue(PathNormalizer::isAncestorOrEqualOnDisk('/media/tv', '/media/tv/Show/ep.mkv'));
        $this->assertTrue(PathNormalizer::isAncestorOrEqualOnDisk('D:/media/tv', 'D:\\media\\tv\\Show'));
        $this->assertFalse(PathNormalizer::isAncestorOrEqualOnDisk('/media/tv', '/media/tvshows'));
        $this->assertFalse(PathNormalizer::isAncestorOrEqualOnDisk('/media/tv/Show', '/media/tv'));
    }

    public function testIsAncestorOrEqualOnDiskCaseSensitivityFollowsPlatform(): void
    {
        $this->assertSame(
            $this->isCaseInsensitiveFs(),
            PathNormalizer::isAncestorOrEqualOnDisk('/media/TV', '/media/tv/Show'),
        );
    }

    /**
     * The defect this exists for: the app joins path pieces with '/', so a Windows
     * path arrives at a view half-converted.
     */
    public function testForDisplaySettlesAWindowsPathOnOneSeparator(): void
    {
        $this->assertSame(
            'C:\\ProgramData\\Tabularr\\logs',
            PathNormalizer::forDisplay('C:\\ProgramData\\Tabularr/logs'),
        );
        $this->assertSame('D:\\Media\\Movies', PathNormalizer::forDisplay('D:/Media/Movies'));
        $this->assertSame('\\\\nas\\media\\Movies', PathNormalizer::forDisplay('\\\\nas\\media/Movies'));
        $this->assertSame('C:\\', PathNormalizer::forDisplay('C:/'));
    }

    public function testForDisplayIsIdempotent(): void
    {
        $once = PathNormalizer::forDisplay('D:/Media/Movies');
        $this->assertSame($once, PathNormalizer::forDisplay($once));
    }

    /**
     * One-way by design. A backslash is a legal character in a POSIX filename, so
     * rewriting the separators of a `/`-rooted path would name a different file.
     * On Linux and a Mac `//nas/media` is such a path, whatever it looks like to a Windows reader.
     */
    public function testForDisplayNeverRewritesAPosixPath(): void
    {
        $this->assertSame('/media/tv/Show', PathNormalizer::forDisplay('/media/tv/Show'));
        $this->assertSame('/media/AC\\DC/Live.mkv', PathNormalizer::forDisplay('/media/AC\\DC/Live.mkv'));
        $this->assertSame('//nas/media/Movies', PathNormalizer::forDisplay('//nas/media/Movies', HostPlatform::Linux));
        $this->assertSame('//nas/media/Movies', PathNormalizer::forDisplay('//nas/media/Movies', HostPlatform::MacOs));
        $this->assertSame('/', PathNormalizer::displaySeparator('//nas/media', HostPlatform::Linux));
        $this->assertSame('', PathNormalizer::forDisplay(''));
    }

    /**
     * On a Tabularr that runs on Windows, a share entered as `\\nas\media` is stored as
     * `//nas/media`, so it is shown with backslashes again, as the person typed it.
     */
    public function testForDisplayShowsAShareWithBackslashesOnWindows(): void
    {
        $this->assertSame('\\\\nas\\media\\Movies', PathNormalizer::forDisplay('//nas/media/Movies', HostPlatform::Windows));
        $this->assertSame('\\\\nas\\media', PathNormalizer::forDisplay(PathNormalizer::normalize('\\\\nas\\media'), HostPlatform::Windows));
        $this->assertSame('\\', PathNormalizer::displaySeparator('//nas/media', HostPlatform::Windows));
        $this->assertSame('/media/tv', PathNormalizer::forDisplay('/media/tv', HostPlatform::Windows));
    }

    /**
     * A relative path has no root to read, so it keeps the neutral separator.
     * "media/tv" is not evidence of a Windows path.
     */
    public function testForDisplayLeavesARootlessPathAlone(): void
    {
        $this->assertSame('media/tv/Show', PathNormalizer::forDisplay('media/tv/Show'));
        $this->assertSame('/', PathNormalizer::displaySeparator('media/tv/Show'));
    }

    public function testDisplaySeparatorFollowsThePathsOwnRoot(): void
    {
        $this->assertSame('\\', PathNormalizer::displaySeparator('D:/Media'));
        $this->assertSame('\\', PathNormalizer::displaySeparator('D:'));
        $this->assertSame('\\', PathNormalizer::displaySeparator('\\\\nas\\media'));
        $this->assertSame('/', PathNormalizer::displaySeparator('/mnt/media'));
        $this->assertSame('/', PathNormalizer::displaySeparator(''));
    }

    /**
     * Display is not identity: what is shown never becomes what is stored or
     * compared, so the canonical form has to survive a round trip through it.
     */
    public function testForDisplayDoesNotDisturbTheCanonicalForm(): void
    {
        $stored = PathNormalizer::normalize('D:\\Media\\Movies\\');
        $this->assertSame('D:/Media/Movies', $stored);
        $this->assertSame($stored, PathNormalizer::normalize(PathNormalizer::forDisplay($stored)));
    }

    //  resolveReal(): realpath() may resolve, it may not re-case
    //
    // The bug these pin: on Windows realpath() also rewrites a path into the casing
    // the filesystem holds, so a walk root came back cased differently from the
    // library that configured it, and every file discovered under it was refused for
    // having no owning library. 942 files walked, 0 indexed, run reported a success.

    /** Off Windows a path lands where realpath() says. */
    public function testLandingPathIsTheRealPathOffWindows(): void
    {
        $dir = $this->makeTempDir();

        $this->assertSame(PathNormalizer::realpathAnyLength($dir), PathNormalizer::landingPath($dir, HostPlatform::Linux));
        $this->assertFalse(PathNormalizer::landingPath($dir . '/missing', HostPlatform::Linux));
    }

    /** On Windows a junction to a volume name lands at its target, which realpath() leaves as written. */
    public function testLandingPathFollowsAJunctionToAVolumeName(): void
    {
        $dir = PathNormalizer::toUnix($this->makeTempDir());
        mkdir($dir . '/outside');
        file_put_contents($dir . '/outside/real.srt', 'real');
        $this->createVolumeNameJunction($dir . '/outside', $dir . '/byvolume');

        $landing = PathNormalizer::landingPath($dir . '/byvolume/real.srt');

        $this->assertIsString($landing);
        $this->assertTrue(PathNormalizer::equalsOnDisk($dir . '/outside/real.srt', $landing), $landing);
        $this->assertTrue(PathNormalizer::equalsOnDisk($dir . '/byvolume/real.srt', (string) realpath($dir . '/byvolume/real.srt')), 'realpath() keeps the junction');
    }

    /** A link's target is followed to the end, through a folder link and through a second link. */
    public function testLandingPathFollowsEveryLinkToTheEnd(): void
    {
        $dir = PathNormalizer::toUnix($this->makeTempDir());
        mkdir($dir . '/outside');
        mkdir($dir . '/lib');
        file_put_contents($dir . '/outside/real.srt', 'real');
        $this->createDirectoryLink(PHP_OS_FAMILY === 'Windows' ? 'junction' : 'symlink', $dir . '/outside', $dir . '/lib/jn');
        if (!@symlink($dir . '/lib/jn/real.srt', $dir . '/lib/chain.srt') || !@symlink($dir . '/outside/real.srt', $dir . '/lib/first.srt')
            || !@symlink($dir . '/lib/first.srt', $dir . '/lib/second.srt')) {
            $this->markTestSkipped('Cannot create a file symlink here.');
        }

        foreach (['chain.srt', 'second.srt', 'jn/real.srt'] as $name) {
            $landing = PathNormalizer::landingPath($dir . '/lib/' . $name);
            $this->assertIsString($landing, $name);
            $this->assertTrue(PathNormalizer::equalsOnDisk($dir . '/outside/real.srt', $landing), $name . ' lands at ' . $landing);
        }
        $this->assertFalse(PathNormalizer::landingPath($dir . '/lib/missing.srt'));
    }

    /** On Windows readlink() names every file, so a host where it names only links stands in for a file Windows cannot name. */
    public function testLandingPathIsFalseForAFileWindowsCannotName(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('readlink() names every file on Windows.');
        }
        $dir = $this->makeTempDir();
        file_put_contents($dir . '/plain.srt', 'plain');

        $this->assertFalse(PathNormalizer::landingPath($dir . '/plain.srt', HostPlatform::Windows));
    }

    /** A path within MAX_PATH, or any path off Windows, gets realpath()'s own answer. */
    public function testRealpathAnyLengthIsRealpathForAnOrdinaryPath(): void
    {
        $dir = $this->makeTempDir();

        $this->assertSame(realpath($dir), PathNormalizer::realpathAnyLength($dir));
        $this->assertFalse(PathNormalizer::realpathAnyLength($dir . '/missing'));
    }

    /**
     * A share path past MAX_PATH resolves, and comes back as `\\server\share\...` rather than
     * the device spelling PHP resolved it in. The administrative share stands in for a NAS.
     */
    #[Group('long-share-path')]
    public function testRealpathAnyLengthResolvesALongSharePathInTheShareSpelling(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('MAX_PATH and the device spelling are Windows behavior.');
        }
        $dir = PathNormalizer::toUnix($this->makeTempDir());
        $relative = '/' . implode('/', array_fill(0, 4, str_repeat('d', 60)));
        mkdir($dir . $relative, 0777, true);
        $share = '//localhost/' . strtoupper($dir[0]) . '$' . substr($dir, 2) . $relative;
        if (!is_dir(WindowsLongPath::forPhp($share))) {
            $this->markTestSkipped('This account cannot open the administrative share, or this PHP build opens no long device spelling.');
        }

        $real = PathNormalizer::realpathAnyLength($share);

        $this->assertIsString($real);
        $this->assertTrue(PathNormalizer::equalsOnDisk($share, $real), (string) $real);
        $this->assertStringStartsWith('\\\\', $real);
        $this->assertStringNotContainsString('\\\\.\\UNC', $real);
    }

    public function testResolveRealIsFalseForAPathThatIsNotOnDisk(): void
    {
        $this->assertFalse(PathNormalizer::resolveReal(sys_get_temp_dir() . '/tabularr-no-such-dir-' . uniqid('', true)));
    }

    /**
     * A drop-in for realpath(): same answer, whenever realpath was not re-casing.
     * This is what keeps an install that already has rows from seeing its whole
     * library as new files at re-spelled paths.
     */
    public function testResolveRealMatchesRealpathWhenTheCallerAlreadyUsedTheOnDiskCasing(): void
    {
        $dir = $this->makeTempDir();

        $this->assertSame(realpath($dir), PathNormalizer::resolveReal($dir));
    }

    public function testResolveRealDropsATrailingSeparator(): void
    {
        $dir = $this->makeTempDir();

        $this->assertSame(realpath($dir), PathNormalizer::resolveReal($dir . '/'));
    }

    /**
     *  The reported defect, reduced to one call. On a case-insensitive filesystem a
     * differently-cased spelling names the same directory, so the caller's CASING must
     * survive. While the separators stay realpath's, since those are inherited by
     * every stored path and changing them is a migration, not a resolve. On Linux the
     * two spellings are two different directories and the miscased one does not exist.
     */
    public function testResolveRealDoesNotRecaseAPathThatNamesTheSameDirectory(): void
    {
        $dir = $this->makeTempDir();
        $miscased = strtoupper(PathNormalizer::normalize($dir));

        if (!$this->isCaseInsensitiveFs()) {
            $this->assertFalse(PathNormalizer::resolveReal($miscased));
            return;
        }

        $resolved = (string) PathNormalizer::resolveReal($miscased);

        $this->assertSame(strtoupper(str_replace('/', DIRECTORY_SEPARATOR, PathNormalizer::normalize($dir))), $resolved);
        // …and the real bug is that plain realpath() does NOT keep it. This is what
        // the scan's walk root used to be built from.
        $this->assertNotSame($resolved, (string) realpath($miscased));
    }

    /** The separator convention is realpath's, not the caller's. */
    public function testResolveRealKeepsRealpathsSeparatorConvention(): void
    {
        $dir = $this->makeTempDir();

        $this->assertSame(
            realpath($dir),
            PathNormalizer::resolveReal(PathNormalizer::normalize($dir)),
            'a forward-slashed request must still come back in realpath\'s native form',
        );
    }

    /**
     * The half of realpath() that IS wanted stays intact: when it genuinely resolved
     * something. Here a `..`. Its answer names a different path than the caller
     * asked about, and that answer wins.
     */
    public function testResolveRealStillResolvesTraversal(): void
    {
        $dir = PathNormalizer::normalize($this->makeTempDir());
        $viaParent = $dir . '/../' . basename($dir);

        $this->assertTrue(PathNormalizer::equalsOnDisk($dir, (string) PathNormalizer::resolveReal($viaParent)));
        $this->assertStringNotContainsString('..', (string) PathNormalizer::resolveReal($viaParent));
    }

    private function makeTempDir(): string
    {
        return $this->createTemporaryDirectory('tabularr-resolve-real');
    }
    //  overlap boundary found unheld by mutation testing

    /**
     * Containment is compared on a SEPARATOR boundary. Drop the '/' from either
     * prefix test and `/media/movies2` reads as living inside `/media/movies`, so the
     * config guard refuses two perfectly legal sibling library paths. The silent
     * prefix miss this codebase has hit before.
     */
    public function testOverlapNeedsAFullPathSegmentNotAStringPrefix(): void
    {
        self::assertTrue(PathNormalizer::pathsOverlap('/media/movies', '/media/movies'));
        self::assertTrue(PathNormalizer::pathsOverlap('/media/movies', '/media/movies/kids'));
        self::assertTrue(PathNormalizer::pathsOverlap('/media/movies/kids', '/media/movies'));

        // Siblings that merely share a textual prefix do NOT overlap.
        self::assertFalse(PathNormalizer::pathsOverlap('/media/movies', '/media/movies2'));
        self::assertFalse(PathNormalizer::pathsOverlap('/media/movies2', '/media/movies'));
        self::assertFalse(PathNormalizer::pathsOverlap('/media/movies', '/media/moviesx/kids'));
    }

    public function testOverlapIgnoresBlankPaths(): void
    {
        self::assertFalse(PathNormalizer::pathsOverlap('', '/media'));
        self::assertFalse(PathNormalizer::pathsOverlap('/media', ''));
    }

    /**
     * A drive letter is only a drive letter at the START of the path. Without the
     * anchor, any path containing something like `x C:/` further along would be read
     * as absolute.
     */
    public function testADriveLetterOnlyCountsAtTheStart(): void
    {
        self::assertTrue(PathNormalizer::isAbsolute('C:/media'));
        self::assertTrue(PathNormalizer::isAbsolute('C:'));
        self::assertFalse(PathNormalizer::isAbsolute('media/C:/x'));
        self::assertFalse(PathNormalizer::isAbsolute('xC:/media'));
    }

    /**
     * "Windows-rooted" means rooted. The drive letter has to be at the front. A POSIX
     * path that merely contains a colon after a letter (a directory may legally be named
     * `c:` there) keeps its own separators rather than being rewritten with backslashes.
     */
    public function testADriveLetterMustBeAtTheStartToMakeAPathWindowsRooted(): void
    {
        self::assertSame('/srv/media/c:/odd', PathNormalizer::forDisplay('/srv/media/c:/odd'));
        self::assertSame('C:\\media\\odd', PathNormalizer::forDisplay('C:/media/odd'));
    }

    // collapseTraversal()

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function traversalCases(): iterable
    {
        yield 'nothing to collapse' => ['/media/shows/Season 01', '/media/shows/Season 01'];
        yield 'a single step up' => ['/media/shows/Season 01/..', '/media/shows'];
        yield 'two steps up' => ['/media/shows/../../Windows', '/Windows'];
        yield 'a dot segment' => ['/media/./shows', '/media/shows'];
        yield 'up and back down' => ['/media/shows/S01/../S02', '/media/shows/S02'];
        yield 'doubled separators' => ['/media//shows', '/media/shows'];
        yield 'backslashes' => ['C:\\media\\shows\\..\\movies', 'C:/media/movies'];
        yield 'a drive root survives' => ['C:/media/../..', 'C:/'];
        yield 'a UNC host survives' => ['//server/share/a/..', '//server/share'];
        yield 'a posix root survives' => ['/../..', '/'];
        yield 'a relative path keeps what it cannot pop' => ['../../x', '../../x'];
        yield 'a relative path pops what it can' => ['a/b/../c', 'a/c'];
        yield 'empty stays empty' => ['', ''];
    }

    /**
     * Traversal is read out of a path without asking the filesystem, which is what lets a
     * containment check run over a launch naming thousands of files. See
     * {@see \App\Core\Utils\PathGuard::isAllowed()}.
     */
    #[DataProvider('traversalCases')]
    public function testCollapseTraversal(string $input, string $expected): void
    {
        self::assertSame($expected, PathNormalizer::collapseTraversal($input));
    }

    /**
     * It resolves the path and never touches the disk, so it answers the same for a path
     * that is not there as for one that is. `resolveReal()` is the method that needs the
     * filesystem, and the reason this one exists is that it must not.
     */
    public function testCollapseTraversalAnswersForAPathThatIsNotOnDisk(): void
    {
        self::assertSame(
            '/nowhere/at/all',
            PathNormalizer::collapseTraversal('/nowhere/here/../at/all'),
        );
    }

    /** A remote spelling matches in any case and slash style, accented letters included. */
    public function testRemoteMatchKeyFoldsCaseOnEveryHost(): void
    {
        self::assertSame(
            PathNormalizer::remoteMatchKey('D:/media/Médias/Film.mkv'),
            PathNormalizer::remoteMatchKey('d:\\MEDIA\\MÉDIAS\\film.MKV'),
        );
        self::assertSame('/media/médias/film.mkv', PathNormalizer::remoteMatchKey('/media/Médias/Film.mkv/'));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function remoteRoots(): iterable
    {
        yield 'a drive in another case' => ['D:/Media/Film.mkv', 'd:/media', true];
        yield 'a UNC share in another case' => ['//NAS/share/Film.mkv', '//nas/Share', true];
        yield 'an accented Windows folder' => ['D:/MÉDIAS/Film.mkv', 'D:/Médias', true];
        yield 'the root itself' => ['D:/Media', 'd:/media', true];
        yield 'a root with a trailing slash' => ['D:/Media/Film.mkv', 'd:/media/', true];
        yield 'a longer sibling folder' => ['D:/MediaX/Film.mkv', 'd:/media', false];
        yield 'a POSIX root in another case' => ['/Data/Film.mkv', '/data', false];
        yield 'a POSIX root in its own case' => ['/data/Film.mkv', '/data', true];
        yield 'the filesystem root' => ['/data/Film.mkv', '/', true];
    }

    #[DataProvider('remoteRoots')]
    public function testIsUnderRemoteRootFoldsOnlyAWindowsRoot(string $path, string $root, bool $expected): void
    {
        self::assertSame($expected, PathNormalizer::isUnderRemoteRoot($path, $root));
    }

    public function testPathsThatDifferInAByteAreTwoOnEveryPlatform(): void
    {
        foreach (\App\Core\Platform\HostPlatform::cases() as $platform) {
            self::assertNotSame(PathNormalizer::onDiskKey("/m/Film \xE8", $platform), PathNormalizer::onDiskKey("/m/Film \xE9", $platform), $platform->name);
        }
        self::assertNotSame(PathNormalizer::remoteMatchKey("/m/Film \xE8"), PathNormalizer::remoteMatchKey("/m/Film \xE9"));
    }

    /** A NUL byte names no file on any system, and PHP 8.6 throws when a stat call is handed one. */
    public function testANulByteIsFoundAnywhereInAPath(): void
    {
        self::assertTrue(PathNormalizer::holdsNulByte("/media/a\0b.mkv"));
        self::assertTrue(PathNormalizer::holdsNulByte("\0"));
        self::assertFalse(PathNormalizer::holdsNulByte('/media/a b.mkv'));
        self::assertFalse(PathNormalizer::holdsNulByte(''));
    }

    public function testAPathWithANulByteIsRefusedAsAFailedResultThatSaysWhereItCameFrom(): void
    {
        $refused = PathNormalizer::refuseNulByte("/media/a\0b.mkv", 'The path Sonarr sent');

        self::assertTrue($refused->isFailure());
        self::assertSame(LogLevel::Warning, $refused->getLogLevel());
        self::assertStringStartsWith('The path Sonarr sent, /media/a\0b.mkv, holds a NUL byte', $refused->getMessage());
        self::assertStringNotContainsString("\0", $refused->getMessage());

        $kept = PathNormalizer::refuseNulByte('/media/a.mkv', 'The path Sonarr sent');
        self::assertTrue($kept->isSuccess());
        self::assertSame('/media/a.mkv', $kept->getValue());
    }

    /** realpath() throws for a NUL byte on PHP 8.5 too, so the helpers that call it answer "not on disk" instead. */
    public function testTheHelpersThatAskTheDiskAnswerNotFoundForANulByte(): void
    {
        $path = $this->createTemporaryDirectory('nul-byte') . "/a\0b";

        self::assertFalse(PathNormalizer::realpathAnyLength($path));
        self::assertFalse(PathNormalizer::resolveReal($path));
        self::assertFalse(PathNormalizer::landingPath($path, HostPlatform::Linux));
        self::assertFalse(PathNormalizer::landingPath($path, HostPlatform::Windows));
    }
}

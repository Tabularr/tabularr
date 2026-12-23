<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\PathGuard;
use PHPUnit\Framework\TestCase;

final class PathGuardTest extends TestCase
{
    //  isAllowed()
    // Path normalization now lives in PathNormalizer (see PathNormalizerTest);
    // isAllowed() delegates to it. These cases exercise the scope guard end to end.

    public function testExactPathMatchIsAllowed(): void
    {
        $libraryPaths = ['/media/shows', '/media/movies'];
        self::assertTrue(PathGuard::isAllowed('/media/shows', $libraryPaths));
    }

    public function testSubdirectoryIsAllowed(): void
    {
        $libraryPaths = ['/media/shows'];
        self::assertTrue(PathGuard::isAllowed('/media/shows/Season 01', $libraryPaths));
    }

    public function testNestedSubdirectoryIsAllowed(): void
    {
        $libraryPaths = ['/media/shows'];
        self::assertTrue(PathGuard::isAllowed('/media/shows/Season 01/Episode 01', $libraryPaths));
    }

    public function testPathOutsideLibraryIsNotAllowed(): void
    {
        $libraryPaths = ['/media/shows'];
        self::assertFalse(PathGuard::isAllowed('/media/movies', $libraryPaths));
    }

    public function testPartialPrefixIsNotAllowed(): void
    {
        // "/media/show" is NOT a parent of "/media/shows-extra"
        $libraryPaths = ['/media/shows'];
        self::assertFalse(PathGuard::isAllowed('/media/show', $libraryPaths));
    }

    public function testSiblingDirectoryWithSharedPrefixIsNotAllowed(): void
    {
        // The scope check must compare on a path-SEPARATOR boundary, not a bare string
        // prefix. "/media/shows-extra" shares the literal prefix "/media/shows" but is a
        // SIBLING directory, not a descendant. Allowing it would let a request escape
        // the library into an unrelated tree. This is the case the trailing "/" in
        // str_starts_with($normalized, $lib . '/') exists to reject; without a test for
        // it, dropping that "/" (a plausible refactor) silently opens the scope guard.
        $libraryPaths = ['/media/shows'];
        self::assertFalse(PathGuard::isAllowed('/media/shows-extra', $libraryPaths));
        self::assertFalse(PathGuard::isAllowed('/media/shows-extra/Season 01', $libraryPaths));
    }

    public function testAPathWithANulByteIsNotAllowed(): void
    {
        // No filesystem has a name with a NUL byte, and PHP's file functions throw on one.
        $libraryPaths = ['/media/shows'];
        self::assertFalse(PathGuard::isAllowed("/media/shows/a\0b.mkv", $libraryPaths));
        self::assertFalse(PathGuard::isAllowed("/media/shows\0", $libraryPaths));
    }

    public function testEmptyPathIsNotAllowed(): void
    {
        $libraryPaths = ['/media/shows'];
        self::assertFalse(PathGuard::isAllowed('', $libraryPaths));
    }

    public function testEmptyLibraryPathsDenyEverything(): void
    {
        self::assertFalse(PathGuard::isAllowed('/media/shows', []));
    }

    public function testMultipleLibraryPaths(): void
    {
        $libraryPaths = ['/media/shows', '/media/movies', '/media/music'];
        self::assertTrue(PathGuard::isAllowed('/media/shows/Season 01', $libraryPaths));
        self::assertTrue(PathGuard::isAllowed('/media/movies/Action', $libraryPaths));
        self::assertTrue(PathGuard::isAllowed('/media/music/Albums', $libraryPaths));
        self::assertFalse(PathGuard::isAllowed('/media/other', $libraryPaths));
    }

    public function testWindowsPathsWithBackslashesAreNormalizedBeforeCheck(): void
    {
        $libraryPaths = ['C:/media/shows'];
        self::assertTrue(PathGuard::isAllowed('C:\\media\\shows\\Season 01', $libraryPaths));
    }

    public function testEmptyLibraryPathInArrayIsSkipped(): void
    {
        $libraryPaths = ['', '/media/shows', ''];
        // Empty strings after normalization remain empty and are skipped
        self::assertTrue(PathGuard::isAllowed('/media/shows/Season 01', $libraryPaths));
    }

    /**
     * A library path of `/` admits nothing, in any spelling that reads as it, because a library
     * that holds the whole disk is no boundary. A path beside it still does.
     */
    public function testALibraryPathThatIsTheFilesystemRootAdmitsNothing(): void
    {
        foreach (['/', '//', '/.', '/media/..', '/media/shows/../..', '/..', '\\', ' /', ' //', ' /.', './ ', "\t/", "\0/", ' \\'] as $root) {
            self::assertFalse(PathGuard::isAllowed('/home/pat', [$root]), $root);
            self::assertFalse(PathGuard::isAllowed('/', [$root]), $root);
            self::assertFalse(PathGuard::isAllowed('//nas/share', [$root]), $root);
            self::assertTrue(PathGuard::isAllowed('/media/shows/Show', [$root, '/media/shows']), $root);
        }
    }

    public function testTrailingSlashOnLibraryPathDoesNotAffectMatch(): void
    {
        $libraryPaths = ['/media/shows/'];
        self::assertTrue(PathGuard::isAllowed('/media/shows/Season 01', $libraryPaths));
    }

    /**
     * `..` walks out of the library, and the guard used to let it.
     *
     * `PathNormalizer::normalize()` converts separators and trims, and deliberately does
     * not collapse traversal, because a stored path is compared byte-wise and must not be
     * rewritten. So `/media/shows/../../Windows/System32` still started with
     * `/media/shows/` and was admitted as a path inside the library, which is the whole of
     * what this function exists to refuse. Every route that scopes by path took that
     * answer: scan-by-path, the mediainfo and Servarr and media-server path refreshes, the
     * media detail and tree routes and the path nav.
     */
    public function testTraversalOutOfTheLibraryIsNotAllowed(): void
    {
        $libraryPaths = ['/media/shows'];

        self::assertFalse(PathGuard::isAllowed('/media/shows/../../Windows/System32', $libraryPaths));
        self::assertFalse(PathGuard::isAllowed('/media/shows/../movies', $libraryPaths));
        self::assertFalse(PathGuard::isAllowed('/media/shows/..', $libraryPaths));
        self::assertFalse(PathGuard::isAllowed('C:\\media\\shows\\..\\..\\Windows', ['C:/media/shows']));
    }

    /** Traversal that stays inside the root is still inside it. */
    public function testTraversalThatLandsBackInsideIsAllowed(): void
    {
        $libraryPaths = ['/media/shows'];

        self::assertTrue(PathGuard::isAllowed('/media/shows/Season 01/../Season 02', $libraryPaths));
        self::assertTrue(PathGuard::isAllowed('/media/shows/./Season 01', $libraryPaths));
    }

    /**
     * On Windows two spellings of one directory are one directory, and the guard refused
     * the second of them. A user whose library is configured `C:/media/shows` and who
     * reached `C:/MEDIA/SHOWS` was told the path was outside their library.
     *
     * The fold is skipped where the filesystem is case-sensitive, so this asserts the
     * platform's own rule rather than one spelling of it.
     */
    public function testCaseIsComparedTheWayTheFilesystemDoes(): void
    {
        $allowed = PathGuard::isAllowed('C:/MEDIA/SHOWS/Season 01', ['C:/media/shows']);

        self::assertSame(DIRECTORY_SEPARATOR === '\\', $allowed);
    }

    public function testAPathThatNamesNoFolderIsToldInAnySpelling(): void
    {
        // A lone backslash is the root of a drive on Windows and a name on Linux and macOS.
        foreach (['', ' ', '/', '//', ' /', ' //', ' /.', './ ', '.', '/.', '/media/..', "\t/", ...(DIRECTORY_SEPARATOR === '\\' ? ['\\'] : [])] as $path) {
            self::assertTrue(\App\Core\Utils\PathNormalizer::namesNoFolder($path), $path);
        }
        foreach (['/media', '/media/ ', 'C:/', 'C:', '//nas/share', '/ /a', '..', ...(DIRECTORY_SEPARATOR === '\\' ? [] : ['\\'])] as $path) {
            self::assertFalse(\App\Core\Utils\PathNormalizer::namesNoFolder($path), $path);
        }
    }
}

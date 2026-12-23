<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\LibraryPathSpelling;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The spelling rule a scan stores and scopes by: configured casing down to the library
 * root, the filesystem's own casing below it.
 *
 * The bug this pins is the second half of the 2026-08-16 VM install. Fixing realpath's
 * re-casing made the CALLER's spelling win, which is right when the caller is config.
 * A library-wide scan walks the configured paths. And wrong the moment the caller is a
 * user. `target_paths` also arrive from the media table's path-scan box, the API, the
 * webhook and `--dir`, so a path pasted out of Explorer (`\\VBOXSVR\Z_DRIVE\…`) walked
 * under a spelling that matched none of the rows stored under `//Vboxsvr/z_drive/…`:
 * scoped lookups came back empty, every already-indexed file classified as New, and the
 * library was inserted a second time underneath itself. Before resolveReal() existed
 * realpath's re-casing was wrong identically everywhere, so the install stayed
 * self-consistent. The fix is what made the two callers able to disagree.
 */
final class LibraryPathSpellingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private function isCaseInsensitiveFs(): bool
    {
        return DIRECTORY_SEPARATOR === '\\';
    }

    private function makeTempDir(): string
    {
        $dir = $this->createTemporaryDirectory('tabularr-spelling');

        return $dir;
    }

    /**
 * @param list<string> $paths
 * @return list<Library>
 */
    private function librariesFor(array $paths): array
    {
        $libraryPaths = [];
        foreach ($paths as $path) {
            $libraryPaths[] = new LibraryPath(PathNormalizer::normalize($path), 'movie', 1, null, false);
        }

        return [new Library('lib', 'Library', '', $libraryPaths)];
    }

    // canonicalize(): the realpath drop-in

    public function testIsFalseForAPathThatIsNotOnDisk(): void
    {
        $this->assertFalse(LibraryPathSpelling::canonicalize([], sys_get_temp_dir() . '/tabularr-no-such-' . uniqid('', true)));
    }

    public function testAnUnownedPathKeepsTheCallersSpelling(): void
    {
        $dir = $this->makeTempDir();

        // No library owns it, so there is no authority to defer to. ResolveReal()'s rule,
        // unchanged. Re-CASING here would be the ORIGINAL bug. (Separators are a different
        // question and always answer the same way; see testTheAnswerIsAlwaysInTheStoredConvention.)
        $this->assertSame(
            PathNormalizer::normalize((string) realpath($dir)),
            LibraryPathSpelling::canonicalize([], $dir),
        );
    }

    /**
 * The LIBRARY ROOT is the casing that must not move: it is the walk root every
 * library-wide scan uses, so every stored path is written from it. An install that
 * already has rows would otherwise see its whole library relocate.
 */
    public function testTheLibraryRootCasingIsNeverMoved(): void
    {
        $dir = $this->makeTempDir();

        $this->assertSame(
            PathNormalizer::normalize((string) realpath($dir)),
            LibraryPathSpelling::canonicalize($this->librariesFor([$dir]), $dir),
        );
    }

    /**
 * The defect, reduced to one call: the user types the filesystem's casing, and the
 * answer comes back in CONFIG's. Because that is what the stored rows carry.
 */
    public function testATypedPathIsRespelledOntoTheConfiguredLibraryRoot(): void
    {
        $dir = $this->makeTempDir();
        $configured = PathNormalizer::normalize($dir);
        $typed = strtoupper($configured);

        if (!$this->isCaseInsensitiveFs()) {
            // Two different directories on Linux, and the miscased one does not exist.
            $this->assertFalse(LibraryPathSpelling::canonicalize($this->librariesFor([$dir]), $typed));
            return;
        }

        $canonical = (string) LibraryPathSpelling::canonicalize($this->librariesFor([$dir]), $typed);

        $this->assertSame($configured, $canonical);
        // …and this is the half that was broken: left to itself the resolve keeps the
        // caller's shout, which matches no stored row.
        $this->assertNotSame($canonical, (string) PathNormalizer::resolveReal($typed));
    }

    /**
 * Only the library ROOT is config's to spell. Below it the filesystem is the
 * authority, which is also what corrects a sub-component the user miscased.
 */
    public function testBelowTheRootTheFilesystemSpellingWins(): void
    {
        if (!$this->isCaseInsensitiveFs()) {
            $this->markTestSkipped('Only a case-insensitive filesystem resolves a miscased child.');
        }

        $dir = $this->makeTempDir();
        $child = $dir . '/Season 01';
        mkdir($child);

        $canonical = (string) LibraryPathSpelling::canonicalize(
            $this->librariesFor([$dir]),
            $dir . '/SEASON 01',
        );

        $this->assertStringEndsWith('Season 01', $canonical);
        $this->assertStringNotContainsString('SEASON 01', $canonical);
    }

    /**
 * One separator convention, at every scope depth. Which is what makes a subfolder
 * scan write the same bytes as a library-wide one, AND what lets a path-scoped SQL
 * range match the rows it names.
 *
 * A walk emits `<root as handed in>/<relative in forward slashes>`, because
 * RecursiveDirectoryIterator joins UNIX_PATHS children onto whatever root it got. So the
 * separator at the join sat wherever the walk root ENDED, and file_path was stored as
 * the walk emitted it. Scanning the library wrote `…\Anime/Show/ep.mkv`; scanning
 * `…\Anime\Show` wrote `…\Anime\Show/ep.mkv`. Same file, different string, so the
 * second scan matched no row and inserted a duplicate the exact-string dedupe could not
 * collapse. Measured on master with no case difference anywhere: 2 files on disk, 4 live
 * rows. Windows-only, and the inotify watcher hits it on every changed folder.
 *
 * Anchoring the native part to the library root fixed the agreement between depths but
 * left the bytes unable to match a `/`-spelled `prefixRange()`; answering in the stored
 * convention throughout fixes both. See docs/PATHS.md "The stored form".
 */
    public function testTheAnswerIsAlwaysInTheStoredConvention(): void
    {
        $root = $this->makeTempDir();
        $child = $root . '/Show';
        mkdir($child);

        $libraries = $this->librariesFor([$root]);
        $rootSpelling = (string) LibraryPathSpelling::canonicalize($libraries, $root);
        $childSpelling = (string) LibraryPathSpelling::canonicalize($libraries, $child);

        // Not one backslash anywhere, whatever realpath() would have handed back…
        $this->assertStringNotContainsString('\\', $rootSpelling);
        $this->assertStringNotContainsString('\\', $childSpelling);
        $this->assertSame(PathNormalizer::normalize($root), $rootSpelling);
        // …so both walks emit byte-identical file paths, and either one is a prefix range
        // the other's rows fall inside.
        $this->assertSame($rootSpelling . '/Show', $childSpelling);
    }

    /**
     * The plain-root form takes the longest owning root's spelling with no filesystem
     * access, answers null for a path no root owns, and folds case only where this host's
     * filesystem does.
     */
    public function testRespellUnderRootsTakesTheLongestOwningRootsSpelling(): void
    {
        $roots = ['/media/tv', '/media/tv/Anime'];

        self::assertSame('/media/tv/Anime/Show/ep.mkv', LibraryPathSpelling::respellUnderRoots($roots, '/media/tv/Anime/Show/ep.mkv'));
        self::assertNull(LibraryPathSpelling::respellUnderRoots($roots, '/media/tvshows/Show/ep.mkv'));
        self::assertNull(LibraryPathSpelling::respellUnderRoots([], '/media/tv/Show/ep.mkv'));
        self::assertSame(
            $this->isCaseInsensitiveFs() ? '/media/tv/Anime/Show/ep.mkv' : null,
            LibraryPathSpelling::respellUnderRoots($roots, '/MEDIA/TV/ANIME/Show/ep.mkv'),
        );
    }

    public function testTheLongestMatchingLibraryRootDecidesTheSpelling(): void
    {
        $outer = $this->makeTempDir();
        $inner = $outer . '/Anime';
        mkdir($inner);

        // Nested roots: the inner one is the more specific owner, so it is the one whose
        // spelling the answer must carry.
        $canonical = LibraryPathSpelling::canonicalize($this->librariesFor([$outer, $inner]), $inner);

        $this->assertSame(PathNormalizer::normalize((string) realpath($inner)), $canonical);
    }

    /** A single-use generator supplies the longest matching root without a second traversal. */
    public function testCanonicalizeAcceptsALibraryGeneratorAndKeepsTheLongestMatchingRoot(): void
    {
        $outer = $this->makeTempDir();
        $inner = $outer . '/Season';
        mkdir($inner);
        $file = $inner . '/episode.mkv';
        file_put_contents($file, 'fixture');
        $configuredInner = $this->isCaseInsensitiveFs() ? strtolower($inner) : $inner;
        $libraries = (function () use ($outer, $configuredInner): \Generator {
            foreach ($this->librariesFor([$outer, $configuredInner]) as $library) {
                yield $library;
            }
        })();

        self::assertSame(
            PathNormalizer::normalize($configuredInner . '/episode.mkv'),
            LibraryPathSpelling::canonicalize($libraries, $file),
        );
    }

    /** An unowned path also accepts a single-use library generator. */
    public function testCanonicalizeAcceptsAnUnmatchedLibraryGenerator(): void
    {
        $root = $this->makeTempDir();
        $unowned = $this->makeTempDir();
        $libraries = (function () use ($root): \Generator {
            yield from $this->librariesFor([$root]);
        })();

        self::assertSame(PathNormalizer::normalize((string) realpath($unowned)), LibraryPathSpelling::canonicalize($libraries, $unowned));
    }

    /** A missing path returns false without starting the supplied library generator. */
    public function testCanonicalizeDoesNotTraverseLibrariesForAMissingPath(): void
    {
        $root = $this->makeTempDir();
        $traversals = new \ArrayObject();
        $libraries = (function () use ($root, $traversals): \Generator {
            $traversals->append($root);
            yield from $this->librariesFor([$root]);
        })();

        self::assertFalse(LibraryPathSpelling::canonicalize($libraries, $root . '/missing.mkv'));
        self::assertCount(0, $traversals);
    }

    // respell(): the prefix rule with no filesystem access

    public function testRespellLeavesAPosixPathAlone(): void
    {
        // Never DIRECTORY_SEPARATOR here. A path that did not resolve may not describe
        // this host at all, and Windows-ifying it because the process happens to run on
        // Windows would invent a path that never existed anywhere.
        $this->assertSame(
            '/mnt/user/media/Movies/gone.mkv',
            LibraryPathSpelling::respell([], '/mnt/user/media/Movies/gone.mkv'),
        );
    }

    /** A share's name and folders match in any case only on Windows, which compares paths so. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testRespellRebasesAVanishedFileOntoItsLibrarySpelling(): void
    {
        $libraries = $this->librariesFor(['//Vboxsvr/z_drive/Videos/Anime']);

        // Passing a vanished --file is how one row gets soft-deleted, and that lookup is by
        // exact stored path. So the entry has to be spelled the way the row is even though
        // there is nothing on disk to resolve against.
        $this->assertSame(
            '//Vboxsvr/z_drive/Videos/Anime/Gone (2016)/Gone.mkv',
            LibraryPathSpelling::respell($libraries, '//VBOXSVR/Z_DRIVE/Videos/Anime/Gone (2016)/Gone.mkv'),
        );
    }

    public function testRespellLeavesAPathNoLibraryOwnsUntouched(): void
    {
        $libraries = $this->librariesFor(['//Vboxsvr/z_drive/Videos/Anime']);

        $this->assertSame(
            '//elsewhere/Movies/Gone.mkv',
            LibraryPathSpelling::respell($libraries, '//elsewhere/Movies/Gone.mkv'),
        );
    }

    public function testRespellIsIdempotent(): void
    {
        $libraries = $this->librariesFor(['//Vboxsvr/z_drive/Videos/Anime']);
        $once = LibraryPathSpelling::respell($libraries, '//VBOXSVR/Z_DRIVE/Videos/Anime/Gone.mkv');

        $this->assertSame($once, LibraryPathSpelling::respell($libraries, $once));
    }

    // storedFolder(): the spelling a database read scopes a named folder by

    public function testStoredFolderTakesConfigsRootAndTheDisksCaseBelowIt(): void
    {
        $dir = PathNormalizer::normalize($this->makeTempDir());
        mkdir($dir . '/Library/Show Name/Season 01', 0777, true);
        $owner = new LibraryPath($dir . '/Library', 'series', 1, null, false);

        $this->assertSame(
            $dir . '/Library/Show Name/Season 01',
            LibraryPathSpelling::storedFolder($owner, $dir . '/LIBRARY/show name/SEASON 01', HostPlatform::Windows),
        );
    }

    /**
     * Folders that share a parent read its listing once, so a run naming many shows lists the
     * library root once. A listing already held answers without the disk.
     */
    public function testStoredFolderListsASharedParentOnce(): void
    {
        $dir = PathNormalizer::normalize($this->makeTempDir());
        mkdir($dir . '/Library/Show A', 0777, true);
        mkdir($dir . '/Library/Show B', 0777, true);
        $owner = new LibraryPath($dir . '/Library', 'series', 1, null, false);
        $listings = [];

        $spelled = [
            LibraryPathSpelling::storedFolder($owner, $dir . '/library/show a', HostPlatform::Windows, $listings),
            LibraryPathSpelling::storedFolder($owner, $dir . '/library/show b', HostPlatform::Windows, $listings),
        ];
        $listings[$dir . '/Library'] = ['.', '..', 'Show C'];
        $fromListing = LibraryPathSpelling::storedFolder($owner, $dir . '/library/SHOW c', HostPlatform::Windows, $listings);

        $this->assertSame([$dir . '/Library/Show A', $dir . '/Library/Show B'], $spelled);
        $this->assertSame([$dir . '/Library'], array_keys($listings));
        $this->assertSame($dir . '/Library/Show C', $fromListing);
    }

    /** NTFS keeps a name's bytes, so a decomposed folder stands in for one an HFS+ volume stores. */
    public function testStoredFolderMatchesAnotherUnicodeFormOnMacOs(): void
    {
        $dir = PathNormalizer::normalize($this->makeTempDir());
        $decomposed = "Cafe\u{0301}";
        mkdir($dir . '/' . $decomposed);
        $owner = new LibraryPath($dir, 'movie', 1, null, false);

        $this->assertSame($dir . '/' . $decomposed, LibraryPathSpelling::storedFolder($owner, $dir . "/CAF\u{00C9}", HostPlatform::MacOs));
        $this->assertSame($dir . "/caf\u{00E9}", LibraryPathSpelling::storedFolder($owner, $dir . "/caf\u{00E9}", HostPlatform::Windows), 'Windows compares no Unicode forms.');
    }

    public function testStoredFolderKeepsAFolderNoSingleEntryAnswersTo(): void
    {
        $dir = PathNormalizer::normalize($this->makeTempDir());
        mkdir($dir . "/Caf\u{00E9}");
        mkdir($dir . "/Cafe\u{0301}");
        $owner = new LibraryPath($dir, 'movie', 1, null, false);

        $this->assertSame($dir . "/CAF\u{00C9}", LibraryPathSpelling::storedFolder($owner, $dir . "/CAF\u{00C9}", HostPlatform::MacOs), 'Two entries answer to it.');
        $this->assertSame($dir . '/Gone/Season 01', LibraryPathSpelling::storedFolder($owner, $dir . '/Gone/Season 01', HostPlatform::MacOs), 'No entry answers to it.');
        $this->assertSame($dir . "/Caf\u{00E9}", LibraryPathSpelling::storedFolder($owner, $dir . "/Caf\u{00E9}", HostPlatform::MacOs), 'Its own bytes win.');
    }

    /**
     * A Linux disk can ignore case too, as an ext4 casefold folder, a CIFS share, and an NTFS disk
     * mounted there do, so a folder named in another case takes the one entry of its parent's
     * listing that matches it apart from case.
     */
    public function testStoredFolderTakesTheEntryThatMatchesApartFromCaseOnLinux(): void
    {
        $dir = PathNormalizer::normalize($this->makeTempDir());
        mkdir($dir . '/Library/Show Name/Season 01', 0777, true);
        $owner = new LibraryPath($dir . '/Library', 'series', 1, null, false);

        $this->assertSame(
            $dir . '/Library/Show Name/Season 01',
            LibraryPathSpelling::storedFolder($owner, $dir . '/Library/show name/SEASON 01', HostPlatform::Linux),
        );
    }

    /**
     * Such a disk finds the library's own folder in another case as well. Links of the other
     * spelling stand for it here, and a folder of its own under the other spelling is another folder.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAFolderThatNamesTheLibrarysOwnFolderInAnotherCaseIsFoundOnTheDisk(): void
    {
        $dir = PathNormalizer::normalize($this->makeTempDir());
        mkdir($dir . '/Library/Show Name', 0777, true);
        symlink($dir . '/Library', $dir . '/library');
        mkdir($dir . '/Other');
        mkdir($dir . '/OTHER/Show', 0777, true);
        $libraries = [new Library('a', 'A', '', [
            new LibraryPath($dir . '/Library', 'series', 1, null, false),
            new LibraryPath($dir . '/Other', 'series', 2, null, false),
        ])];

        self::assertSame($dir . '/Library/Show Name', LibraryPathSpelling::storedFolderInOtherCase($libraries, $dir . '/library/show name'));
        self::assertSame($dir . '/Library', LibraryPathSpelling::storedFolderInOtherCase($libraries, $dir . '/library/'));
        self::assertSame($dir . '/OTHER/Show', LibraryPathSpelling::storedFolderInOtherCase($libraries, $dir . '/OTHER/Show'));
        self::assertSame($dir . '/LIBRARY/Show Name', LibraryPathSpelling::storedFolderInOtherCase($libraries, $dir . '/LIBRARY/Show Name'), 'No such folder is on the disk.');
    }

    /**
     * A folder that tells case apart can hold `Show` and `show` at once. A name the listing holds
     * exactly is that entry, and a name two entries match apart from case keeps its spelling,
     * because nothing says which of them it means.
     */
    public function testStoredFolderOnLinuxKeepsAnExactEntryAndANameTwoEntriesMatch(): void
    {
        $owner = new LibraryPath('/media/tv', 'series', 1, null, false);
        $listings = ['/media/tv' => ['.', '..', 'Show', 'show', 'Other']];

        $this->assertSame('/media/tv/show', LibraryPathSpelling::storedFolder($owner, '/media/tv/show', HostPlatform::Linux, $listings));
        $this->assertSame('/media/tv/Show', LibraryPathSpelling::storedFolder($owner, '/media/tv/Show', HostPlatform::Linux, $listings));
        $this->assertSame('/media/tv/SHOW', LibraryPathSpelling::storedFolder($owner, '/media/tv/SHOW', HostPlatform::Linux, $listings));
        $this->assertSame('/media/tv/Other', LibraryPathSpelling::storedFolder($owner, '/media/tv/OTHER', HostPlatform::Linux, $listings));
    }

    /** The library root is compared as Linux compares it, so another case of it is outside the library. */
    public function testStoredFolderOnLinuxKeepsAFolderNamedUnderTheRootInAnotherCase(): void
    {
        $owner = new LibraryPath('/media/tv', 'series', 1, null, false);
        $listings = ['/media/tv' => ['.', '..', 'Show']];

        $this->assertSame('/MEDIA/TV/show', LibraryPathSpelling::storedFolder($owner, '/MEDIA/TV/show/', HostPlatform::Linux, $listings));
    }
}

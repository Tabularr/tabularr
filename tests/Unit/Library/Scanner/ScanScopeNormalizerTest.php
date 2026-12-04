<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Utils\PathNormalizer;
use App\Library\Scanner\ScanScopeNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ScanScopeNormalizerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('scan-scope-normalizer');
    }

    // A scope entry is resolved and given the one spelling storage uses, but its CASING is
    // never moved: every entry here is later compared against STORED paths (the live-file
    // snapshot, the dedupe-in-scope query, the cleanup scope), which carry the casing config
    // spells them with and the separator convention PathNormalizer::normalize() defines. See
    // PathNormalizer::resolveReal() for the scan the re-casing broke, and
    // docs/PATHS.md "The stored form" for why the separators cannot stay native.

    public function testExistingDirectoryIsResolved(): void
    {
        self::assertSame(
            [PathNormalizer::normalize((string) realpath($this->tempDir))],
            ScanScopeNormalizer::normalizeDirectories([], [$this->tempDir]),
        );
    }

    public function testExistingFileIsResolved(): void
    {
        $file = $this->tempDir . '/movie.mkv';
        file_put_contents($file, 'x');

        self::assertSame(
            [PathNormalizer::normalize((string) realpath($file))],
            ScanScopeNormalizer::normalizeFiles([], [$file]),
        );

        @unlink($file);
    }

    /**
     *  The regression the scan actually hit. On Windows `realpath()` re-cases what it
     * resolves, so a scope entry came back cased differently from the config value it
     * was built from, and every later comparison against a stored path missed silently.
     * The casing survives; only the separators are canonicalised.
     */
    public function testAScopeEntryIsNotRecasedToWhateverTheFilesystemHolds(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Only a case-insensitive filesystem can re-case a path that still exists.');
        }

        $miscased = strtoupper(PathNormalizer::normalize($this->tempDir));

        self::assertSame($miscased, ScanScopeNormalizer::normalizeDirectory([], $miscased));
    }

    /**
     * A scope entry reaches SQL as a byte range built by PathNormalizer::prefixRange(), so a
     * native separator anywhere in it is a range no stored row can fall inside.
     */
    public function testAResolvedScopeEntryCarriesNoNativeSeparator(): void
    {
        $native = str_replace('/', DIRECTORY_SEPARATOR, PathNormalizer::normalize($this->tempDir));

        self::assertStringNotContainsString('\\', ScanScopeNormalizer::normalizeDirectory([], $native));
    }

    public function testDuplicateInputsAreCollapsedPreservingOrder(): void
    {
        $result = ScanScopeNormalizer::normalizeDirectories([], [$this->tempDir, $this->tempDir]);

        self::assertSame([PathNormalizer::normalize((string) realpath($this->tempDir))], $result);
    }

    public function testNonExistentDirectoryStripsTrailingSeparator(): void
    {
        $result = ScanScopeNormalizer::normalizeDirectory([], '/no/such/dir/');

        self::assertStringEndsNotWith('/', $result);
        self::assertStringEndsNotWith('\\', $result);
        self::assertStringEndsWith('dir', $result);
    }

    public function testNonExistentFileKeepsBasename(): void
    {
        $result = ScanScopeNormalizer::normalizeFile([], '/no/such/file.mkv');

        self::assertStringEndsWith('file.mkv', $result);
    }

    /** A scope entry below a link to outside every library keeps the spelling the walk stores. */
    public function testAnEntryBelowALinkToOutsideEveryLibraryKeepsTheLinkSpelling(): void
    {
        $base = PathNormalizer::normalize((string) realpath($this->tempDir));
        mkdir($base . '/library');
        mkdir($base . '/outside/Season 01', 0777, true);
        file_put_contents($base . '/outside/Season 01/Episode.mkv', 'x');
        if (!@symlink($base . '/outside', $base . '/library/Show')) {
            self::markTestSkipped('Cannot create a directory symlink here.');
        }
        $libraries = [new Library('lib', 'Library', '', [new LibraryPath($base . '/library', 'tv', 1, null, false)])];

        try {
            self::assertSame(
                [$base . '/library/Show/Season 01'],
                ScanScopeNormalizer::normalizeDirectories($libraries, [$base . '/library/Show/Season 01']),
            );
            self::assertSame(
                [$base . '/library/Show/Season 01/Episode.mkv'],
                ScanScopeNormalizer::normalizeFiles($libraries, [$base . '/library/Show/Season 01/Episode.mkv']),
            );
            // With no library owning the link, the entry resolves to the target as before.
            self::assertSame($base . '/outside/Season 01', ScanScopeNormalizer::normalizeDirectory([], $base . '/library/Show/Season 01'));
        } finally {
            PHP_OS_FAMILY === 'Windows' ? rmdir($base . '/library/Show') : unlink($base . '/library/Show');
        }
    }

    public function testEmptyInputsReturnEmptyArrays(): void
    {
        self::assertSame([], ScanScopeNormalizer::normalizeDirectories([], []));
        self::assertSame([], ScanScopeNormalizer::normalizeFiles([], []));
    }
}

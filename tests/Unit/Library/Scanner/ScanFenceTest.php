<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Library\Scanner\ScanFence;
use PHPUnit\Framework\TestCase;

/**
 * A fence over selected paths knows the libraries it holds whole, which a scan reads as a scan
 * of every library does, as docs/LIBRARY_SCAN_CONTRACT.md "A scan of a whole library" states.
 */
final class ScanFenceTest extends TestCase
{
    private const array LIBRARIES = [
        ['/media/TV', '/archive/TV'],
        ['/media/Movies'],
        ['/media/Music'],
    ];

    /** A library is held whole when every one of its paths is held, and only then. */
    public function testAFenceHoldsWholeTheLibrariesWhoseEveryPathItHolds(): void
    {
        $fence = ScanFence::selected(['/media/Movies', '/media/TV', '/media/Music/Artist/Album'], self::LIBRARIES);
        $whole = $fence->wholeLibraries();

        self::assertTrue($fence->holdsAWholeLibrary());
        self::assertTrue($whole->holds('/media/Movies/Film (2020)'), 'Movies is chosen whole.');
        self::assertFalse($whole->holds('/media/TV/Show (2001)'), 'TV has a second path the scan was not given, so it is not whole.');
        self::assertFalse($whole->holds('/media/Music/Artist/Album'), 'One album of Music does not hold the library whole.');
        self::assertTrue($fence->holds('/media/TV/Show (2001)'), 'The fence still holds the folders it was given.');
        self::assertSame(['/media/Movies'], $whole->paths());
    }

    /** A library with two paths is whole when the scan was given both, or a folder above both. */
    public function testALibraryWithTwoPathsIsWholeWhenTheScanHoldsBoth(): void
    {
        self::assertSame(['/media/TV', '/archive/TV'], ScanFence::selected(['/media/TV', '/archive/TV'], self::LIBRARIES)->wholeLibraries()->paths());
        self::assertSame(['/media/TV', '/archive/TV', '/media/Movies', '/media/Music'], ScanFence::selected(['/media', '/archive'], self::LIBRARIES)->wholeLibraries()->paths());
    }

    /** A fence that holds no library whole holds nothing in its whole part, and a fence of every library holds everything there. */
    public function testTheWholePartOfAFenceWithNoWholeLibraryHoldsNothing(): void
    {
        $fence = ScanFence::selected(['/media/TV/Show (2001)/Season 01', '/media/TV/Show (2001)'], self::LIBRARIES);

        self::assertFalse($fence->holdsAWholeLibrary());
        self::assertFalse($fence->wholeLibraries()->holds('/media/TV/Show (2001)'));
        self::assertSame([], $fence->wholeLibraries()->paths());
        self::assertTrue(ScanFence::everyLibrary()->holdsAWholeLibrary());
        self::assertTrue(ScanFence::everyLibrary()->wholeLibraries()->coversEveryLibrary());
        self::assertFalse(ScanFence::nothing()->holds('/media/Movies/Film (2020)'));
    }

    /** A lane process gets the same fence back, with the libraries it holds whole. */
    public function testASavedFenceKeepsTheLibrariesItHoldsWhole(): void
    {
        $fence = ScanFence::selected(['/media/Movies', '/media/TV/Show (2001)'], self::LIBRARIES);
        $saved = json_decode((string) json_encode($fence->toSaved()), true);

        $back = ScanFence::fromSaved($saved);

        self::assertSame($fence->paths(), $back->paths());
        self::assertSame(['/media/Movies'], $back->wholeLibraries()->paths());
        self::assertFalse($back->wholeLibraries()->holds('/media/TV/Show (2001)'));
    }

    /** The library paths come from the configured libraries, with the work folders left out. */
    public function testTheLibrariesAreReadFromTheConfiguredLibraries(): void
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn([
            new Library('tv', 'TV', '', [new LibraryPath('/media/TV', 'series', 1, null, false), new LibraryPath('/archive/TV', 'series', 1, null, false)]),
            new Library('empty', 'Empty', '', []),
        ]);

        self::assertSame([['/media/TV', '/archive/TV']], ScanFence::librariesOf($registry));
    }
}

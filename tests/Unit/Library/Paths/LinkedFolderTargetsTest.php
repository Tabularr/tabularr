<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Paths;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Utils\PathNormalizer;
use App\Library\Paths\LinkedFolderTargets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A linked folder's target is indexed under the library that holds it, a linked root included. */
final class LinkedFolderTargetsTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    /** @return list<Library> */
    private static function libraries(string ...$roots): array
    {
        return [new Library('tv', 'TV', '', array_map(
            static fn(string $root): LibraryPath => new LibraryPath($root, 'tv', 1, null, false),
            array_values($roots),
        ))];
    }

    public function testATargetInsideALibraryIsIndexedUnderThatLibrary(): void
    {
        $library = PathNormalizer::normalize($this->createTemporaryDirectory('linked-targets'));
        mkdir($library . '/Show');

        $targets = new LinkedFolderTargets(self::libraries($library));

        self::assertSame($library . '/Show', $targets->libraryPathOf($library . '/Show'));
    }

    public function testATargetOutsideEveryLibraryIsIndexedNowhere(): void
    {
        $library = PathNormalizer::normalize($this->createTemporaryDirectory('linked-targets'));
        $outside = PathNormalizer::normalize($this->createTemporaryDirectory('linked-outside'));

        self::assertNull((new LinkedFolderTargets(self::libraries($library)))->libraryPathOf($outside));
    }

    #[DataProvider('directoryLinkKinds')]
    public function testATargetBelowALinkedRootIsIndexedUnderTheConfiguredRoot(string $kind): void
    {
        $base = PathNormalizer::normalize($this->createTemporaryDirectory('linked-root'));
        mkdir($base . '/real/Show', 0777, true);
        $this->createDirectoryLink($kind, $base . '/real', $base . '/library');
        $real = PathNormalizer::normalize((string) realpath($base . '/real'));

        $targets = new LinkedFolderTargets(self::libraries($base . '/library'));

        self::assertSame($base . '/library/Show', $targets->libraryPathOf($real . '/Show'));
    }

    public function testAConfiguredRootIsRecognizedAndAFolderBelowItIsNot(): void
    {
        $library = PathNormalizer::normalize($this->createTemporaryDirectory('linked-targets'));
        $targets = new LinkedFolderTargets(self::libraries($library));

        self::assertTrue($targets->isConfiguredRoot($library));
        self::assertFalse($targets->isConfiguredRoot($library . '/Show'));
    }

    public function testATargetEqualToTheLinkIsUnresolved(): void
    {
        self::assertTrue(LinkedFolderTargets::isUnresolved('//server/share/TV/Show', '\\\\server\\share\\TV\\Show'));
        self::assertFalse(LinkedFolderTargets::isUnresolved('//server/share/TV/Show', '//server/share/Other/Show'));
    }
}

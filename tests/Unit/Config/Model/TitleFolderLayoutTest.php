<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\LibraryPath;
use App\Config\Model\TitleFolderException;
use App\Config\Model\TitleFolderLayout;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;

final class TitleFolderLayoutTest extends TestCase
{
    /** A path with no exceptions reads its own depth for every path below it. */
    public function testAPathWithoutExceptionsReadsItsOwnDepth(): void
    {
        $layout = new TitleFolderLayout(2);

        self::assertSame(2, $layout->titleComponentCount(['Drama', 'The Bear', 'Season 01', 'ep.mkv']));
        self::assertSame(2, $layout->titleComponentCount([]));
    }

    /** `Kids` with titles directly under it puts `TV/Kids/Bluey` at two components on a depth-1 path. */
    public function testAKidsFolderReadsTitlesDirectlyUnderIt(): void
    {
        $layout = new TitleFolderLayout(1, [new TitleFolderException('Kids', 1)]);

        self::assertSame(2, $layout->titleComponentCount(['Kids', 'Bluey', 'Season 01', 'ep.mkv']));
        self::assertSame(1, $layout->titleComponentCount(['Show A', 'Season 01', 'ep.mkv']));
    }

    /** `Collections` with titles one folder down skips the collection name. */
    public function testACollectionsFolderSkipsTheCollectionName(): void
    {
        $layout = new TitleFolderLayout(1, [new TitleFolderException('Collections', 2)]);

        self::assertSame(3, $layout->titleComponentCount(['Collections', 'Star Wars', 'Star Wars (1977)', 'Star Wars (1977).mkv']));
        self::assertSame(1, $layout->titleComponentCount(['Film One (2000)', 'Film One (2000).mkv']));
    }

    /** A loose show under a path set one folder down is its own title with "This folder". */
    public function testThisFolderMakesALooseShowItsOwnTitleOnADeeperPath(): void
    {
        $layout = new TitleFolderLayout(2, [new TitleFolderException('Loose Show', 0)]);

        self::assertSame(1, $layout->titleComponentCount(['Loose Show', 'Season 01', 'ep.mkv']));
        self::assertSame(2, $layout->titleComponentCount(['Drama', 'The Bear', 'Season 01', 'ep.mkv']));
    }

    /** Only the first component names an exception, so a deeper folder of the same name is ordinary. */
    public function testOnlyTheFirstComponentNamesAnException(): void
    {
        $layout = new TitleFolderLayout(1, [new TitleFolderException('Kids', 1)]);

        self::assertSame(1, $layout->titleComponentCount(['Show A', 'Kids', 'ep.mkv']));
    }

    /** Folder names fold case exactly where library paths do. */
    public function testFolderNamesCompareAsLibraryPathsDo(): void
    {
        $layout = new TitleFolderLayout(1, [new TitleFolderException('Kids', 1)]);

        $expected = HostPlatform::current()->isWindows() ? 2 : 1;
        self::assertSame($expected, $layout->titleComponentCount(['kids', 'Bluey', 'ep.mkv']));
    }

    /** The layout of a configured path carries that path's depth and exceptions. */
    public function testOfReadsTheLibraryPath(): void
    {
        $path = new LibraryPath('/media/TV', 'series', 1, null, false, titleFolderExceptions: [new TitleFolderException('Kids', 1)]);

        self::assertSame(2, TitleFolderLayout::of($path)->titleComponentCount(['Kids', 'Bluey']));
        self::assertSame(2, $path->titleFolderLayout()->titleComponentCount(['Kids', 'Bluey']));
    }

    /** The signature changes with any exception and ignores the order they were listed in. */
    public function testTheSignatureFollowsTheLayout(): void
    {
        $kids = new TitleFolderException('Kids', 1);
        $collections = new TitleFolderException('Collections', 2);

        self::assertSame('1', (new TitleFolderLayout(1))->signature());
        self::assertSame(
            (new TitleFolderLayout(1, [$kids, $collections]))->signature(),
            (new TitleFolderLayout(1, [$collections, $kids]))->signature(),
        );
        self::assertNotSame(
            (new TitleFolderLayout(1, [$kids]))->signature(),
            (new TitleFolderLayout(1, [new TitleFolderException('Kids', 2)]))->signature(),
        );
        self::assertNotSame((new TitleFolderLayout(1))->signature(), (new TitleFolderLayout(2))->signature());
    }

    public function testAnExceptionWritesTheConfigShape(): void
    {
        self::assertSame(['folder' => 'Kids', 'title_depth' => 1], (new TitleFolderException('Kids', 1))->toConfigArray());
    }
}

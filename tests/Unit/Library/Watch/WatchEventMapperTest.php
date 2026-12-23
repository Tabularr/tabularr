<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Config\Model\TitleFolderException;
use App\Library\Watch\WatchEventMapper;
use PHPUnit\Framework\TestCase;

final class WatchEventMapperTest extends TestCase
{
    /** @var list<array{path: string, title_depth: int}> */
    private array $targets = [
        ['path' => '/media/Movies', 'title_depth' => 1],
        ['path' => '/media/Series', 'title_depth' => 1],
        // A deeper library where titles sit two levels below the root (grouping folder).
        ['path' => '/media/Grouped', 'title_depth' => 2],
    ];

    public function testMapsFileEventToTitleFolderAtDepthOne(): void
    {
        $folder = WatchEventMapper::mapToScanFolder('/media/Movies/Inception (2010)/movie.mkv', $this->targets);
        self::assertSame('/media/Movies/Inception (2010)', $folder);
    }

    public function testMapsDeepFileEventToTitleFolderKeepingOnlyDepthComponents(): void
    {
        // Series title is one level below the root; season/file are ignored.
        $folder = WatchEventMapper::mapToScanFolder('/media/Series/Breaking Bad/Season 01/S01E01.mkv', $this->targets);
        self::assertSame('/media/Series/Breaking Bad', $folder);
    }

    public function testDepthTwoKeepsTwoComponents(): void
    {
        $folder = WatchEventMapper::mapToScanFolder('/media/Grouped/English/Breaking Bad/Season 01/ep.mkv', $this->targets);
        self::assertSame('/media/Grouped/English/Breaking Bad', $folder);
    }

    public function testShallowEventFallsBackToDeepestAvailablePrefix(): void
    {
        // A new grouping folder created at depth 1 under a depth-2 library: fewer
        // components than the title depth, so the deepest available prefix is used.
        $folder = WatchEventMapper::mapToScanFolder('/media/Grouped/English', $this->targets);
        self::assertSame('/media/Grouped/English', $folder);
    }

    public function testEventOnTheWatchedRootItselfReturnsTheRoot(): void
    {
        $folder = WatchEventMapper::mapToScanFolder('/media/Movies', $this->targets);
        self::assertSame('/media/Movies', $folder);
    }

    public function testLongestPrefixWins(): void
    {
        $targets = [
            ['path' => '/media', 'title_depth' => 1],
            ['path' => '/media/Movies', 'title_depth' => 1],
        ];
        // The more specific /media/Movies path owns the event, not /media.
        $folder = WatchEventMapper::mapToScanFolder('/media/Movies/Dune (2021)/file.mkv', $targets);
        self::assertSame('/media/Movies/Dune (2021)', $folder);
    }

    public function testEventOutsideAnyWatchedPathReturnsNull(): void
    {
        self::assertNull(WatchEventMapper::mapToScanFolder('/somewhere/else/file.mkv', $this->targets));
    }

    public function testBackslashesAreNormalizedBeforeMatching(): void
    {
        $folder = WatchEventMapper::mapToScanFolder('\\media\\Movies\\Arrival (2016)\\a.mkv', $this->targets);
        // On Linux and macOS a backslash is part of a name, so this path is outside the library there.
        self::assertSame(DIRECTORY_SEPARATOR === '\\' ? '/media/Movies/Arrival (2016)' : null, $folder);
    }

    public function testEmptyEventPathReturnsNull(): void
    {
        self::assertNull(WatchEventMapper::mapToScanFolder('', $this->targets));
    }

    public function testNoTargetsReturnsNull(): void
    {
        self::assertNull(WatchEventMapper::mapToScanFolder('/media/Movies/x/y.mkv', []));
    }
    /** Invalid depths still scan one title level and duplicate roots keep their first depth. */
    public function testDepthClampingAndDuplicateRootPrecedence(): void
    {
        foreach ([-2, 0] as $depth) {
            self::assertSame('/media/Title', WatchEventMapper::mapToScanFolder('/media/Title/Season/a.mkv', [
                ['path' => '', 'title_depth' => 2],
                ['path' => '/media', 'title_depth' => $depth],
            ]));
        }
        self::assertSame('/media/Title', WatchEventMapper::mapToScanFolder('/media/Title/Season/a.mkv', [
            ['path' => '/media', 'title_depth' => 1],
            ['path' => '/media', 'title_depth' => 2],
        ]));
    }

    /** An event under `Kids` maps to the kids show, and one beside it to the ordinary show. */
    public function testAKidsExceptionMapsToTheShowUnderIt(): void
    {
        $targets = [['path' => '/media/TV', 'title_depth' => 1, 'title_folder_exceptions' => [new TitleFolderException('Kids', 1)]]];

        self::assertSame('/media/TV/Kids/Bluey', WatchEventMapper::mapToScanFolder('/media/TV/Kids/Bluey/Season 01/ep.mkv', $targets));
        self::assertSame('/media/TV/Show A', WatchEventMapper::mapToScanFolder('/media/TV/Show A/Season 01/ep.mkv', $targets));
        // A new show folder under Kids is scanned by itself, never as the whole Kids folder.
        self::assertSame('/media/TV/Kids/Peppa Pig', WatchEventMapper::mapToScanFolder('/media/TV/Kids/Peppa Pig', $targets));
        self::assertSame('/media/TV/Kids', WatchEventMapper::mapToScanFolder('/media/TV/Kids', $targets));
    }

    public function testACollectionsExceptionMapsToTheFilmUnderTheCollection(): void
    {
        $targets = [['path' => '/media/Movies', 'title_depth' => 1, 'title_folder_exceptions' => [new TitleFolderException('Collections', 2)]]];

        self::assertSame(
            '/media/Movies/Collections/Star Wars/Empire (1980)',
            WatchEventMapper::mapToScanFolder('/media/Movies/Collections/Star Wars/Empire (1980)/Empire (1980).mkv', $targets),
        );
        self::assertSame('/media/Movies/Film One (2000)', WatchEventMapper::mapToScanFolder('/media/Movies/Film One (2000)/f.mkv', $targets));
    }

    /**
     * A film saved straight into the library root is its own title path, so the file itself is
     * the scan target, and the root holding the rest of the library is never named.
     */
    public function testAFileAtTitleDepthIsItsOwnScanTarget(): void
    {
        $targets = [...$this->targets, ['path' => '/media/Films', 'title_depth' => 1, 'title_folder_exceptions' => [new TitleFolderException('Collections', 2)]]];

        self::assertSame('/media/Movies/Loose (2010).mkv', WatchEventMapper::mapToScanFolder('/media/Movies/Loose (2010).mkv', $targets));
        self::assertSame('/media/Grouped/English/Loose (2010).mkv', WatchEventMapper::mapToScanFolder('/media/Grouped/English/Loose (2010).mkv', $targets));
        self::assertSame('/media/Films/Collections/Star Wars/Loose.mkv', WatchEventMapper::mapToScanFolder('/media/Films/Collections/Star Wars/Loose.mkv', $targets));
        self::assertSame('/media/Movies/Inception (2010)', WatchEventMapper::mapToScanFolder('/media/Movies/Inception (2010)/movie.mkv', $targets));
        self::assertSame('/media/Movies', WatchEventMapper::mapToScanFolder('/media/Movies', $targets));
    }

    /** A folder created at title depth is the title folder. */
    public function testAFolderAtTitleDepthStaysTheTitleFolder(): void
    {
        self::assertSame('/media/Movies/Inception (2010)', WatchEventMapper::mapToScanFolder('/media/Movies/Inception (2010)', $this->targets));
    }

    /** A loose show under a path set one folder down maps to the show with "This folder". */
    public function testThisFolderMapsALooseShowOnADeeperPath(): void
    {
        $targets = [['path' => '/media/TV', 'title_depth' => 2, 'title_folder_exceptions' => [new TitleFolderException('Loose Show', 0)]]];

        self::assertSame('/media/TV/Loose Show', WatchEventMapper::mapToScanFolder('/media/TV/Loose Show/Season 01/ep.mkv', $targets));
        self::assertSame('/media/TV/Drama/The Bear', WatchEventMapper::mapToScanFolder('/media/TV/Drama/The Bear/Season 01/ep.mkv', $targets));
    }
}

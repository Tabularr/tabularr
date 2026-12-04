<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\MediaServer\Sync\MediaServerWalkCover;
use PHPUnit\Framework\TestCase;

/**
 * The cover a change feed read up to the present gives a walk: which new files still count
 * toward its checks, and which libraries keep their checks whole.
 */
final class MediaServerWalkCoverTest extends TestCase
{
    public function testAFileCountsUnderATitleTheFeedNamedOrThePassDidNotAskAbout(): void
    {
        $cover = new MediaServerWalkCover(['/tv/Named Show'], ['/movies/No Kind (2001)']);

        self::assertTrue($cover->counts('/tv/Named Show/Season 01/S01E01.mkv'), 'A title folder holds its files at any depth.');
        self::assertTrue($cover->counts('/movies/No Kind (2001)/No Kind.mkv'));
        self::assertFalse($cover->counts('/tv/New Show/S01E01.mkv'));
        self::assertFalse($cover->counts('/tv/Named Show 2/S01E01.mkv'), 'A folder whose name starts the same is another title.');
        self::assertFalse($cover->counts('/tv'), 'A folder above a named title is not under it.');
    }

    public function testAnEmptyCoverCountsNoFile(): void
    {
        self::assertFalse((new MediaServerWalkCover())->counts('/tv/Show/S01E01.mkv'));
    }

    public function testTheTitlesThePassDidNotAskAboutAreAddedToTheFeedsNames(): void
    {
        $cover = (new MediaServerWalkCover(['/tv/Named']))->withUnasked(['/tv/Unasked'])->withFirstFills(['/movies']);

        self::assertTrue($cover->counts('/tv/Named/a.mkv'));
        self::assertTrue($cover->counts('/tv/Unasked/a.mkv'));
        self::assertTrue($cover->fills('/movies'));
    }

    /**
     * A library keeps its checks whole when one of its folders holds a root the scan fills for
     * the first time, or lies under one, because the fill reads that root on this server.
     */
    public function testALibraryFilledForTheFirstTimeKeepsItsChecks(): void
    {
        $cover = new MediaServerWalkCover([], [], ['/media/Movies/New Path']);

        self::assertTrue($cover->fills('/media/Movies'), 'The library folder holds the new path.');
        self::assertTrue($cover->fills('/media/Movies/New Path'));
        self::assertTrue($cover->fills('/media/Movies/New Path/Deeper'));
        self::assertFalse($cover->fills('/media/Shows'));
        self::assertFalse($cover->fills('/media/Movies/New Path 2'));
        self::assertFalse($cover->fills(''));
    }

    /** Windows paths and trailing slashes compare in the form the library stores them in. */
    public function testPathsCompareInTheirNormalForm(): void
    {
        $cover = new MediaServerWalkCover(['C:\\Media\\Shows\\Named\\'], [], ['//nas/share/Movies/']);

        self::assertTrue($cover->counts('C:/Media/Shows/Named/S01E01.mkv'));
        self::assertTrue($cover->fills('//nas/share/Movies'));
    }

    /**
     * Every answer of `counts()` matches a slow one that tests each listed folder as a prefix of
     * the file, over random trees of short names that share their beginnings.
     */
    public function testCountsMatchesASlowAnswerOverRandomTrees(): void
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(20261129));
        $names = ['a', 'ab', 'a b', 'b', 'Show', 'Show 2'];
        $pick = static fn(int $depth): string => '/' . implode('/', array_map(static fn(): string => $names[$random->getInt(0, count($names) - 1)], range(1, $depth)));
        for ($round = 0; $round < 300; $round++) {
            $named = array_map(static fn(): string => $pick($random->getInt(1, 3)), range(1, $random->getInt(0, 4)));
            $unasked = array_map(static fn(): string => $pick($random->getInt(1, 3)), range(1, $random->getInt(0, 3)));
            $cover = new MediaServerWalkCover($named, $unasked);
            $file = $pick($random->getInt(1, 4)) . '/file.mkv';
            $slow = false;
            foreach ([...$named, ...$unasked] as $folder) {
                $slow = $slow || str_starts_with($file, $folder . '/');
            }

            self::assertSame($slow, $cover->counts($file), sprintf('%s under [%s]', $file, implode(', ', [...$named, ...$unasked])));
        }
    }

    /** The cover names only a title folder the feed named, in any spelling of its path, and none below or above it. */
    public function testItNamesOnlyATitleFolderTheFeedNamed(): void
    {
        $cover = new MediaServerWalkCover(['/media/Music/An Artist/New Album'], ['/media/Music/Unasked']);

        self::assertSame(
            [true, true, false, false, false],
            [
                $cover->names('/media/Music/An Artist/New Album'),
                $cover->names('/media/Music/An Artist/New Album/'),
                $cover->names('/media/Music/An Artist'),
                $cover->names('/media/Music/An Artist/New Album/01 - One.flac'),
                $cover->names('/media/Music/Unasked'),
            ],
        );
    }
}

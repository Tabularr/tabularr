<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\FileRecords;

use App\Connections\Servarr\FileRecords\FileRecordPlaces;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** No two files end on one episode, whatever their names say. */
final class FileRecordPlacesTest extends TestCase
{
    /**
     * @param list<array{wanted: list<int>, own: list<int>, now: list<int>}> $files
     * @param list<int> $others
     * @param list<list<int>> $places
     */
    #[DataProvider('titles')]
    public function testEachFileGetsAPlaceOfItsOwn(array $files, array $others, array $places): void
    {
        self::assertSame($places, FileRecordPlaces::of($files, array_fill_keys($others, true)));
    }

    /** @return iterable<string, array{list<array{wanted: list<int>, own: list<int>, now: list<int>}>, list<int>, list<list<int>>}> */
    public static function titles(): iterable
    {
        yield 'two files go back to their episodes' => [[self::file([1], [1], [2]), self::file([2], [2], [1])], [], [[1], [2]]];
        yield 'two new names number one episode, and the second keeps the one it had' => [[self::file([3], [1], [3]), self::file([3], [2], [])], [], [[3], [2]]];
        yield 'the file that is there already keeps it, whatever the order' => [[self::file([3], [1], []), self::file([3], [2], [3])], [], [[1], [3]]];
        yield 'a file outside the rename keeps its episode' => [[self::file([3], [1], [])], [3], [[1]]];
        yield 'a file of two episodes is not put on one of them alone' => [[self::file([1, 2], [4], []), self::file([2], [2], [])], [], [[1, 2], []]];
        yield 'an episode that another file wants is not taken as the second choice' => [[self::file([], [2], []), self::file([2], [1], [])], [], [[], [2]]];
        yield 'what the media manager says stays where nothing better is free' => [[self::file([3], [4], [5])], [3, 4], [[5]]];
        yield 'nothing is free' => [[self::file([3], [3], [3])], [3], [[]]];
    }

    /**
     * @param list<int> $wanted
     * @param list<int> $own
     * @param list<int> $now
     * @return array{wanted: list<int>, own: list<int>, now: list<int>}
     */
    private static function file(array $wanted, array $own, array $now): array
    {
        return ['wanted' => $wanted, 'own' => $own, 'now' => $now];
    }
}

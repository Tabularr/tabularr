<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory\PutBack;

use App\Config\Model\PathMapper;
use App\MediaServer\WatchHistory\PutBack\LibrariesInTwoOrders;
use App\MediaServer\WatchHistory\WatchItem;
use App\MediaServer\WatchHistory\WatchState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** Which series libraries show in two episode orders, and how a sentence names the libraries. */
#[CoversClass(LibrariesInTwoOrders::class)]
final class LibrariesInTwoOrdersTest extends TestCase
{
    public function testLibrariesThatShowEachFileAsOneEpisodeAgree(): void
    {
        $split = LibrariesInTwoOrders::of([
            '10' => [self::item('101', 'a', 'S01E01', '1'), self::item('102', 'b', 'S01E02', '1')],
            '20' => [self::item('201', 'a', 'S01E01', '2'), self::item('202', 'b', 'S01E02', '2')],
        ], new PathMapper([]));

        self::assertSame([], $split->seriesIds);
    }

    /** A second copy of an episode in a library of its own is no other order. */
    public function testAFileOnlyOneLibraryListsIsNoDisagreement(): void
    {
        $split = LibrariesInTwoOrders::of([
            '10' => [self::item('101', 'a', 'S01E01', '1')],
            '20' => [self::item('201', 'a', 'S01E01 copy', '2')],
        ], new PathMapper([]));

        self::assertSame([], $split->seriesIds);
    }

    public function testTheOneLibraryInAnotherOrderIsNamedAgainstTheOthers(): void
    {
        $split = LibrariesInTwoOrders::of([
            '10' => [self::item('101', 'a', 'S01E01', '1'), self::item('102', 'b', 'S01E02', '1')],
            '20' => [self::item('201', 'a', 'S01E01', '2'), self::item('202', 'b', 'S01E02', '2')],
            '30' => [self::item('301', 'b', 'S01E01', '3'), self::item('302', 'c', 'S01E02', '3')],
            '40' => [self::item('401', 'x', 'Other S01E01', '1', 'Other')],
        ], new PathMapper([]));

        self::assertSame(['10', '30', '20'], $split->seriesIds, 'The other series, which no library disagrees about, is not among them.');
        self::assertSame(['Firefly'], $split->titles);
        self::assertSame(['1', '3', '2'], $split->librariesShowing('b'));
        self::assertSame([], $split->librariesShowing('z'));
        self::assertSame('in another episode order in the library Shows C than in the libraries Shows A and Shows B', $split->orders(static fn(string $id): string => ['1' => 'Shows A', '2' => 'Shows B', '3' => 'Shows C'][$id] ?? $id));
    }

    public function testTwoLibrariesAreEachNamedWithTheirOwnOrder(): void
    {
        $split = LibrariesInTwoOrders::of([
            '10' => [self::item('101', 'a', 'S01E01', '1'), self::item('102', 'b', 'S01E02', '1')],
            '30' => [self::item('301', 'b', 'S01E01', '3'), self::item('302', 'c', 'S01E02', '3')],
        ], new PathMapper([]));

        self::assertSame('in one episode order in the library Aired and in another in the library DVD', $split->orders(static fn(string $id): string => $id === '1' ? 'Aired' : 'DVD'));
    }

    private static function item(string $id, string $key, string $file, string $library, string $title = 'Firefly'): WatchItem
    {
        return new WatchItem($id, $key, $title, '', 1, 1, ['/media/Firefly/' . $file . '.mkv'], new WatchState(), $library);
    }
}

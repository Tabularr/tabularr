<?php

declare(strict_types=1);

namespace Tests\Unit\Library\History;

use App\Library\History\TitleHistoryStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins how a title's file counts decide its status. */
final class TitleHistoryStatusTest extends TestCase
{
    /** @return iterable<string, array{int, int, int, TitleHistoryStatus}> */
    public static function counts(): iterable
    {
        yield 'every file still here' => [3, 0, 0, TitleHistoryStatus::Here];
        yield 'one file gone, two left' => [2, 1, 0, TitleHistoryStatus::PartlyRemoved];
        yield 'every file gone from disk' => [0, 3, 0, TitleHistoryStatus::Removed];
        yield 'every file gone with its library' => [0, 3, 3, TitleHistoryStatus::LibraryRemoved];
        yield 'some gone with the library, some from disk' => [0, 3, 1, TitleHistoryStatus::Removed];
        yield 'no live file and nothing listed removed' => [0, 0, 0, TitleHistoryStatus::Removed];
        yield 'files waiting only in a work folder' => [1, 0, 0, TitleHistoryStatus::Here];
    }

    #[DataProvider('counts')]
    public function testTheCountsDecideTheStatus(int $filesLive, int $filesRemoved, int $filesLibraryRemoved, TitleHistoryStatus $expected): void
    {
        self::assertSame($expected, TitleHistoryStatus::fromCounts($filesLive, $filesRemoved, $filesLibraryRemoved));
    }
}

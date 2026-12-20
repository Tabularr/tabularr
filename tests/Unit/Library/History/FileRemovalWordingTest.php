<?php

declare(strict_types=1);

namespace Tests\Unit\Library\History;

use App\Config\Model\MediaKind;
use App\Library\Files\DeleteReason;
use App\Library\History\FileHistoryStatus;
use App\Library\History\FileRemoval;
use App\Library\History\FileRemovalWording;
use App\Library\History\HistoryFile;
use App\Library\History\HistoryTitleIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Locks the words a library list or report gives for why a file left the library. */
final class FileRemovalWordingTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?bool, string}> */
    public static function removals(): iterable
    {
        yield 'missing names no task' => [DeleteReason::MISSING, 'Find Duplicates', null, 'Gone from disk'];
        yield 'trashed by a task, still in the trash' => [DeleteReason::TRASHED, 'Find Duplicates', true, 'Trashed by Find Duplicates, still in the trash'];
        yield 'trashed with no task, emptied' => [DeleteReason::TRASHED, '', false, 'Trashed, gone from the trash'];
        yield 'moved by a task' => [DeleteReason::MOVED, 'Change Media Location', null, 'Moved by Change Media Location'];
        yield 'processed' => [DeleteReason::PROCESSED, 'Convert Video', null, 'Replaced by Convert Video'];
        yield 'library removed' => [DeleteReason::LIBRARY_DELETED, '', null, 'The library was removed from Tabularr'];
        yield 'library path removed' => [DeleteReason::LIBRARY_PATH_DELETED, '', null, 'The library path was removed from Tabularr'];
        yield 'upgraded' => [DeleteReason::MEDIA_MANAGER_UPGRADED, '', null, 'Upgraded by the media manager'];
        yield 'an unknown reason reads as stored' => ['someday_reason', '', null, 'someday_reason'];
    }

    #[DataProvider('removals')]
    public function testTheReasonReadsAsAPhrase(string $reason, string $taskLabel, ?bool $inTrash, string $expected): void
    {
        $removal = new FileRemoval('2026-10-01 08:00:00', $reason, $taskLabel === '' ? null : 'abcd1234', $inTrash);

        self::assertSame($expected, FileRemovalWording::why($removal, $taskLabel));
    }

    /**
     * @param list<array{int|null, int}> $missing
     */
    #[DataProvider('missingEpisodes')]
    public function testItNamesTheEpisodesStillMissingWhereOthersOfTheFileAreBack(MediaKind $kind, array $missing, string $expected): void
    {
        $file = new HistoryFile(
            1,
            1,
            1,
            '/shows/A/S01E01-E05.mkv',
            null,
            'S01E01-E05.mkv',
            1,
            null,
            '2026-09-01 00:00:00',
            'media',
            1,
            [],
            $missing,
            new HistoryTitleIdentity(1, $kind, 'A', 2020, '/shows/A', null, null, null, null, null),
            FileHistoryStatus::Removed,
            new FileRemoval('2026-10-01 08:00:00', DeleteReason::MISSING, null, null),
        );

        self::assertSame($expected, FileRemovalWording::whyOf($file, ''));
    }

    /** @return iterable<string, array{MediaKind, list<array{int|null, int}>, string}> */
    public static function missingEpisodes(): iterable
    {
        yield 'every episode gone' => [MediaKind::Series, [], 'Gone from disk'];
        yield 'one episode' => [MediaKind::Series, [[1, 2]], 'Gone from disk. Still missing: S01E02'];
        yield 'episodes that do not follow each other' => [MediaKind::Series, [[1, 1], [1, 3]], 'Gone from disk. Still missing: S01E01, E03'];
        yield 'tracks of two discs' => [MediaKind::Music, [[1, 4], [2, 1]], 'Gone from disk. Still missing: Track 4, Disc 2 Track 1'];
    }
}

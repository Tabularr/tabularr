<?php

declare(strict_types=1);

namespace Tests\Unit\Library\History;

use App\Library\Files\DeleteReason;
use App\Library\History\FileRemoval;
use App\Library\History\FileRemovalWording;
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
}

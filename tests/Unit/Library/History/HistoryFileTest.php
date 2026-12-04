<?php

declare(strict_types=1);

namespace Tests\Unit\Library\History;

use App\Library\History\FileHistoryStatus;
use App\Library\History\FileRemoval;
use App\Library\History\HistoryFile;
use App\Library\History\HistoryTitleIdentity;
use PHPUnit\Framework\TestCase;

/** A task run lists the live file at a version's path while there is one, else the removed version. */
final class HistoryFileTest extends TestCase
{
    public function testAReplacedFileListsAsTheVersionThereNow(): void
    {
        self::assertSame(12, self::file(10, 12, null)->listedFileId());
    }

    public function testALiveVersionListsItself(): void
    {
        self::assertSame(10, self::file(10, null, null)->listedFileId());
    }

    public function testARemovedVersionListsItselfEvenWithALiveFileAtItsPath(): void
    {
        self::assertSame(10, self::file(10, 12, new FileRemoval('2026-10-01 00:00:00', 'missing', null, null))->listedFileId());
    }

    private static function file(int $mediaFileId, ?int $liveFileId, ?FileRemoval $removal): HistoryFile
    {
        return new HistoryFile(
            $mediaFileId,
            1,
            1,
            '/movies/Film/Film.mkv',
            $liveFileId,
            'Film.mkv',
            100,
            null,
            '2026-09-01 00:00:00',
            'movie',
            1,
            null,
            null,
            null,
            new HistoryTitleIdentity(1, null, 'Film', 2020, '/movies/Film', null, null, null, null, null),
            $removal === null ? FileHistoryStatus::Here : FileHistoryStatus::Removed,
            $removal,
        );
    }
}

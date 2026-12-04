<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\OwedReadReopener;
use PHPUnit\Framework\TestCase;

/** The titles holding the reported files are reopened once each, and a file no library holds is left out. */
final class OwedReadReopenerTest extends TestCase
{
    public function testEachTitleHoldingAReportedFileIsReopenedOnce(): void
    {
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnMap([
            ['/media/Show/S01E01.mkv', '/media/Show'],
            ['/media/Show/S01E02.mkv', '/media/Show'],
            ['/elsewhere/x.mkv', ''],
        ]);
        $owedReads = $this->createMock(MediaManagerOwedReads::class);
        $owedReads->expects(self::once())->method('reopen')->with(['/media/Show']);

        (new OwedReadReopener($owedReads, $titles))->reopenTitlesOf(['/media/Show/S01E01.mkv', '/media/Show/S01E02.mkv', '/elsewhere/x.mkv']);
    }
}

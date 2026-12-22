<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Core\Files\TempDirectoryNames;
use App\Core\Utils\RowCast;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A run that was killed while it wrote leaves its file under a waiting name, in the `.tmp/` folder
 * beside its source or in the hidden folder files wait in while they trade names. A library scan
 * of the folder lists none of them as a file of the library, because each is a part of a file that
 * is not in its place, and lists the video beside them as before.
 */
final class ScanLeavesWaitingFilesTest extends EpisodeLibraryTest
{
    public function testAScanListsNoFileThatAKilledRunLeftUnderAWaitingName(): void
    {
        $this->season();
        $this->write($this->season . '/Goedam - S01E01.mkv', 'the bytes of the first episode');
        $output = $this->season . '/' . TempDirectoryNames::OUTPUT . '/' . TempDirectoryNames::waitingName('Goedam - S01E01', '.a1b2c3d4.mkv');
        mkdir(dirname($output));
        $this->write($output, 'half of an output');
        $trading = $this->season . '/.0a1b2c3d' . TempDirectoryNames::TRADING_NAMES_SUFFIX . '/' . TempDirectoryNames::waitingNameOf('Goedam - S01E02.mkv');
        mkdir(dirname($trading));
        $this->write($trading, 'a file that waits while files trade names');

        $this->scan();

        self::assertSame(
            ['Goedam - S01E01.mkv'],
            array_map(static fn(array $row): string => RowCast::string($row['filename'] ?? null), $this->rows('SELECT filename FROM media_files WHERE deleted_at IS NULL ORDER BY filename')),
            'Only the video in its place is a file of the library.',
        );
    }
}

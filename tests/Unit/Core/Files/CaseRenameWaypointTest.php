<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileTransfer;
use PHPUnit\Framework\TestCase;

/**
 * A run stopped in the middle of a case-only rename leaves its file under the temporary name the rename
 * passes through, and Finish Stopped Renames finds that name among the names a folder lists by the new
 * file name the run's list gives, a name too long for the ending included, which the rename shortens.
 */
final class CaseRenameWaypointTest extends TestCase
{
    public function testTheTemporaryNameOfTheNewFileNameIsFound(): void
    {
        self::assertSame(
            'CASE CLIP (2020).mkv.89ee22b9.case-rename-in-progress',
            FileTransfer::caseRenameWaypointAmong('CASE CLIP (2020).mkv', ['Other.mkv', 'CASE CLIP (2020).mkv.89ee22b9.case-rename-in-progress', 'CASE CLIP (2020).en.srt.515c6f8f.case-rename-in-progress']),
        );
    }

    public function testATemporaryNameOfAnotherFileOrOfNoRenameIsNotFound(): void
    {
        self::assertNull(FileTransfer::caseRenameWaypointAmong('CASE CLIP (2020).mkv', ['CASE CLIP (2020).en.srt.515c6f8f.case-rename-in-progress']));
        self::assertNull(FileTransfer::caseRenameWaypointAmong('CASE CLIP (2020).mkv', ['CASE CLIP (2020).mkv.89ee22b9.case-rename-in-progress.part']));
        self::assertNull(FileTransfer::caseRenameWaypointAmong('CASE CLIP (2020).mkv', ['xCASE CLIP (2020).mkv.89ee22b9.case-rename-in-progress']));
    }

    public function testTwoTemporaryNamesOfOneFileNameLeaveItAlone(): void
    {
        self::assertNull(FileTransfer::caseRenameWaypointAmong('Clip.mkv', ['Clip.mkv.89ee22b9.case-rename-in-progress', 'Clip.mkv.11aa22bb.case-rename-in-progress']));
    }

    public function testTheShortenedTemporaryNameOfALongFileNameIsFound(): void
    {
        $long = str_repeat('Long Title ', 22) . '(2020).mkv';
        $shortened = substr($long, 0, 255 - strlen('~12345678.89ee22b9.case-rename-in-progress'));
        $waypoint = $shortened . '~' . substr(hash('sha256', $long), 0, 8) . '.89ee22b9.case-rename-in-progress';
        self::assertSame(255, strlen($waypoint));

        self::assertSame($waypoint, FileTransfer::caseRenameWaypointAmong($long, [$waypoint]));
    }
}

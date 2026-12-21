<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Library\Rename\StoppedRename;
use App\Tasks\System\StoppedRenameSentences;
use PHPUnit\Framework\TestCase;

/** The sentences a person reads about a rename that a stopped run left and that still waits. */
final class StoppedRenameSentencesTest extends TestCase
{
    /**
     * A trade that waits may end with the old file names or the new ones, so it is called not finished, and the
     * subtitles and other files beside a renamed video still have the file names they had.
     */
    public function testARenameThatWaitsSaysWhatTheFilesHaveNow(): void
    {
        $trade = new StoppedRename(4, ['/s/E01.mkv' => '/s/E02.mkv', '/s/E02.mkv' => '/s/E01.mkv'], 0, 'the folder /s is not there now', true, true);
        $beside = new StoppedRename(4, ['/s/Old.mkv' => '/s/New.mkv'], 2, 'another program holds /s/Old.en.srt open', true, false);

        self::assertSame([
            'Rename Files #4 ended while files were trading file names, and the trade is not finished yet, because the folder /s is not there now. Tabularr tries again by itself: E01.mkv, E02.mkv.',
            'Rename Files #4 ended before the subtitles and other files of a video had their new file names, and they still have the old ones, because another program holds /s/Old.en.srt open. Tabularr tries again by itself: Old.mkv.',
        ], StoppedRenameSentences::of('Rename Files #4', [$trade, $beside]));
    }
}

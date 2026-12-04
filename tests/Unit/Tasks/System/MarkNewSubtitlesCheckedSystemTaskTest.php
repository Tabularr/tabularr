<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleOrigin;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleShow;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleStatus;
use App\Tasks\System\MarkNewSubtitlesCheckedSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The page's filters travel to Mark New Subtitles as Checked as a query string and come back as
 * the same filter, on Waiting, because Select All Shown takes only the subtitles that wait.
 */
final class MarkNewSubtitlesCheckedSystemTaskTest extends TestCase
{
    /** @return iterable<string, array{NewSubtitleFilter}> */
    public static function filters(): iterable
    {
        yield 'every subtitle that waits' => [new NewSubtitleFilter()];
        yield 'every filter set' => [new NewSubtitleFilter(NewSubtitleStatus::Waiting, NewSubtitleShow::Shows, NewSubtitleOrigin::External, ['EN', NewSubtitleFilter::NO_LANGUAGE], 'Copper & "Valley" 100%')];
        yield 'All, which marks only what waits' => [new NewSubtitleFilter(null, NewSubtitleShow::Movies, NewSubtitleOrigin::All, ['PT'], '')];
    }

    #[DataProvider('filters')]
    public function testTheFiltersComeBackAsTheyWereSentOnWaiting(NewSubtitleFilter $filter): void
    {
        $text = MarkNewSubtitlesCheckedSystemTask::filterOf($filter);

        self::assertNotSame('', $text, 'The option is never empty, which the task refuses as a launch from elsewhere.');
        self::assertEquals($filter->withStatus(NewSubtitleStatus::Waiting), MarkNewSubtitlesCheckedSystemTask::selection($text)->filter);
    }

    public function testTheClosingLineUsesTheWordsOfThePagesOwnLine(): void
    {
        self::assertSame('1 subtitle is marked as checked, and New Subtitles lists it on Checked.', MarkNewSubtitlesCheckedSystemTask::outcomeSentence(1));
        self::assertSame('335,000 subtitles are marked as checked, and New Subtitles lists them on Checked.', MarkNewSubtitlesCheckedSystemTask::outcomeSentence(335000));
    }
}

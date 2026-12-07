<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Checks;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleFilter;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleOrigin;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSelection;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleShow;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleStatus;
use PHPUnit\Framework\TestCase;

/**
 * The New Subtitles page reads its filter and its selection from a request, so a value the page
 * never sends falls back to that key's default, and the query a filter writes reads back as the
 * same filter.
 */
final class NewSubtitleFilterTest extends TestCase
{
    public function testAnEmptyQueryIsTheFirstViewAndAnUnknownValueFallsBack(): void
    {
        self::assertEquals(NewSubtitleFilter::default(), NewSubtitleFilter::fromInput([]));
        self::assertEquals(NewSubtitleFilter::default(), NewSubtitleFilter::fromInput([
            'status' => 'everything',
            'show' => ['movies'],
            'origin' => 'inside',
            'languages' => ['english', 'e', '', 'x1'],
            'alert' => 'loud',
        ]));
    }

    public function testEachKeyIsReadAndALanguageIsNamedOnce(): void
    {
        $filter = NewSubtitleFilter::fromInput([
            'status' => 'ALL',
            'show' => 'shows',
            'origin' => 'embedded',
            'languages' => ['en', 'EN', ' pt ', 'None'],
            'q' => '  Copper Valley  ',
            'alert' => ' Reads_As ',
        ]);

        self::assertNull($filter->status);
        self::assertSame(NewSubtitleShow::Shows, $filter->show);
        self::assertSame(NewSubtitleOrigin::Embedded, $filter->origin);
        self::assertSame(['EN', 'PT', NewSubtitleFilter::NO_LANGUAGE], $filter->languages);
        self::assertSame('Copper Valley', $filter->search);
        self::assertSame(NewSubtitleAlertKind::ReadsAsAnotherLanguage, $filter->alert);
        self::assertSame('reads_as', $filter->toQuery()['alert'] ?? null);
        self::assertEquals($filter, NewSubtitleFilter::fromInput($filter->toQuery()));
    }

    public function testTheSearchIsCutToItsLongestLength(): void
    {
        $filter = NewSubtitleFilter::fromInput(['q' => str_repeat('é', NewSubtitleFilter::SEARCH_MAX_LENGTH + 50)]);

        self::assertSame(NewSubtitleFilter::SEARCH_MAX_LENGTH, mb_strlen($filter->search));
    }

    public function testSelectAllShownCarriesTheFilterAndCheckedBoxesCarryTheIds(): void
    {
        $all = NewSubtitleSelection::fromInput(['all' => '1', 'status' => 'ignored', 'ids' => [4, 5]]);
        $checked = NewSubtitleSelection::fromInput(['ids' => ['4', 4, '0', '-2', 'x', 9]]);

        self::assertSame(NewSubtitleStatus::Ignored, $all->filter?->status);
        self::assertSame([], $all->ids, 'Select All Shown takes the filter, not the rows that were drawn.');
        self::assertNull($checked->filter);
        self::assertSame([4, 9], $checked->ids);
        self::assertTrue(NewSubtitleSelection::fromInput([])->isEmpty());
    }
}

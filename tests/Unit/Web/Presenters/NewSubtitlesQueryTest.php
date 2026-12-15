<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\SettingsRegistry;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleOrder;
use App\Web\Http\Request;
use App\Web\Presenters\NewSubtitlesQuery;
use App\Web\Presenters\NewSubtitlesView;
use PHPUnit\Framework\TestCase;

/**
 * The New Subtitles page's filters read from a request and written back into the address the
 * page pushes, which a person can copy, paste, and read.
 */
final class NewSubtitlesQueryTest extends TestCase
{
    public function testTheAddressNamesEachLanguageAsTheFormSendsIt(): void
    {
        $query = NewSubtitlesQuery::of(languages: ['fr', 'de']);

        self::assertSame('/new-subtitles?languages[]=fr&languages[]=de', $query->url());
    }

    public function testTheAddressLeavesOutWaitingAndTheFirstPage(): void
    {
        self::assertSame('/new-subtitles', NewSubtitlesQuery::of()->url());
        self::assertSame('/partials/new-subtitles?status=ignored&q=copper%20valley&page=2', NewSubtitlesQuery::of(NewSubtitlesView::Ignored, search: 'copper valley', page: 2)->url(true));
    }

    public function testAnAddressItWroteReadsBackToTheSameFilters(): void
    {
        $query = NewSubtitlesQuery::of(NewSubtitlesView::Checked, 'shows', 'embedded', ['EN', 'none', 'xx1'], 'lantern', 3);
        parse_str((string) parse_url($query->url(), PHP_URL_QUERY), $parsed);
        $input = [];
        foreach ($parsed as $name => $value) {
            $input[(string) $name] = $value;
        }

        self::assertEquals($query, NewSubtitlesQuery::fromRequest(new Request('GET', '/new-subtitles', $input)));
        self::assertSame(['en', 'none'], $query->languages);
    }

    /** The order is in the address only while it is not Title, and every copy of the query keeps it. */
    public function testTheAddressNamesTheOrderUnlessItIsTitle(): void
    {
        $newest = NewSubtitlesQuery::fromRequest(new Request('GET', '/new-subtitles', ['sort' => 'newest']));

        self::assertSame(NewSubtitleOrder::Newest, $newest->order);
        self::assertSame('/new-subtitles?sort=newest&page=2', $newest->withPage(2)->url());
        self::assertSame('/new-subtitles?status=ignored&sort=newest', $newest->withStatus(NewSubtitlesView::Ignored)->url());
        self::assertFalse($newest->isFiltered(), 'An order hides no row.');
        foreach (['title', '', 'size'] as $value) {
            self::assertSame('/new-subtitles', NewSubtitlesQuery::fromRequest(new Request('GET', '/new-subtitles', ['sort' => $value]))->url());
        }
    }

    /**
     * New Subtitles shows 25 rows a page unless the person picks 50 or 100 from the page's menu,
     * and any other number reads as 25, so an address cannot ask for a page the menu does not offer.
     */
    public function testAPageHoldsTwentyFiveRowsUnlessThePersonPicksAnotherSize(): void
    {
        $sized = static fn(string $perPage): int => NewSubtitlesQuery::fromRequest(new Request('GET', '/new-subtitles', ['per_page' => $perPage]))->perPage;

        self::assertSame(25, SettingsRegistry::NEW_SUBTITLES_PAGE_SIZE);
        self::assertSame([25, 50, 100], SettingsRegistry::NEW_SUBTITLES_PAGE_SIZES);
        self::assertSame(25, NewSubtitlesQuery::fromRequest(new Request('GET', '/new-subtitles', []))->perPage);
        self::assertSame([25, 50, 100, 25, 25, 25], [$sized('25'), $sized('50'), $sized('100'), $sized('37'), $sized('100000'), $sized('-1')]);
    }

    public function testTheOffsetAndTheAddressFollowThePageSize(): void
    {
        $query = NewSubtitlesQuery::of(page: 3, perPage: 50);

        self::assertSame(100, $query->offset());
        self::assertSame('/new-subtitles?page=3&per_page=50', $query->url());
        self::assertSame('/new-subtitles', NewSubtitlesQuery::of(perPage: 25)->url());
        self::assertSame(50, $query->withPage(1)->perPage);
        self::assertSame(50, $query->withStatus(NewSubtitlesView::Ignored)->perPage);
        self::assertEquals($query, NewSubtitlesQuery::fromRequest(new Request('GET', '/new-subtitles', ['page' => '3', 'per_page' => '50'])));
    }

    /**
     * The page carries its size in the toolbar's form, so a filter, a row's button, and the pager,
     * which all send the form, keep the size the person picked, and the pager offers the menu.
     */
    public function testTheToolbarCarriesThePageSizeAndThePagerOffersTheMenu(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/new-subtitles-content.php');

        self::assertStringContainsString('<input type="hidden" name="per_page" value="<?= (int) $query->perPage ?>" data-new-subtitles-page-size>', $view);
        self::assertStringNotContainsString("'showPageSize' => false", $view);
        self::assertStringContainsString('SettingsRegistry::NEW_SUBTITLES_PAGE_SIZES', $view);
    }
}

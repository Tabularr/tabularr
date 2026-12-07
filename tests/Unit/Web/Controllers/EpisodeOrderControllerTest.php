<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Database\TitleSearch;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeSeries;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Controllers\EpisodeOrderController;
use App\Web\Controllers\ProviderMatchController;
use App\Web\Http\Request;
use App\Web\Presenters\EpisodeCompareRow;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderPanel;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Services\EpisodeOrderChoices;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\NextEpisodeWarning;
use App\Web\Services\ProviderMatchesNotifier;
use App\Web\Services\TitleModalArt;
use App\Web\Services\WrongEpisodeReview;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The episode order actions over their real views: what each answers with and the event it raises. */
final class EpisodeOrderControllerTest extends TestCase
{
    public function testTheTabDrawsEachOrderAndTheGuardsNotice(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('linesFor')->willReturn(Result::successWithArray([self::line()]));
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('noticeFor')->willReturn(Result::successWithString('Plex shows the wrong episode for 2 files.'));

        $body = $this->controller($orders, $wrong)->tab($this->get())->getBody();

        self::assertStringContainsString('1 of 2 at the same episode number', $body);
        self::assertStringContainsString('Seasons &lt;i&gt;', $body, 'Anyone on TMDB names a group, so its name is escaped.');
        self::assertStringContainsString('Plex shows the wrong episode for 2 files.', $body);
    }

    /**
     * The toast of a finished Set Episode Order in Plex asks where the series it set are listed
     * now, naming each series once, and a request that names none is refused.
     */
    public function testListedSaysWhereTheSeriesAreListedNow(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->expects(self::once())->method('listedNow')->with([7, 12])->willReturn(Result::successWithString('They are listed under Shows Right and Set in Plex now.'));
        $controller = $this->controller($orders);

        $answer = $controller->listed(new Request('GET', '/ui/episode-orders/listed', ['titles' => '7,12,7,x']));

        self::assertSame(200, $answer->getStatusCode());
        self::assertSame(['sentence' => 'They are listed under Shows Right and Set in Plex now.'], \App\Core\Utils\Json::decodeArrayOrEmpty($answer->getBody())['data'] ?? null);
        self::assertSame(400, $controller->listed(new Request('GET', '/ui/episode-orders/listed', ['titles' => '']))->getStatusCode());
    }

    /**
     * Undo on a row of Set in Tabularr hands the series back to the order Tabularr chooses itself,
     * and the answer swaps nothing and draws the page again in place, so the row leaves and the
     * later rows move up, in this tab and every other.
     */
    public function testUndoOnSetInTabularrDrawsThePageAgainInPlace(): void
    {
        $choices = $this->createMock(EpisodeOrderChoices::class);
        $choices->expects(self::once())->method('undoUse')->with(1, 'themoviedb', 'auto', null)->willReturn(Result::successWithString('Undone.'));

        $answer = $this->controller(choices: $choices)->undoUse(new Request('POST', '/ui/title/1/episode-orders/undo-use', [], [], ['service' => 'themoviedb', 'order' => 'auto', 'from' => 'review', 'refill' => '1'], ['id' => '1']));

        self::assertSame('', $answer->getBody());
        self::assertSame('none', $answer->getHeaders()['HX-Reswap'] ?? null);
        self::assertStringContainsString('review-matches-refill', $answer->getHeaders()['HX-Trigger'] ?? '');
    }

    /** The counts leave the specials out, and the tab says how many, which the Episodes tab counts. */
    public function testTheTabSaysHowManySpecialsItDoesNotCount(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('linesFor')->willReturn(Result::successWithArray([self::line()]));
        $orders->method('specials')->willReturnOnConsecutiveCalls(3, 0);
        $controller = $this->controller($orders);

        self::assertStringContainsString('3 specials are not counted.', $controller->tab($this->get())->getBody());
        self::assertStringNotContainsString('not counted', $controller->tab($this->get())->getBody());
    }

    public function testTheTabWarnsOfTheNextEpisodeUntilItIsHidden(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('linesFor')->willReturn(Result::successWithArray([]));
        $next = $this->createMock(NextEpisodeWarning::class);
        $next->method('for')->willReturnOnConsecutiveCalls(Result::successWithString('The next episode airs on December 5 as S02E13 <b>.'), Result::successWithString(''));
        $next->expects(self::once())->method('hide')->with(1)->willReturn(Result::successWithInt(1));
        $controller = $this->controller($orders, next: $next);

        $body = $controller->tab($this->get())->getBody();
        self::assertStringContainsString('as S02E13 &lt;b&gt;.', $body);
        self::assertStringContainsString('hx-post="/ui/title/1/next-episode/hide"', $body);
        self::assertStringNotContainsString('set-episode-order.open-dialog', $body, 'Plex offers no order.');
        self::assertStringNotContainsString('next-episode', $controller->hideNextEpisode($this->post([]))->getBody());
    }

    /** The day Plex stopped offering TheTVDB's orders follows the date format of Settings, as the tab's other dates do. */
    public function testThePlexOffersItColumnNamesTheLastDayOfTheTvdbsOrdersInTheDateFormat(): void
    {
        $tvdb = new EpisodeOrderLine('thetvdb', 'TheTVDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), true);
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('linesFor')->willReturn(Result::successWithArray([self::line(), $tvdb]));

        $body = $this->controller($orders)->tab($this->get())->getBody();

        self::assertStringContainsString('<td>Plex stopped offering it on 2026-12-03</td>', $body);
        self::assertStringNotContainsString('December 3', $body);
    }

    /** The warning opens the orders Plex offers, beside the link under the table that does. */
    public function testTheWarningOffersTheOrdersOfPlex(): void
    {
        $offered = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'official:', [], new EpisodeOrderScore(1, 1, 0, 0, null), false, 'Offered', false);
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('linesFor')->willReturn(Result::successWithArray([$offered]));
        $next = self::createStub(NextEpisodeWarning::class);
        $next->method('for')->willReturnOnConsecutiveCalls(Result::successWithString('It airs as S02E13.'), Result::successWithString(''));
        $controller = $this->controller($orders, next: $next);

        self::assertSame(2, substr_count($controller->tab($this->get())->getBody(), 'data-action="set-episode-order.open-dialog"'));
        self::assertSame(1, substr_count($controller->tab($this->get())->getBody(), 'data-action="set-episode-order.open-dialog"'));
    }

    public function testTheMarkOfTheBestFitNamesTheProviderAndNeedsTwoOfItsOrders(): void
    {
        $line = static fn(string $service, string $provider, string $label, bool $best, int $same): EpisodeOrderLine => new EpisodeOrderLine($service, $provider, $label, strtolower($label) . ':', [], new EpisodeOrderScore($same, 2 - $same, 0, 0, null), !$best, '', $best);
        $tvdb = $line('thetvdb', 'TheTVDB', 'Aired', false, 2);
        $body = function (EpisodeOrderLine ...$lines): string {
            $orders = self::createStub(EpisodeOrderReview::class);
            $orders->method('linesFor')->willReturn(Result::successWithArray(array_values($lines)));

            return $this->controller($orders)->tab($this->get())->getBody();
        };

        self::assertStringContainsString('Closest', $body($line('themoviedb', 'TMDB', 'Aired', true, 1), $line('themoviedb', 'TMDB', 'Absolute', false, 0), $tvdb));
        self::assertStringNotContainsString(' TMDB fit', $body($line('themoviedb', 'TMDB', 'Aired', true, 1), $tvdb), 'One order is the best of none.');
        self::assertStringNotContainsString(' TMDB fit', $body($line('themoviedb', 'TMDB', 'Aired', true, 0), $line('themoviedb', 'TMDB', 'Absolute', false, 0), $tvdb), 'No file fits it.');
    }

    public function testShowFilesOpensTheSeriesAloneAndAFailedOrderSaysWhy(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('linesFor')->willReturn(Result::successWithArray([self::line()]));
        $orders->method('failures')->willReturn(['TMDB Seasons could not be fetched: TMDB answered 500.']);
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('noticeFor')->willReturn(Result::successWithString('Plex shows the wrong episode for 2 files.'));

        $body = $this->controller($orders, $wrong)->tab($this->get())->getBody();

        self::assertStringContainsString('href="/metadata-matches/servers?view=wrong&amp;title=1"', $body);
        self::assertStringContainsString('TMDB Seasons could not be fetched: TMDB answered 500.', $body);
    }

    public function testTheWrongEpisodesCsvKeepsToTheSeries(): void
    {
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->method('kinds')->willReturn([ShownEpisodeKind::Another]);
        $wrong->expects(self::once())->method('page')->with([ShownEpisodeKind::Another], -1, 0, 7)->willReturn(Result::successWithArray([]));

        self::assertSame(200, $this->controller(null, $wrong)->exportWrong($this->get(['title' => '7']))->getStatusCode());
    }

    public function testTheSideBySideListEscapesNamesAndOffersChoicesForAFileNoMatchIsSureOf(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->expects(self::once())->method('compare')->with(1, 'themoviedb', 'alternate:g1')->willReturn(Result::successWithArray(self::compared()));

        $response = $this->controller($orders)->compare($this->get(['pick' => 'themoviedb|alternate:g1']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('&lt;b&gt;Salt', $response->getBody());
        self::assertStringNotContainsString('<b>Salt', $response->getBody());
        self::assertSame(2, substr_count($response->getBody(), 'eo-choice'));
        self::assertSame(1, substr_count($response->getBody(), 'data-action="episode-compare.change"'), 'A sure match shows its list when it is asked for.');
        self::assertStringContainsString('<template id="eo-free">', $response->getBody());
        self::assertStringContainsString('<optgroup label="Held by Another File">', $response->getBody());
        self::assertStringContainsString('id="episode-compare-status" role="alert"', $response->getBody());
    }

    public function testASeriesWithNothingToCompareIsNotFoundAndABrokenDatabaseIsAnError(): void
    {
        $none = self::createStub(EpisodeOrderReview::class);
        $none->method('compare')->willReturn(Result::invalidArgumentFailure('The series holds no episode order to compare.'));
        $broken = self::createStub(EpisodeOrderReview::class);
        $broken->method('compare')->willReturn(Result::databaseFailure('The episodes could not be read.'));

        self::assertSame(404, $this->controller($none)->compare($this->get())->getStatusCode());
        self::assertSame(500, $this->controller($broken)->compare($this->get())->getStatusCode());
        self::assertSame(404, $this->controller($none)->exportCompare($this->get())->getStatusCode());
    }

    public function testAnAnswerDrawsTheListAgainAndARefusedOneSaysWhy(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $asked = [];
        $orders->method('answer')->willReturnCallback(static function (int $title, int $entry, string $service, array $ids) use (&$asked): Result {
            $asked[] = $ids;

            return $ids[0] === '43' ? Result::success('Series merged.') : Result::invalidArgumentFailure('The provider lists no such episode of this series.');
        });
        $orders->method('compare')->willReturn(Result::successWithArray(self::compared()));
        $controller = $this->controller($orders);

        $kept = $controller->answer($this->post(['entry_id' => '7', 'service' => 'themoviedb', 'order' => 'aired:', 'provider_ids' => ['43', ' 44 ', '', '43']]));
        self::assertSame([['43', '44']], $asked, 'Each list of the file sends its episode, a blank list sends none, and each episode is sent once.');
        self::assertSame(200, $kept->getStatusCode());
        self::assertStringContainsString('eo-choice', $kept->getBody());
        self::assertStringNotContainsString('role="dialog"', $kept->getBody(), 'Only the list is drawn again.');

        $refused = $controller->answer($this->post(['entry_id' => '7', 'service' => 'themoviedb', 'provider_ids' => ['9']]));
        self::assertSame(400, $refused->getStatusCode());
        self::assertStringContainsString('lists no such episode', $refused->getBody());
        self::assertSame(400, $controller->answer($this->post(['entry_id' => '0', 'service' => 'themoviedb']))->getStatusCode());
    }

    public function testHidingOnReviewMatchesReplacesTheRowAndOnTheTabDrawsItAgain(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('setHidden')->willReturn(Result::successWithString('Hidden. It stays under Hidden until you unhide it.', '', LogLevel::Info));
        $orders->method('linesFor')->willReturn(Result::successWithArray([self::line()]));
        $controller = $this->controller($orders);

        $row = $controller->hide($this->post([]));
        self::assertSame(ProviderMatchController::CHANGED_EVENT, $row->getHeaders()['HX-Trigger'] ?? null);
        self::assertStringContainsString('It stays under Hidden', $row->getBody());
        self::assertStringNotContainsString('1 of 2 at the same episode number', $row->getBody());

        $tab = $controller->unhide($this->post(['from' => 'tab']));
        self::assertStringContainsString('1 of 2 at the same episode number', $tab->getBody());
    }

    public function testTmdbsOrdersAreFetchedOnlyWhenAskedFor(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->method('linesFor')->willReturn(Result::successWithArray([self::line()]));
        $orders->method('canFetch')->willReturn(true);
        $orders->expects(self::once())->method('fetchOrders')->willReturn(Result::dependencyFailure('TMDB did not answer.'));
        $controller = $this->controller($orders);

        self::assertStringContainsString('/episode-orders/fetch', $controller->tab($this->get())->getBody());
        self::assertStringContainsString('TMDB did not answer.', $controller->fetchOrders($this->post([]))->getBody());
    }

    public function testAHiddenFileTakesItsRowAway(): void
    {
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->expects(self::once())->method('hide')->with(1, null)->willReturn(Result::successWithString('Hidden.'));

        $response = $this->controller(null, $wrong)->hideFile($this->post([]));

        self::assertSame(['', ProviderMatchController::CHANGED_EVENT . ', ' . ProviderMatchesNotifier::REFILL_EVENT, 'none'], [$response->getBody(), $response->getHeaders()['HX-Trigger'] ?? null, $response->getHeaders()['HX-Reswap'] ?? null]);
    }

    /**
     * Hide All on the table of Media Server Episodes hides the files of the series of the kind its
     * view lists, or of every kind on All, and answers with nothing, after which the view draws its
     * page again in place without the series' rows, where the series' Order tab gets the tab drawn again.
     */
    public function testHideAllOnTheTableHidesTheViewsKindAndTakesTheSeriesAway(): void
    {
        $asked = [];
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->expects(self::exactly(2))->method('hide')->willReturnCallback(static function (?int $rowId, ?int $titleId, ?ShownEpisodeKind $only = null) use (&$asked): Result {
            $asked[] = [$rowId, $titleId, $only];

            return Result::successWithString('Hidden.');
        });
        $controller = $this->controller(null, $wrong);

        $one = $controller->hideTitle($this->post(['from' => 'review', 'group' => 'unmatched']));
        $all = $controller->hideTitle($this->post(['from' => 'review', 'group' => '']));

        self::assertSame(['', ProviderMatchController::CHANGED_EVENT . ', ' . ProviderMatchesNotifier::REFILL_EVENT, 'none'], [$one->getBody(), $one->getHeaders()['HX-Trigger'] ?? null, $one->getHeaders()['HX-Reswap'] ?? null]);
        self::assertSame('', $all->getBody());
        self::assertSame([[null, 1, ShownEpisodeKind::Unmatched], [null, 1, null]], $asked);
    }

    /** Unhide on Hidden takes the file's row away there and tells every open page, so Hidden's count and the view the file returns to follow it. */
    public function testAnUnhiddenFileTakesItsRowAwayFromHidden(): void
    {
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->expects(self::once())->method('unhide')->with(1)->willReturn(Result::successWithString('Unhidden.'));

        $response = $this->controller(null, $wrong)->unhideFile($this->post([]));

        self::assertSame(['', ProviderMatchController::CHANGED_EVENT . ', ' . ProviderMatchesNotifier::REFILL_EVENT, 'none'], [$response->getBody(), $response->getHeaders()['HX-Trigger'] ?? null, $response->getHeaders()['HX-Reswap'] ?? null]);
    }

    /** Hiding a series or one of its files tells every open page, so their counts follow it as the tab that hid it does. */
    public function testEachHideTellsEveryOpenPage(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('setHidden')->willReturn(Result::successWithString('Hidden.', '', LogLevel::Info));
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('hide')->willReturn(Result::successWithString('Hidden.'));
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::exactly(2))
            ->method('publishEvent')
            ->with(MercureTopics::tasks(), self::isInstanceOf(ProviderMatchesChangedEvent::class))
            ->willReturn(Result::success());
        $controller = $this->controller($orders, $wrong, notifier: new ProviderMatchesNotifier($publisher, new ResultHandler(self::createStub(LoggerInterface::class))));

        $controller->hide($this->post([]));
        $controller->hideFile($this->post([]));
    }

    public function testTheSideBySideListIsACsvFileNamedAfterTheSeries(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('compare')->willReturn(Result::successWithArray(self::compared()));

        $response = $this->controller($orders)->exportCompare($this->get(['service' => 'themoviedb', 'order' => 'aired:']));

        self::assertSame('text/csv; charset=UTF-8', $response->getHeaders()['Content-Type'] ?? null);
        self::assertStringContainsString('attachment; filename="Series 1 - TMDB Seasons i.csv"', $response->getHeaders()['Content-Disposition'] ?? '', 'The file is named after the series and the order it compares, so two exports in a row keep apart.');
        self::assertStringContainsString('TMDB Number', $response->getBody());
        self::assertStringContainsString('Different Episode Number', $response->getBody());
    }

    /**
     * The CSV file of each view of Media Server Episodes holds the files that view lists: Waiting
     * for Episodes the files of the series that wait under Episode Matching, and Wrong Episodes the rest.
     */
    public function testTheWrongEpisodesCsvKeepsToTheSeriesOfItsView(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('wrongViewSeries')->willReturnCallback(static fn(bool $waiting, ?int $titleId): Result => Result::successWithNullableObject($waiting ? ShownEpisodeSeries::only([4, 9]) : ShownEpisodeSeries::except([4, 9]), ShownEpisodeSeries::class, ''));
        $splits = [];
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('kinds')->willReturn([ShownEpisodeKind::Another]);
        $wrong->method('page')->willReturnCallback(static function (array $kinds, int $limit, int $offset, ?int $titleId, ?TitleSearch $search, ?ShownEpisodeSeries $split) use (&$splits): Result {
            $splits[] = $split;

            return Result::successWithArray([]);
        });

        $waiting = $this->controller($orders, $wrong)->exportWrong($this->get(['view' => 'wrong-waiting']));
        $shown = $this->controller($orders, $wrong)->exportWrong($this->get());

        self::assertEquals([ShownEpisodeSeries::only([4, 9]), ShownEpisodeSeries::except([4, 9])], $splits);
        self::assertStringContainsString('attachment; filename="media-server-episodes-waiting.csv"', $waiting->getHeaders()['Content-Disposition'] ?? '');
        self::assertStringContainsString('attachment; filename="media-server-episodes-wrong.csv"', $shown->getHeaders()['Content-Disposition'] ?? '');
    }

    public function testTheWrongEpisodesCsvListsOnlyTheKindsThatAreOn(): void
    {
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->method('kinds')->willReturn([ShownEpisodeKind::Another]);
        $wrong->expects(self::once())->method('page')->with([], -1, 0, null)->willReturn(Result::successWithArray([]));

        self::assertSame(200, $this->controller(null, $wrong)->exportWrong($this->get(['group' => 'unmatched']))->getStatusCode());
    }

    /** The CSV file of a group holds the series the page shows, so it reads the group with the page's search. */
    public function testTheGroupsCsvKeepsTheSearch(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->expects(self::exactly(2))->method('page')
            ->with(EpisodeOrderGroup::Ended, -1, 0, self::callback(static fn(?TitleSearch $search): bool => in_array($search?->text, ['star', null], true)))
            ->willReturnCallback(static fn(EpisodeOrderGroup $group, int $limit, int $offset, ?TitleSearch $search): Result => Result::successWithArray($search === null ? [] : [new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Ended, [1 => 2], [self::line()], '', '', '', false, true, null)]));

        $found = $this->controller($orders)->exportGroup($this->get(['group' => 'ended', 'q' => ' star ']))->getBody();
        $whole = $this->controller($orders)->exportGroup($this->get(['group' => 'ended', 'q' => '  ']))->getBody();

        self::assertStringContainsString('Star Harbor', $found);
        self::assertCount(1, explode("
", trim(str_replace("
", '', $whole))), 'A blank search narrows nothing, and this stand-in group is empty without one.');
    }

    /** The CSV file of Media Server Episodes holds the files the page shows, so it reads them with the page's search. */
    public function testTheWrongEpisodesCsvKeepsTheSearch(): void
    {
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->method('kinds')->willReturn([ShownEpisodeKind::Another, ShownEpisodeKind::Unmatched]);
        $wrong->expects(self::once())->method('page')
            ->with([ShownEpisodeKind::Another], -1, 0, 7, self::callback(static fn(?TitleSearch $search): bool => $search?->text === 'zzqx'))
            ->willReturn(Result::successWithArray([]));

        $response = $this->controller(null, $wrong)->exportWrong($this->get(['group' => 'another', 'title' => '7', 'q' => 'zzqx']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame("\u{FEFF}Series,Year,File,File Holds,Media Server,Kind,It Shows,It Dates It,Since", trim(str_replace("
", '', $response->getBody())), 'A search that matches nothing saves the header alone.');
    }

    public function testTheGroupsCsvSaysWhetherTheNewestEpisodeFits(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $row = static fn(int $id, ?bool $fits): EpisodeOrderReviewRow => new EpisodeOrderReviewRow($id, 'Series ' . $id, 2024, '/tv/' . $id, 'continuing', EpisodeOrderGroup::Needs, [1 => 2], [self::line()], '', '', '', $fits === false, true, $fits);
        $orders->method('page')->willReturn(Result::successWithArray([$row(1, true), $row(2, false), $row(3, null)]));

        $lines = explode("
", str_replace("\r", '', trim($this->controller($orders)->exportGroup($this->get(['group' => 'needs']))->getBody())));

        self::assertStringEndsWith(',Newest Episode at the Same Episode Number', $lines[0]);
        self::assertSame(['Yes', 'No', ''], array_map(static fn(string $line): string => substr($line, (int) strrpos($line, ',') + 1), array_slice($lines, 1)));
    }

    public function testAnOrderSavedWithoutItsFetchIsAnError(): void
    {
        $choices = self::createStub(EpisodeOrderChoices::class);
        $panel = static fn(bool $error): EpisodeOrderPanel => new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], $error ? 'Saved, but the refetch could not be queued: Busy.' : 'Saved.', $error);
        $choices->method('choose')->willReturnOnConsecutiveCalls(Result::successWithObject($panel(true)), Result::successWithObject($panel(false)));
        $controller = $this->controller(choices: $choices);

        $failed = $controller->useOrder($this->post(['service' => 'themoviedb', 'order' => 'aired:']))->getBody();
        self::assertStringContainsString('inline-status--error', $failed);
        self::assertStringContainsString('could not be queued: Busy.', $failed);
        self::assertStringContainsString('inline-status--success', $controller->useOrder($this->post(['service' => 'themoviedb', 'order' => 'aired:']))->getBody());
    }

    public function testAnOrderThatMovedTheFirstSourceOffersToTakeItBack(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('linesFor')->willReturn(Result::successWithArray([self::line()]));
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('choose')->willReturnOnConsecutiveCalls(
            Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.', undo: '')),
            Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')),
        );
        $controller = $this->controller($orders, choices: $choices);
        $post = $this->post(['from' => 'tab', 'service' => 'themoviedb', 'order' => 'aired:']);

        $moved = $controller->useOrder($post);
        self::assertStringContainsString('Undo First Source', $moved->getBody());
        self::assertStringContainsString('&quot;first_source&quot;:&quot;&quot;', $moved->getBody());
        self::assertStringContainsString('"quiet":true', $moved->getHeaders()['HX-Trigger-After-Settle'] ?? '');

        $stayed = $controller->useOrder($post);
        self::assertStringNotContainsString('Undo First Source', $stayed->getBody());
        self::assertArrayNotHasKey('HX-Trigger-After-Settle', $stayed->getHeaders());
    }

    /** A row of Metadata Matches becomes a line with the same Undo as the Order tab. */
    public function testARowOfReviewMatchesOffersToTakeTheFirstSourceBackToo(): void
    {
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('choose')->willReturnOnConsecutiveCalls(
            Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.', undo: 'plex')),
            Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')),
        );
        $controller = $this->controller(choices: $choices);
        $post = $this->post(['service' => 'themoviedb', 'order' => 'aired:']);

        $moved = $controller->useOrder($post);
        self::assertStringContainsString('Undo First Source', $moved->getBody());
        self::assertStringContainsString('&quot;first_source&quot;:&quot;plex&quot;', $moved->getBody());
        self::assertStringContainsString('"quiet":true', $moved->getHeaders()['HX-Trigger-After-Settle'] ?? '');

        self::assertStringNotContainsString('Undo First Source', $controller->useOrder($post)->getBody());
    }

    /**
     * Use on a card of Metadata Matches draws the card again rather than a line in its place, so
     * Set in Plex stays one click away, and over it says what Use did with an Undo that names the
     * order chosen before and the first source Use moved.
     */
    public function testUseOnACardDrawsTheCardAgainWithAnUndoOfTheOrderAndTheFirstSource(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $choices = $this->createMock(EpisodeOrderChoices::class);
        $choices->expects(self::once())->method('chosenValue')->with(1, 'themoviedb')->willReturn(Result::successWithString('aired:'));
        $choices->expects(self::once())->method('choose')->with(1, 'themoviedb', 'alternate:g1')
            ->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved. TMDB fetches this series\' episodes again in the background.', undo: 'thetvdb')));
        $body = $this->controller($orders, choices: $choices)->useOrder($this->post(['from' => 'review', 'at' => 'way', 'service' => 'themoviedb', 'order' => 'alternate:g1']))->getBody();

        self::assertStringContainsString('<article class="card card--sm pm-row pm-row--episodes" data-match-target data-match-title="', $body, 'The card stays.');
        self::assertStringContainsString('hx-post="/ui/title/1/episode-orders/undo-use" hx-vals="{&quot;service&quot;:&quot;themoviedb&quot;,&quot;order&quot;:&quot;aired:&quot;,&quot;first_source&quot;:&quot;thetvdb&quot;,&quot;at&quot;:&quot;way&quot;,&quot;used_service&quot;:&quot;themoviedb&quot;,&quot;used&quot;:&quot;alternate:g1&quot;}"', $body);
        self::assertMatchesRegularExpression('~<div class="pm-way__act">\s*<button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use"~', $body, 'The Undo stands where the Use button that was pressed stood, first among the way\'s buttons.');
        self::assertMatchesRegularExpression('~data-row-action="undo-use"[^>]*data-done-notice="Saved\. TMDB fetches this series&#039; episodes again in the background\." data-done-tone="success" data-on-mount="review-matches\.done-toast"~', $body, 'What Use did is a toast beside the Undo.');
        self::assertStringNotContainsString('class="pm-done"', $body, 'No line under the header says what Use did.');
        self::assertStringContainsString('data-set-order-wish="best">Set in Plex…</button>', $body, 'Set in Plex is still there.');
        self::assertStringNotContainsString('Undo First Source', $body);
    }

    /**
     * Set in Tabularr pressed in the ways out of a series that then shows right, so the card drawn
     * again lists no way out, keeps the row of the way that was pressed, saying it is done, with the
     * Undo in its button's place, and no line under the header.
     */
    public function testSetInTabularrOnACardThatNowShowsRightKeepsThePressedWaysRowWithItsUndo(): void
    {
        $right = new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Fits, [1 => 2], [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), true, EpisodeOrderLine::OFFERED, true),
        ], 'Plex: the library\'s default order', '', '', false, true, tmdbService: 'themoviedb', tmdbId: '7');
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject($right, EpisodeOrderReviewRow::class, ''));
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('aired:'));
        $choices->method('choose')->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')));

        $body = $this->controller($orders, choices: $choices)->useOrder($this->post(['from' => 'review', 'at' => 'way', 'service' => 'themoviedb', 'order' => 'alternate:g1']))->getBody();

        self::assertStringNotContainsString('class="pm-done"', $body, 'The Undo does not move to the top of the card.');
        self::assertStringContainsString('<bdi>Set Episode Order in Tabularr</bdi>: <span class="pm-way__order"><bdi>TMDB Seasons</bdi></span>', $body);
        self::assertStringContainsString('Done. Tabularr numbers TMDB\'s episodes by TMDB Seasons now.', html_entity_decode($body, ENT_QUOTES));
        self::assertMatchesRegularExpression('~<div class="pm-way__act">\s*<button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use"[^>]*data-done-notice="Saved\."~', $body, 'The Undo stands in the place of the button that was pressed.');
        self::assertSame(1, substr_count($body, 'data-row-action="undo-use"'));
    }

    /** Undo chooses the order chosen before and puts the first source back, and the card draws itself again with no Undo of its own. */
    public function testUndoOnACardChoosesTheOrderBeforeAndDrawsTheCardAgain(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $choices = $this->createMock(EpisodeOrderChoices::class);
        $choices->expects(self::once())->method('undoUse')->with(1, 'themoviedb', 'aired:', 'thetvdb')
            ->willReturn(Result::successWithString('Undone. Tabularr numbers this series as it did before, and TMDB fetches its episodes again in the background.'));
        $body = $this->controller($orders, choices: $choices)->undoUse($this->post(['service' => 'themoviedb', 'order' => 'aired:', 'first_source' => 'thetvdb', 'at' => 'way', 'used_service' => 'themoviedb', 'used' => 'alternate:g1']))->getBody();

        self::assertStringContainsString('data-match-target', $body);
        self::assertStringNotContainsString('episode-orders/undo-use', $body, 'An Undo is not undone again.');
        self::assertMatchesRegularExpression('~data-row-action="use-order"[^>]*data-done-notice="Undone\. Tabularr numbers this series as it did before~', $body, 'What the Undo did is a toast beside the Use button, which is back in its place.');
    }

    /**
     * A Use that moved the first source from the default posts an empty first source with its
     * Undo, and the Undo puts the default back, because an empty value is the default and not a
     * value left out. Read as left out, the series kept the provider first after the Undo, so its
     * names, seasons, and episodes stayed the provider's.
     */
    public function testUndoPutsBackTheDefaultFirstSourceThatAnEmptyValueNames(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $choices = $this->createMock(EpisodeOrderChoices::class);
        $choices->expects(self::once())->method('undoUse')->with(1, 'themoviedb', 'auto', self::identicalTo(''))
            ->willReturn(Result::successWithString('Undone. Tabularr numbers this series as it did before, and TMDB fetches its episodes again in the background.'));

        $this->controller($orders, choices: $choices)->undoUse($this->post(['service' => 'themoviedb', 'order' => 'auto', 'first_source' => '', 'at' => 'way', 'used_service' => 'themoviedb', 'used' => 'alternate:g1']));
    }

    /** An Undo of a Use that moved no first source leaves the first source alone. */
    public function testUndoOfAUseThatMovedNoFirstSourceLeavesItAlone(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $choices = $this->createMock(EpisodeOrderChoices::class);
        $choices->expects(self::once())->method('undoUse')->with(1, 'themoviedb', 'auto', self::isNull())
            ->willReturn(Result::successWithString('Undone.'));

        $this->controller($orders, choices: $choices)->undoUse($this->post(['service' => 'themoviedb', 'order' => 'auto', 'at' => 'way', 'used_service' => 'themoviedb', 'used' => 'alternate:g1']));
    }

    /**
     * Use pressed in an order's menu puts Undo Use in Tabularr in that menu in place of its Use,
     * and the toast stands beside the order's name, so the way's own Use button stays as it was.
     */
    public function testUseFromAnOrdersMenuPutsItsUndoInThatMenu(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('aired:'));
        $choices->method('choose')->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')));
        $body = $this->controller($orders, choices: $choices)->useOrder($this->post(['from' => 'review', 'at' => 'menu', 'service' => 'themoviedb', 'order' => 'alternate:g1']))->getBody();

        self::assertMatchesRegularExpression('~<button type="button" class="menu-item" role="menuitem" data-row-action="undo-use" hx-post="/ui/title/1/episode-orders/undo-use"\s*hx-vals="[^"]*&quot;at&quot;:&quot;menu&quot;[^"]*"[^>]*>Undo Set in Tabularr</button>~', $body, 'The menu offers the Undo where its Set in Tabularr stood.');
        self::assertMatchesRegularExpression('~data-action="review-matches\.order-menu" data-done-notice="Saved\." data-done-tone="success" data-on-mount="review-matches\.done-toast"~', $body, 'The toast stands beside the order\'s name.');
        self::assertStringNotContainsString('<div class="pm-way__act">' . "\n" . '<button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use"', $body);
        self::assertSame(1, substr_count($body, 'data-row-action="undo-use"'), 'The way keeps its Use, so the Undo is offered once.');
        self::assertStringNotContainsString('class="pm-done"', $body);
    }

    /**
     * A place a request names that the card does not know is read as the button of the ways out,
     * so the Undo and its toast stand there, and the unknown name is not carried to the Undo.
     */
    public function testUseFromAnUnknownPlacePutsItsUndoInTheWay(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('aired:'));
        $choices->method('choose')->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')));
        $body = $this->controller($orders, choices: $choices)->useOrder($this->post(['from' => 'review', 'at' => 'elsewhere', 'service' => 'themoviedb', 'order' => 'alternate:g1']))->getBody();

        self::assertMatchesRegularExpression('~<div class="pm-way__act">\s*<button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use"[^>]*data-done-notice="Saved\."~', $body);
        self::assertStringNotContainsString('class="pm-done"', $body);
        self::assertSame(1, substr_count($body, 'data-row-action="undo-use"'));
        self::assertStringNotContainsString('&quot;at&quot;:&quot;elsewhere&quot;', $body, 'A place the card does not know is not carried to the Undo.');
    }

    /** A series that no longer has a card after Use, such as one whose last file went, says what Use did in a line. */
    public function testUseOnACardWhoseSeriesHasNoCardNowSaysWhatItDidInALine(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(null, EpisodeOrderReviewRow::class, ''));
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('auto'));
        $choices->method('choose')->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')));
        $body = $this->controller($orders, choices: $choices)->useOrder($this->post(['from' => 'review', 'service' => 'themoviedb', 'order' => 'alternate:g1']))->getBody();

        self::assertStringContainsString('Saved.', $body);
        self::assertStringNotContainsString('pm-seasons', $body);
    }

    /** A series ready to switch whose best order Plex offers, as a card draws it. */
    private static function card(): EpisodeOrderReviewRow
    {
        return new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], null, true),
        ], 'Plex: the library\'s default order', '', '', false, true, tmdbService: 'themoviedb', tmdbId: '7');
    }

    private function controller(?EpisodeOrderReview $orders = null, ?WrongEpisodeReview $wrong = null, ?EpisodeOrderChoices $choices = null, ?NextEpisodeWarning $next = null, ?ProviderMatchesNotifier $notifier = null): EpisodeOrderController
    {
        $logger = self::createStub(LoggerInterface::class);
        if ($wrong === null) {
            $wrong = self::createStub(WrongEpisodeReview::class);
            $wrong->method('noticeFor')->willReturn(Result::successWithString(''));
        }

        if ($orders === null) {
            $orders = self::createStub(EpisodeOrderReview::class);
            $orders->method('wrongViewSeries')->willReturn(Result::successWithNullableObject(null, ShownEpisodeSeries::class, ''));
        }
        if ($next === null) {
            $next = self::createStub(NextEpisodeWarning::class);
            $next->method('for')->willReturn(Result::successWithString(''));
        }

        return new EpisodeOrderController(
            $orders,
            $next,
            $choices ?? self::createStub(EpisodeOrderChoices::class),
            $wrong,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            new ResultHandler($logger),
            self::createStub(TitleModalArt::class),
            $logger,
            new \App\Core\Utils\DateFormatterFactory(self::createStub(\App\Config\Config::class), new \App\Config\Automatic\AutomaticSettings()),
            $notifier ?? new ProviderMatchesNotifier(self::createConfiguredStub(MercurePublisher::class, ['publishEvent' => Result::success()]), new ResultHandler($logger)),
        );
    }

    /** @param array<string, string> $query */
    private function get(array $query = []): Request
    {
        return new Request('GET', '/partials/title/1/episode-orders', $query, [], [], ['id' => '1']);
    }

    /** @param array<string, string|list<string>> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/ui/title/1/episode-orders/hide', [], [], $body, ['id' => '1']);
    }

    private static function line(): EpisodeOrderLine
    {
        return new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons <i>', 'alternate:g1', [1 => 2], new EpisodeOrderScore(1, 1, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
    }

    /** @return array{title: string, service: string, provider: string, value: string, lines: list<EpisodeOrderLine>, rows: list<EpisodeCompareRow>, free: list<array{value: string, label: string}>, answered: bool} */
    private static function compared(): array
    {
        return [
            'title'    => 'Series 1',
            'service'  => 'themoviedb',
            'provider' => 'TMDB',
            'value'    => 'alternate:g1',
            'lines'    => [self::line()],
            'rows'     => [
                new EpisodeCompareRow(5, 'S01E01', 'The Amber Gate', '2024-01-01', 'S01E01', 'The Amber Gate', '2024-01-01', EpisodeMatchState::Sure, ['Date'], EpisodeOrderFit::Same, [['value' => 'auto', 'label' => 'Automatic']], 'auto'),
                new EpisodeCompareRow(7, 'S02E01', '<b>Salt and Copper</b>', '', 'S01E02', 'Salt', '', EpisodeMatchState::Review, [], EpisodeOrderFit::Other, [['value' => 'auto', 'label' => 'Automatic']], 'auto'),
            ],
            'free'     => [['value' => '43', 'label' => 'S01E03 Landfall']],
            'held'     => [['value' => '41', 'label' => 'S01E01 The Amber Gate (S01E01)']],
            'answered'  => false,
            'setInPlex' => false,
            'wish'      => '',
        ];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Database\TitleSearch;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use App\Library\EpisodeGuard\ShownEpisodeSeries;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\NextEpisode\NextEpisode;
use App\MetadataProvider\NextEpisode\NextEpisodeFit;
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
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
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
    /**
     * The tab draws the season table of the series' card from the same partial, with the Used By
     * and In Plex columns and the Closest mark, and the warning of what a media server
     * shows wrong, and offers no menu, no choice, and no button that changes anything.
     */
    public function testTheTabShowsTheCardsSeasonTableAndChangesNothing(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(group: EpisodeOrderGroup::Fits), EpisodeOrderReviewRow::class, ''));
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('noticeFor')->willReturn(Result::successWithString('Plex shows the wrong episode for 2 files.'));

        $body = $this->controller($orders, $wrong)->tab($this->get())->getBody();

        self::assertStringContainsString('<table class="pm-seasons pm-seasons--orders" style="--pm-users-icons: 1">', $body);
        self::assertStringContainsString('<th scope="col" class="pm-seasons__plex">In Plex</th>', $body);
        self::assertMatchesRegularExpression('~<th scope="row" class="pm-seasons__name">\s*(?:<\?php.*?\?>)?\s*<span class="pm-seasons__name-line">\s*<span class="pm-seasons__label"><bdi>On Disk</bdi></span>~', $body);
        self::assertMatchesRegularExpression('~<span class="pm-seasons__label"><bdi>TMDB Seasons &lt;i&gt;</bdi></span>\s*<small[^>]*>Closest</small>~', $body, 'Anyone on TMDB names a group, so its name is escaped and isolated.');
        // OWNER-ORDER-USED-BY-ICONS: each app's icon stands on the order it uses, with its reason as its tooltip, and OWNER-USED-BY-NO-BLANK-SLOTS: a row keeps no place for an app that uses another order.
        self::assertStringContainsString('<th scope="col" class="pm-seasons__users">Used By</th>', $body);
        self::assertMatchesRegularExpression('~<tr data-season-row="tmdb"[^>]*>.*?<td class="pm-seasons__users"><span class="pm-users"><span class="pm-users__app" data-tooltip="Tabularr numbers this series by TMDB Aired \(matches Sonarr\)."><span class="pm-users__logo pm-users__logo--tabularr" role="img" aria-label="Tabularr numbers this series by TMDB Aired \(matches Sonarr\)."><span class="logo" aria-hidden="true"></span></span></span></span></td>~s', $body, 'A row lists only the apps that use its order, with no empty place for the others.');
        self::assertMatchesRegularExpression('~data-season-row="tvdb".*?<td class="pm-seasons__users"><span class="pm-users"><span class="pm-users__app" data-tooltip="Sonarr numbers[^"]*"><span class="pm-users__logo" role="img" aria-label="Sonarr numbers[^"]*"><span class="logo" data-logo="sonarr"~s', $body);
        // ORDER-TAB-NOTES-FOR-513: an app whose order has no row is a link to the series in that app under the table too, as its icon in the Used By column is.
        self::assertStringContainsString('<li class="pm-users-elsewhere__item"><a class="pm-users__app pm-users__app--link" href="http://jellyfin.lab.invalid:8096/web/#/details?id=a1&amp;serverId=b2" target="_blank" rel="noreferrer noopener" data-tooltip="Click to open this series in Jellyfin."><span class="pm-users__logo" role="img" aria-label="Click to open this series in Jellyfin."><span class="logo" data-logo="jellyfin" aria-hidden="true"></span></span></a><span>Jellyfin shows this series in its Story Arc order, the display order the series sets, which this table has no row for.</span></li>', $body);
        self::assertStringNotContainsString('Used in Tabularr', $body);
        self::assertStringContainsString('<td class="pm-seasons__fit is-all">2 of 2</td>', $body);
        // OWNER-MATCHES-ON-DISK: the column says it counts the files on disk an order matches, its tooltip says what a match is, and On Disk's cell says how many episodes are on disk.
        self::assertStringContainsString('<th scope="col" class="pm-seasons__fit" data-tooltip="How many episodes on disk have the same season and episode number in this order">Matches on Disk</th>', $body);
        self::assertStringNotContainsString('Same Number', $body);
        self::assertMatchesRegularExpression('~<bdi>On Disk</bdi></span>.*?</th>\s*<td class="pm-seasons__users"><span class="pm-users"></span></td>\s*<td class="pm-seasons__fit">2 episodes</td>~s', $body, 'On Disk shows no icon.');
        self::assertStringNotContainsString('At the Same Episode Number', $body);
        self::assertStringNotContainsString('(Current)', $body, 'The Plex icon says which order Plex shows, so In Plex says only Offered.');
        self::assertStringContainsString('Plex shows the wrong episode for 2 files.', $body);
        foreach (['<button', 'hx-post', 'hx-get', 'data-action=', 'role="menu"', 'combobox', 'Compare', 'In Use', 'Set in Tabularr', 'Set in Plex', 'Fetch Other Orders', 'Automatic', 'is-card-order', 'is-used'] as $control) {
            self::assertStringNotContainsString($control, $body, 'The tab changes nothing: ' . $control);
        }
    }

    /**
     * The toast of a finished Set Episode Order in Plex asks where the series it set are listed
     * now, naming each series once, and a request that names none is refused.
     */
    /**
     * L3: a Jellyfin server whose orders a sync stored gets its own In Jellyfin column after In
     * Plex, which says whether it offers each order, and on the row of the order the server uses
     * what it shows of the series instead: Not read yet before Tabularr read it, and its count of
     * wrong files once it did, a button to its Set Episode Order on a card and plain text on the
     * Order tab. No order's name opens Set Episode Order, on a card, the Order tab, or anywhere else.
     */
    public function testTheSeasonTableHasAColumnForEachJellyfinServerAndNoNameOpensASet(): void
    {
        $jellyfin = (new EpisodeOrderUser('jellyfin', 'Den <b>', 'Den shows this series.', 1))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 6, 'Jellyfin', [1], true, wishes: [1 => 'library'], connectionKey: 'jellyfin_den');
        $emby = (new EpisodeOrderUser('emby', 'Attic', 'Attic shows this series.', 1))->asServer(EpisodeOrderUser::DISPLAY_ORDER, 7, 'Emby');
        $lines = [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 1, 2 => 1], new EpisodeOrderScore(1, 1, 0, 0, null), true, '', false),
        ];
        $plex = 'Plex: the library\'s default order';
        $row = static fn(string $serverOrder, ?EpisodeServerShows $shows = null): EpisodeOrderReviewRow => new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], $lines, $serverOrder, '', '', true, servers: $shows === null ? [] : [$shows], usedBy: [$jellyfin, $emby]);

        $tab = $this->render('partials/review-matches-seasons.php', ['seasonTable' => $row($plex)->seasonTable(), 'seasonTitleId' => 1, 'seasonInfo' => true]);
        self::assertMatchesRegularExpression('~<th scope="col" class="pm-seasons__plex">In Plex</th>\s*<th scope="col" class="pm-seasons__plex" data-tooltip="Whether Den &lt;b&gt; offers each order under Display order">In Jellyfin</th>\s*<th scope="col">~', $tab, 'Emby has stored no orders, so it has no column yet.');
        self::assertMatchesRegularExpression("~data-season-name=\"TMDB Aired\">.*?<td class=\"pm-seasons__plex\"></td>\\s*<td class=\"pm-seasons__plex\">Not\u{a0}read\u{a0}yet</td>~s", $tab, 'Jellyfin says what it shows on the row of the order it uses, which Tabularr has not read yet.');
        self::assertMatchesRegularExpression('~data-season-name="TMDB Seasons">.*?<td class="pm-seasons__plex">Offered</td>\s*<td class="pm-seasons__plex">Not offered</td>~s', $tab);
        self::assertStringNotContainsString('In Emby', $tab);

        $shows = new EpisodeServerShows(6, 'Den <b>', 'jellyfin', 2, 1, 0, false, 'Jellyfin');
        $read = $this->render('partials/review-matches-seasons.php', ['seasonTable' => $row($plex, $shows)->seasonTable(), 'seasonTitleId' => 1, 'seasonInfo' => true]);
        self::assertMatchesRegularExpression("~data-season-name=\"TMDB Aired\">.*?<td class=\"pm-seasons__plex\"><span class=\"pm-reach__wrong\">1\u{a0}wrong</span></td>~s", $read, 'The Order tab counts the wrong files and opens nothing.');
        $picked = $this->render('partials/review-matches-seasons.php', ['seasonTable' => $row($plex, $shows)->seasonTable(), 'seasonTitleId' => 1, 'seasonPicks' => true]);
        self::assertStringContainsString('<button type="button" id="server-shows-cell-1-jellyfin_den" class="btn btn--link btn--inline" hx-get="/partials/title/1/server-shows-wrong?connection=jellyfin_den" hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Shows the files Jellyfin shows wrong, and what puts them right." data-server-shows><span class="pm-reach__wrong">' . "1\u{a0}wrong</span></button>", $picked, 'A card\'s count opens the dialog of the files the server shows wrong, under an id that stays when the cell is drawn again, so closing the dialog gives the focus back to it (569 5).');

        // A series' order is changed only on its card, by clicking an order's name and choosing a panel's action, so no order's name opens Set Episode Order.
        foreach ([['seasonInfo' => true], ['seasonPicks' => true], []] as $mode) {
            foreach (['', $plex] as $serverOrder) {
                $html = $this->render('partials/review-matches-seasons.php', ['seasonTable' => $row($serverOrder)->seasonTable(), 'seasonTitleId' => 1] + $mode);
                self::assertStringNotContainsString('set-episode-order.open-dialog', $html);
                self::assertStringNotContainsString('data-set-order-wish', $html);
            }
        }
    }

    public function testListedSaysWhereTheSeriesAreListedNow(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->expects(self::once())->method('listedNow')->with([7, 12])->willReturn(Result::successWithString('They are listed under Matched and Set in Plex now.'));
        $controller = $this->controller($orders);

        $answer = $controller->listed(new Request('GET', '/ui/episode-orders/listed', ['titles' => '7,12,7,x']));

        self::assertSame(200, $answer->getStatusCode());
        self::assertSame(['sentence' => 'They are listed under Matched and Set in Plex now.'], \App\Core\Utils\Json::decodeArrayOrEmpty($answer->getBody())['data'] ?? null);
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

    /**
     * OWNER-ORDER-MARKS-LAG-SET: while Tabularr fetches the episodes of the order a person set, the
     * Order tab shows the spinner in Tabularr's place on that order's row and draws itself again when
     * a task ends, and a tab that waits for nothing does not.
     */
    public function testTheOrderTabDrawsItselfAgainWhenATaskEndsWhileItWaits(): void
    {
        $waiting = self::card();
        $waiting = new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], $waiting->lines, $waiting->serverOrder, '', '', true, tmdbService: 'themoviedb', tmdbId: '7', usedBy: [
            new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr fetches the episodes of this series in TMDB Seasons (your choice), and numbers the series by that order once the fetch has finished.', 0, EpisodeOrderUser::WAITING),
        ]);
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturnOnConsecutiveCalls(
            Result::successWithNullableObject($waiting, EpisodeOrderReviewRow::class, ''),
            Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''),
        );
        $controller = $this->controller($orders);

        $tab = $controller->tab($this->get())->getBody();
        self::assertStringContainsString('<div class="eo-block" id="episode-orders-1" data-episode-orders-tab="1" hx-get="/partials/title/1/episode-orders" hx-target="this" hx-disinherit="hx-target" hx-trigger="task-run-ended from:body" hx-swap="outerHTML" data-live-morph>', $tab);
        self::assertMatchesRegularExpression('~<tr data-season-row="best"[^>]*>.*?<span class="pm-users__app" data-tooltip="Tabularr fetches the episodes of this series in TMDB Seasons \(your choice\)[^"]*"><span class="pm-users__logo pm-users__logo--waiting" role="img" aria-label="[^"]*" data-order-waiting><i class="[^"]*fa-spin spinner"~s', $tab, 'The spinner stands in Tabularr\'s place on the chosen order\'s row.');

        self::assertStringContainsString('<div class="eo-block" id="episode-orders-1" data-episode-orders-tab="1">', $controller->tab($this->get())->getBody(), 'A tab that waits for nothing draws itself again for nothing.');
    }

    /**
     * EPISODE-MATCHING-CARD-FOLLOWS-A-RENAME: the card and the Order tab name each run of the series that
     * has not ended, from the row alone, so a redraw keeps the line. The tab follows the end of those
     * runs and of the servers' reads, and a server that says Updating is left out of its warning.
     */
    public function testTheCardAndTheTabNameTheRunsOfTheSeriesAndFollowThemToTheirEnd(): void
    {
        $shows = new EpisodeServerShows(2, 'Plex', 'plex', 3, 1, 0, typeLabel: 'Plex')->withRenamed('at 10:42 AM');
        $row = self::card(servers: [$shows])->withRuns([new \App\Web\Presenters\SeriesRun(41, 'Rename Files in Media Manager', false), new \App\Web\Presenters\SeriesRun(42, 'Join Video Parts', true)]);
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject($row, EpisodeOrderReviewRow::class, ''));

        $card = $this->render('partials/review-matches-order-card.php', ['row' => $row]);
        self::assertMatchesRegularExpression('~<div class="pm-reach__status" data-card-runs><div [^>]*data-card-run="41">.*?is running for this series\..*?</div><div [^>]*data-card-run="42">.*?is queued for this series\.</span></div></div>~s', $card);
        self::assertStringContainsString('data-reads-waiting', $card);
        self::assertStringContainsString('<div class="pm-reach__status" data-card-runs></div>', $this->render('partials/review-matches-order-card.php', ['row' => self::card()]));

        $tab = $this->controller($orders)->tab($this->get())->getBody();
        self::assertStringContainsString('<div class="eo-block" id="episode-orders-1" data-episode-orders-tab="1" data-live-morph>', $tab);
        self::assertStringContainsString('data-card-run="41"', $tab);
    }

    /**
     * The tab warns of the next episode without a button, and the series' card on Episode Matching
     * warns of it with Hide for This Series, which draws the card again without it.
     */
    public function testTheNextEpisodeIsHiddenFromTheCardAndTheTabOnlyWarnsOfIt(): void
    {
        $warned = self::card(nextEpisode: new NextEpisode('S02E13 <b>', '2026-12-05', NextEpisodeFit::Other, 'S03E01', 'TMDB Aired'));
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturnOnConsecutiveCalls(
            Result::successWithNullableObject($warned, EpisodeOrderReviewRow::class, ''),
            Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''),
        );
        $next = $this->createMock(NextEpisodeWarning::class);
        $next->expects(self::once())->method('hide')->with(1)->willReturn(Result::successWithInt(1));
        $controller = $this->controller($orders, next: $next);

        $tab = $controller->tab($this->get())->getBody();
        self::assertStringContainsString('The next episode airs', $tab);
        self::assertStringContainsString('as S02E13 &lt;b&gt;. TMDB Aired has it at S03E01.', $tab, 'Plex shows the series in TMDB Seasons, so it numbers the episode by that order and the sentence does not name it (round 2 item 7).');
        self::assertStringNotContainsString('next-episode/hide', $tab);

        $card = $this->render('partials/review-matches-order-card.php', ['row' => $warned]);
        self::assertMatchesRegularExpression('~<div class="pm-next-episode">.*?as S02E13 &lt;b&gt;\..*?<button[^>]*hx-post="/ui/title/1/next-episode/hide"[^>]*hx-target="closest \[data-match-target\]"[^>]*>.*?Hide for This Series</button>~s', $card);

        // OWNER-ORDER-CARD-STAYS-AFTER-ACTION: the card is drawn again in its place, open on the order it was open on.
        $hidden = $controller->hideNextEpisode($this->post(['card_order' => 'themoviedb|aired:']))->getBody();
        self::assertStringContainsString('<article id="episode-card-1" class="card card--sm pm-row pm-row--episodes" data-live-morph data-match-target data-match-title="1" data-episode-card hx-vals="{&quot;card_order&quot;:&quot;themoviedb|aired:&quot;,&quot;view_group&quot;:&quot;&quot;}">', $hidden, 'The card draws itself again, open on its order.');
        self::assertStringContainsString('data-card-panels', $hidden);
        self::assertStringNotContainsString('pm-next-episode', $hidden);
        self::assertStringContainsString('data-done-notice="The warning of the next episode is hidden for this series."', $hidden);
    }

    /**
     * A card whose files are named for other episodes than the ones Sonarr has them under warns of
     * that above its table, in the same words, with the reason in the warning's tooltip and Rename in
     * Sonarr beside it, which opens the dialog of the names Sonarr would give those files. It names no
     * order. A card with none has no warning.
     */
    public function testTheCardWarnsOfFilesNamedForOtherEpisodesThanSonarrsWithRenameInSonarrBesideIt(): void
    {
        $card = $this->render('partials/review-matches-order-card.php', ['row' => self::card(namedOtherwise: 12)]);
        $one = $this->render('partials/review-matches-order-card.php', ['row' => self::card(namedOtherwise: 1)]);

        self::assertMatchesRegularExpression('~<div class="pm-named-otherwise" data-named-otherwise>\s*<div class="inline-status inline-status--sm inline-status--warning" data-tooltip="Sonarr names a file when it imports it and never renames it on its own, so a file name is out of date after TVDB renames or reorders its episodes\. Rename in Sonarr gives each file the file name Sonarr gives its episode now\."[^>]*>.*?12 files are named for other episodes than the ones Sonarr has them under\.</span></div>\s*<button type="button" class="btn btn--sm" data-row-action="rename-in-manager" hx-get="/partials/title/1/rename-in-sonarr"\s+hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Shows the file names Sonarr would give the files named for other episodes">Rename in Sonarr…</button>\s*<button type="button" class="btn btn--sm" data-row-action="reorder-files" hx-get="/partials/title/1/reorder-files"\s+hx-target="#task-log-modal-anchor" hx-swap="innerHTML"[^>]*>Reorder Files…</button>\s*</div>~s', $card);
        self::assertStringNotContainsString('compare-named', $card, 'The warning has no Compare Episodes beside it.');
        self::assertStringNotContainsString('fit=named', $card);
        self::assertSame(1, substr_count($card, 'Compare Episodes</button>'), 'The card has one Compare Episodes, next to Hide.');
        self::assertStringNotContainsString('wrong episode', $card, 'Nothing on the card says Sonarr may have a file under the wrong episode.');
        self::assertStringContainsString('1 file is named for another episode than the one Sonarr has it under.', $one);
        self::assertStringNotContainsString('data-named-otherwise', $this->render('partials/review-matches-order-card.php', ['row' => self::card()]));
        self::assertSame(1, substr_count($card, 'Reorder Files…</button>'), 'A series Sonarr manages has the dialog beside Rename in Sonarr alone.');
    }

    /**
     * For a series no media manager manages, Reorder Files stands beside a notice that counts the
     * files named for other episodes than the ones Tabularr has them on, worded like the Sonarr
     * warning, and only while the notice shows. The header keeps only the buttons for every series.
     */
    public function testReorderFilesStandsBesideTheNoticeOfASeriesNoMediaManagerManages(): void
    {
        $named = $this->render('partials/review-matches-order-card.php', ['row' => self::card()->withNamedInTabularr(12)]);
        $none = $this->render('partials/review-matches-order-card.php', ['row' => self::card()]);

        self::assertMatchesRegularExpression('~<div class="pm-named-otherwise" data-named-in-tabularr>\s*<div class="inline-status inline-status--sm inline-status--warning" data-tooltip="[^"]+"[^>]*>.*?12 files are named for other episodes than the ones Tabularr has them on\.</span></div>\s*<button type="button" class="btn btn--sm" data-row-action="reorder-files" hx-get="/partials/title/1/reorder-files"\s+hx-target="#task-log-modal-anchor" hx-swap="innerHTML"[^>]*>Reorder Files…</button>\s*</div>~s', $named);
        self::assertSame(1, substr_count($named, 'Reorder Files…</button>'));
        self::assertDoesNotMatchRegularExpression('~<div class="pm-row-actions">(?:(?!</div>).)*Reorder Files~s', $named, 'The header holds no Reorder Files.');
        self::assertStringNotContainsString('Reorder Files…', $none, 'With no file named for another episode, the card has no Reorder Files.');
        self::assertStringNotContainsString('data-named-in-tabularr', $none);
    }

    /**
     * The Sonarr panel under the order Sonarr numbers the series by offers Open in Sonarr alone,
     * because the warning above the table opens Rename in Sonarr, and a panel never repeats it.
     */
    public function testTheSonarrPanelOffersOpenInSonarrAndLeavesRenameInSonarrToTheWarning(): void
    {
        $card = $this->render('partials/review-matches-order-card.php', ['row' => self::card(namedOtherwise: 12, sonarrUrl: 'http://sonarr.local/series/star-harbor'), 'cardOrder' => 'thetvdb|aired:']);

        self::assertMatchesRegularExpression('~<li class="pm-reach__panel is-action" data-reach="manager">.*?<a class="btn btn--sm" href="http://sonarr\.local/series/star-harbor" target="_blank" rel="noreferrer noopener" data-tooltip="Opens this series in Sonarr"><i[^>]*></i> Open in Sonarr</a>\s*</div>\s*</div>\s*</li>~s', $card);
        self::assertSame(1, substr_count($card, 'Rename in Sonarr…'), 'Only the warning above the table opens Rename in Sonarr.');
        self::assertDoesNotMatchRegularExpression('~data-reach="manager".*?rename-in-sonarr~s', $card);
    }

    /**
     * LAW rule 5 of the Episode Matching card: a click on an order's name changes only that order's
     * row and the panels below the table. Everything above the table, the label, the title and its
     * line, the callout, the warning with its Rename in Sonarr, and Compare Episodes, is the same
     * whichever order the card is open on, and Compare Episodes opens on no order and its tooltip
     * names none.
     */
    public function testNothingAboveTheTableFollowsTheClickedOrder(): void
    {
        $failure = 'TMDB did not answer for the Story Arc order, so Tabularr could not count it.';
        $row = self::card(failures: [$failure], namedOtherwise: 12);
        $above = function (string $order) use ($row): string {
            $html = $this->render('partials/review-matches-order-card.php', ['row' => $row, 'cardOrder' => $order]);
            $from = strpos($html, '<header');
            $to = strpos($html, '<table class="pm-seasons');
            self::assertNotFalse($from);
            self::assertNotFalse($to);

            return substr($html, $from, $to - $from);
        };
        $closed = $above('');

        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--sm" data-row-action="compare" hx-get="/partials/title/1/episode-compare"\s+hx-target="#task-log-modal-anchor" hx-swap="innerHTML" data-tooltip="Shows each file of this series with the episode Tabularr matched it to, in the order you choose">~', $closed);
        foreach (['themoviedb|alternate:g1', 'themoviedb|aired:', 'thetvdb|aired:'] as $order) {
            self::assertSame($closed, $above($order), 'Nothing above the table follows a click on ' . $order);
        }
        self::assertDoesNotMatchRegularExpression('~episode-compare\?~', $closed, 'Compare Episodes names no order.');
    }

    /**
     * A series' card lists each file whose name holds no episode number with its path inside the
     * series' folder, the whole path in its tooltip, and the sentence that says to rename it, and a
     * card with none lists nothing.
     */
    public function testTheCardListsEachFileWithoutAnEpisodeNumberAndSaysToRenameIt(): void
    {
        $row = self::card(group: EpisodeOrderGroup::Fits, withoutEpisodeNumber: ['/tv/Star Harbor/Season 01/The Lonely <Pride>.mkv']);
        $card = $this->render('partials/review-matches-order-card.php', ['row' => $row]);

        self::assertMatchesRegularExpression('~<h3 class="pm-section-head">Files Without an Episode Number</h3>\s*<ul class="pm-unnumbered" data-files-without-episode-number>\s*<li class="pm-unnumbered__file">.*?<span data-tooltip="/tv/Star Harbor/Season 01/The Lonely &lt;Pride&gt;\.mkv"><bdi>Season 01/The Lonely &lt;Pride&gt;\.mkv</bdi></span>.*?<p class="pm-unnumbered__why">Its file name has no episode number\. Rename it with its season and episode, such as S01E03\.</p>~s', $card);
        self::assertStringNotContainsString('data-files-without-episode-number', $this->render('partials/review-matches-order-card.php', ['row' => self::card(group: EpisodeOrderGroup::Fits)]));
    }

    /**
     * OWNER-ORDER-NAMES-WEIGHT: every order's name inside a sentence is an element of its own, so it
     * is drawn at a medium weight and does not blend into the words around it: the card's callout
     * where it names the closest order, the panels of the order it is open on, and the Order tab's line under its standing.
     * A card whose order matches every file names it in no sentence, because its table shows it.
     * EpisodeOrderReviewRowTest holds Write .plexmatch Files to the same.
     */
    public function testEachOrderNamedInASentenceIsItsOwnElement(): void
    {
        $lines = static fn(EpisodeOrderScore $score): array => [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Absolute from <Aired>', 'absolute:', [1 => 2], $score, false, EpisodeOrderLine::NOT_OFFERED, true),
            (new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 1, 2 => 1], new EpisodeOrderScore(1, 1, 0, 0, null), true, EpisodeOrderLine::OFFERED, false))->withInPlexNow(EpisodeOrderLine::PLEX_CURRENT),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], null, true),
        ];
        $row = self::card(lines: $lines(new EpisodeOrderScore(2, 0, 0, 0, null)));
        $name = '<span class="order-name">TMDB Absolute from &lt;Aired&gt;</span>';
        $card = $this->render('partials/review-matches-order-card.php', ['row' => $row]);

        self::assertStringNotContainsString($name, $card, 'The card names the order that matches every file in no sentence, because its table shows it.');
        self::assertStringNotContainsString('files at the same episode number,', str_replace('&nbsp;', ' ', $card));
        self::assertStringNotContainsString('<span class="order-name"><span', $card, 'A name is escaped once.');

        $closest = $this->render('partials/review-matches-order-card.php', ['row' => self::card(group: EpisodeOrderGroup::Needs, lines: $lines(new EpisodeOrderScore(1, 1, 0, 0, null)))]);
        self::assertStringContainsString('In&nbsp;the closest, ' . $name . ', 1&nbsp;episode is at another number.', $closest, 'The callout names the closest order as an element of its own.');
        self::assertStringNotContainsString('<span class="order-name"><span', $closest, 'A name is escaped once.');

        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject($row, EpisodeOrderReviewRow::class, ''));
        self::assertStringContainsString('<p class="eo-detail">' . $name . ' matches every episode</p>', $this->controller($orders)->tab($this->get())->getBody());
    }

    /**
     * A TheTVDB order Plex lists says Not updated in the In Plex column, with a tooltip that
     * names the last day Plex got data from TheTVDB in the date format of Settings, as the card's does.
     */
    public function testTheInPlexColumnNamesTheLastDayOfTheTvdbsOrdersInTheDateFormat(): void
    {
        $lines = [
            (new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons <i>', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true))->withInPlexNow(EpisodeOrderLine::PLEX_CURRENT),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], null, true, EpisodeOrderLine::OFFERED),
        ];
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(lines: $lines), EpisodeOrderReviewRow::class, ''));

        $body = $this->controller($orders)->tab($this->get())->getBody();

        self::assertStringContainsString('>' . EpisodeOrderLine::NOT_UPDATED . '</td>', $body);
        self::assertStringContainsString('2026-12-03', $body);
        self::assertStringNotContainsString('December 3', $body);
    }

    /**
     * The tab's one button opens the No Match page that lists the series, with the series found by
     * its TMDB ID, else its TVDB ID: Episode: No Match on the series' half while it waits there, else
     * Media Server: No Match on the half that lists the series while a media server shows one of its
     * files wrong, and nothing while the series needs nothing there. Orders that could not be fetched
     * say why.
     */
    public function testTheTabsOneButtonOpensTheNoMatchPageThatListsTheSeries(): void
    {
        $tab = function (EpisodeOrderReviewRow $row, string $wrongNotice = '', string $half = ''): string {
            $orders = self::createStub(EpisodeOrderReview::class);
            $orders->method('rowFor')->willReturn(Result::successWithNullableObject($row, EpisodeOrderReviewRow::class, ''));
            $orders->method('serverGroups')->willReturn(Result::successWithArray($half === '' ? [] : [1 => $half]));
            $wrong = self::createStub(WrongEpisodeReview::class);
            $wrong->method('noticeFor')->willReturn(Result::successWithString($wrongNotice));

            return $this->controller($orders, $wrong)->tab($this->get())->getBody();
        };
        $plex = 'Plex shows the wrong episode for 2 files.';

        self::assertMatchesRegularExpression('~<a class="btn btn--sm" href="/metadata-matches/episodes\?view=orders&amp;group=switch&amp;q=tmdb-7"[^>]*>Open Episode: No Match</a>~', $tab(self::card()));
        self::assertMatchesRegularExpression('~href="/metadata-matches/episodes\?view=orders&amp;group=needs&amp;q=tvdb-81189"[^>]*>Open Episode: No Match</a>~', $tab(self::card(group: EpisodeOrderGroup::Needs, tmdbId: '', tvdbId: '81189')));
        self::assertMatchesRegularExpression('~href="/metadata-matches/episodes\?view=orders&amp;group=switch&amp;q=tmdb-7"[^>]*>Open Episode: No Match</a>~', $tab(self::card(), $plex, 'switch'), 'A series that waits under Episode Matching is set there first.');
        self::assertMatchesRegularExpression('~href="/metadata-matches/servers\?view=wrong&amp;group=switch&amp;q=tmdb-7"[^>]*>Open Media Server: No Match</a>~', $tab(self::card(group: EpisodeOrderGroup::Fits), $plex, 'switch'));
        self::assertMatchesRegularExpression('~href="/metadata-matches/servers\?view=wrong&amp;group=needs&amp;q=tmdb-7"[^>]*>Open Media Server: No Match</a>~', $tab(self::card(group: EpisodeOrderGroup::NotOnTmdb), $plex, 'needs'));
        self::assertMatchesRegularExpression('~href="/metadata-matches/servers\?view=wrong&amp;group=needs&amp;title=1"[^>]*>Open Media Server: No Match</a>~', $tab(self::card(group: EpisodeOrderGroup::Fits, tmdbId: ''), $plex, 'needs'), 'A series with no ID is named by its title id.');
        self::assertStringNotContainsString('btn btn--sm', $tab(self::card(group: EpisodeOrderGroup::Fits)), 'A series that needs nothing there has no button.');
        self::assertStringContainsString('TMDB Seasons could not be fetched: TMDB answered 500.', $tab(self::card(failures: ['TMDB Seasons could not be fetched: TMDB answered 500.'])));
    }

    /**
     * A title with no episode files and a series with no order compared yet each get a sentence, and
     * a series no Plex shows has no In Plex column and no line about Plex, because the Used By column
     * already says which order each media server that holds it shows.
     */
    public function testTheTabSaysWhyItShowsNoOrderAndNothingOfPlexWherePlexHoldsNone(): void
    {
        $tab = function (?EpisodeOrderReviewRow $row): string {
            $orders = self::createStub(EpisodeOrderReview::class);
            $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
            $orders->method('rowFor')->willReturn(Result::successWithNullableObject($row, EpisodeOrderReviewRow::class, ''));

            return $this->controller($orders)->tab($this->get())->getBody();
        };

        self::assertStringContainsString('Episode orders are shown for a series with episode files, and this title has none.', $tab(null));
        $uncompared = $tab(self::card(lines: []));
        self::assertStringContainsString('No episode order has been compared with the files of this series yet.', $uncompared);
        self::assertStringNotContainsString('<table', $uncompared);
        $noPlex = $tab(self::card(serverOrder: ''));
        self::assertStringNotContainsString('No Plex server', $noPlex);
        self::assertStringNotContainsString('pm-seasons__plex', $noPlex);
        self::assertStringContainsString('pm-seasons__plex', $tab(self::card()), 'A series Plex holds has the In Plex column.');
    }

    /**
     * Compare Episodes and Choose Episodes on a card open on no order, whichever order the card is open
     * on: a press inherits the card's `card_order` from its `hx-vals`, and neither dialog reads it, so
     * both wait for the person to choose an order.
     */
    public function testCompareEpisodesAndChooseEpisodesOpenOnNoOrderWhicheverOrderTheCardIsOpenOn(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->expects(self::exactly(4))->method('compare')->with(1, '', '')->willReturn(Result::successWithArray(self::compared()));

        foreach (['themoviedb|aired:', 'thetvdb|dvd:'] as $cardOrder) {
            self::assertSame(200, $this->controller($orders)->compare($this->get(['card_order' => $cardOrder, 'view_group' => 'needs']))->getStatusCode());
            self::assertSame(200, $this->controller($orders)->choose($this->get(['card_order' => $cardOrder, 'view_group' => 'needs', 'entries' => '5']))->getStatusCode());
        }
    }

    /**
     * Choose Episodes, which the dialog of the files a media server shows wrong opens, offers a list
     * for each file, and Compare Episodes, on the same order, offers none, because it compares only.
     */
    public function testChooseEpisodesEscapesNamesAndOffersChoicesAndCompareEpisodesOffersNone(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->expects(self::exactly(2))->method('compare')->with(1, 'themoviedb', 'alternate:g1')->willReturn(Result::successWithArray(self::compared()));

        $compared = $this->controller($orders)->compare($this->get(['pick' => 'themoviedb|alternate:g1']))->getBody();
        self::assertStringContainsString('&lt;b&gt;Salt', $compared);
        self::assertStringNotContainsString('eo-choice', $compared);
        self::assertStringNotContainsString('episode-compare.change', $compared);
        self::assertStringContainsString('id="episode-compare-modal"', $compared);

        $response = $this->controller($orders)->choose($this->get(['service' => 'themoviedb', 'order' => 'alternate:g1']));
        self::assertStringContainsString('id="choose-episodes-modal"', $response->getBody());
        self::assertStringContainsString('>Choose Episodes</h2>', $response->getBody());

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('&lt;b&gt;Salt', $response->getBody());
        self::assertStringNotContainsString('<b>Salt', $response->getBody());
        self::assertSame(2, substr_count($response->getBody(), 'eo-choice'));
        self::assertSame(1, substr_count($response->getBody(), 'data-action="episode-compare.change"'), 'A sure match shows its list when it is asked for.');
        self::assertStringContainsString('<div id="eo-free" hidden data-episodes=', $response->getBody());
        self::assertStringContainsString('&quot;group&quot;:&quot;Held by Another File&quot;', $response->getBody());
        self::assertStringNotContainsString('<select', $response->getBody(), 'The lists are the combo box Tabularr draws, not a list the browser draws.');
        self::assertStringContainsString('id="episode-compare-status" role="alert"', $response->getBody());
    }

    /**
     * Compare Episodes changes no order, so the footer, its presenters, the paths of the controller
     * that set an order from it or drew its footer again, Set Episode Order's way back to it, and the
     * script's Set are gone, and no view or script can reach them.
     */
    public function testNothingSetsAnOrderFromCompareEpisodes(): void
    {
        $root = dirname(__DIR__, 4);
        $source = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
        foreach (['src/Web/Presenters/EpisodeCompareFooter.php', 'src/Web/Presenters/EpisodeCompareServer.php', 'src/Web/Views/partials/episode-compare-footer.php'] as $gone) {
            self::assertFileDoesNotExist($root . '/' . $gone);
        }
        self::assertStringNotContainsString('function useInCompare(', $source('src/Web/Controllers/EpisodeOrderController.php'));
        self::assertStringNotContainsString('function compareFooter(', $source('src/Web/Controllers/EpisodeOrderController.php'));
        self::assertStringNotContainsString("'compare'", $source('src/Web/Controllers/EpisodeOrderController.php'), 'No request from Compare Episodes is told apart.');
        self::assertStringNotContainsString('data-set-order-to-compare', $source('src/Web/Views/partials/set-episode-order/dialog.php'));
        self::assertStringNotContainsString('data-set-order-why', $source('src/Web/Views/partials/set-episode-order/dialog.php'));
        self::assertStringNotContainsString('to-compare', $source('web/assets/js/app/set-episode-order.js'));
        self::assertStringNotContainsString('set-in-server', $source('web/assets/js/app/episode-compare.js'));
        self::assertStringNotContainsString('service=', $source('src/Web/Views/partials/task-monitor-series.php'), 'The Task Monitor opens Compare Episodes on no order too.');
    }

    /**
     * Every Compare Episodes opens the same way: with no order asked for, it asks for none, and the
     * dialog has no footer and closes from its header, because Compare Episodes changes no order.
     */
    public function testCompareEpisodesOpensOnNoOrderWithNoFooter(): void
    {
        $blank = ['title' => 'Series 1', 'service' => '', 'provider' => '', 'value' => '', 'lines' => [self::line()], 'rows' => [], 'free' => [], 'held' => [], 'answered' => false];
        $orders = self::createMock(EpisodeOrderReview::class);
        $orders->expects(self::once())->method('compare')->with(1, '', '')->willReturn(Result::successWithArray($blank));

        $body = $this->controller($orders)->compare($this->get())->getBody();

        self::assertStringContainsString('role="dialog"', $body);
        self::assertStringNotContainsString('<table', $body, 'No file shows until an order is chosen.');
        self::assertStringNotContainsString('modal-footer', $body, 'A dialog that only shows something closes from its header.');
        self::assertStringContainsString('data-action="modal.remove"', $body);
        foreach (['Set in Tabularr', 'Set in Plex', 'Set in Jellyfin', 'Set in Emby', 'undo-use', 'use-order', 'set-in-server'] as $gone) {
            self::assertStringNotContainsString($gone, $body, 'Compare Episodes changes no order: ' . $gone);
        }
    }

    /**
     * Set in Tabularr is pressed only on a card, so a request that says it came from Compare
     * Episodes draws the card like any other and never a footer of Compare Episodes.
     */
    public function testSetInTabularrAnswersOnlyWithTheCard(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $orders->method('compare')->willReturn(Result::successWithArray(self::compared()));
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('auto'));
        $choices->method('choose')->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')));
        $choices->method('undoUse')->willReturn(Result::successWithString('Undone.'));
        $controller = $this->controller($orders, choices: $choices);

        foreach ([$controller->useOrder($this->post(['from' => 'compare', 'service' => 'themoviedb', 'order' => 'aired:'])), $controller->undoUse($this->post(['from' => 'compare', 'service' => 'themoviedb', 'order' => 'auto']))] as $answer) {
            self::assertStringNotContainsString('episode-compare-footer', $answer->getBody());
            self::assertStringContainsString('id="episode-card-1"', $answer->getBody());
        }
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

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG item 6: Hide on a card of Episode Matching draws the card
     * again in its own place, in its new state with Unhide, saying where the series now belongs, and
     * the counts of the list follow at once. The card leaves the view only when the page is loaded
     * again, so every other card, the scroll, and the focus stay as they were.
     */
    public function testHidingOnReviewMatchesDrawsTheCardAgainSayingWhereTheSeriesMoved(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('setHidden')->willReturn(Result::successWithString('Hidden. It stays under Hidden until you unhide it.', '', LogLevel::Info));
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(EpisodeOrderGroup::Hidden), EpisodeOrderReviewRow::class, ''));
        $controller = $this->controller($orders);

        $row = $controller->hide($this->post(['from' => 'review', 'card_order' => '', 'view_group' => 'switch']));
        self::assertSame(ProviderMatchController::CHANGED_EVENT, $row->getHeaders()['HX-Trigger'] ?? null, 'The counts of the list follow at once.');
        $body = str_replace('&nbsp;', ' ', $row->getBody());
        self::assertStringContainsString('<article id="episode-card-1" class="card card--sm pm-row pm-row--episodes" data-live-morph data-match-target data-match-title="1" data-episode-card', $body, 'The card is drawn again in place, patched rather than replaced.');
        self::assertStringContainsString('data-done-notice="Hidden. It stays under Hidden until you unhide it."', $body);
        self::assertStringContainsString('>Unhide</button>', $body);
        self::assertStringContainsString('This series now belongs in Episode: Hidden, and it moves there when the page is loaded again.', $body);
    }

    /** A card drawn again in the view of its own group says nothing of a move. */
    public function testACardInTheViewOfItsOwnGroupSaysNothingOfAMove(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $controller = $this->controller($orders);
        $view = static fn(string $group): string => $controller->cardView(new Request('GET', '/partials/title/1/episode-order-card', ['card_order' => '', 'view_group' => $group], [], [], ['id' => '1']))->getBody();

        self::assertStringNotContainsString('data-card-moved', $view('switch'));
        self::assertStringContainsString('hx-vals="{&quot;card_order&quot;:&quot;&quot;,&quot;view_group&quot;:&quot;switch&quot;}"', $view('switch'), 'The card carries its view\'s group into every request sent from it.');
        self::assertStringContainsString('data-card-moved', $view('needs'));
        self::assertStringContainsString('This series now belongs in Episode: No Match (Wrong Order), and it moves there when the page is loaded again.', str_replace('&nbsp;', ' ', $view('needs')), 'A card that moved between the halves names its half as the Set Episode Order message does.');
        self::assertStringNotContainsString('data-card-moved', $view('chosen'), 'A view of what was set lists series of every group.');
        self::assertStringNotContainsString('data-card-moved', $view(''));
    }

    /**
     * Fetch Other Orders stands on the series' card on Episode Matching while the other orders of
     * TMDB or TVDB were never fetched or one failed, never on the Order tab, asks both providers,
     * and draws the card again with what the fetch did.
     */
    public function testTmdbsOrdersAreFetchedFromTheCardOnlyWhenAskedFor(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(canFetchOrders: true), EpisodeOrderReviewRow::class, ''));
        $orders->expects(self::once())->method('fetchOrders')->willReturn(Result::dependencyFailure('TMDB did not answer.'));
        $controller = $this->controller($orders);

        self::assertStringNotContainsString('/episode-orders/fetch', $controller->tab($this->get())->getBody());
        self::assertMatchesRegularExpression('~<div class="pm-row-actions">.*?<button[^>]*hx-post="/ui/title/1/episode-orders/fetch"[^>]*data-tooltip="Asks TMDB and TVDB for every other episode order of this series and counts your files in each"[^>]*>.*?Fetch Other Orders</button>~s', $this->render('partials/review-matches-order-card.php', ['row' => self::card(canFetchOrders: true)]));
        self::assertStringNotContainsString('/episode-orders/fetch', $this->render('partials/review-matches-order-card.php', ['row' => self::card()]));
        $fetched = $controller->fetchOrders($this->post([]))->getBody();
        self::assertStringContainsString('data-match-title="1" data-episode-card hx-vals="{&quot;card_order&quot;:&quot;&quot;,&quot;view_group&quot;:&quot;&quot;}">', $fetched, 'A closed card stays closed.');
        self::assertStringContainsString('data-done-notice="TMDB did not answer." data-done-tone="error"', $fetched);
    }

    /**
     * Hide for This Series draws the card again in the half of the page it stands in, so a card of
     * Media Server: No Match keeps the half's name over its title and the Hide that hides the files the
     * media servers show wrong, and a card of Episode: No Match still says where its series now belongs.
     */
    public function testHideForThisSeriesKeepsTheHalfTheCardStandsIn(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([1 => 'switch']));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(EpisodeOrderGroup::Needs), EpisodeOrderReviewRow::class, ''));
        $next = self::createStub(NextEpisodeWarning::class);
        $next->method('hide')->willReturn(Result::successWithInt(1));
        $controller = $this->controller($orders, next: $next);

        $server = $controller->hideNextEpisode($this->post(['card_order' => '', 'view_group' => 'server-switch']))->getBody();
        self::assertStringContainsString('/ui/title/1/wrong-episodes/hide', $server, 'The card keeps the Hide of Media Server: No Match.');
        self::assertStringNotContainsString('/episode-orders/hide', $server);
        self::assertStringContainsString('>Wrong Order</p>', $server, 'The card keeps the name of its half over its title.');
        self::assertStringContainsString('&quot;view_group&quot;:&quot;server-switch&quot;', $server, 'The card carries its half into every later request.');

        $episode = str_replace('&nbsp;', ' ', $controller->hideNextEpisode($this->post(['card_order' => '', 'view_group' => 'switch']))->getBody());
        self::assertStringContainsString('&quot;view_group&quot;:&quot;switch&quot;', $episode);
        self::assertStringContainsString('This series now belongs in Episode: No Match (No Perfect Match), and it moves there when the page is loaded again.', $episode);
    }

    /**
     * A card of Media Server: No Match drawn again after the page loaded says where its series stands
     * now among the halves of the page, from the halves the page lists from, while its name over the
     * title and its Hide stay those of the half it stands in until the page is loaded again.
     */
    public function testACardOfMediaServerNoMatchSaysWhereItsSeriesNowBelongs(): void
    {
        /** @param array<int, string> $halves The half of Media Server: No Match each series is in, by the series' ID. */
        $view = function (array $halves): string {
            $orders = self::createStub(EpisodeOrderReview::class);
            $orders->method('serverGroups')->willReturn(Result::successWithArray($halves));
            $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));

            return str_replace('&nbsp;', ' ', $this->controller($orders)->cardView(new Request('GET', '/partials/title/1/episode-order-card', ['card_order' => '', 'view_group' => 'server-switch'], [], [], ['id' => '1']))->getBody());
        };

        $same = $view([1 => 'switch']);
        self::assertStringNotContainsString('data-card-moved', $same, 'A series still in the half of its card says nothing of a move.');
        $moved = $view([1 => 'needs', 2 => 'switch']);
        self::assertStringContainsString('This series now belongs in Media Server: No Match (No Perfect Match), and it moves there when the page is loaded again.', $moved);
        self::assertStringContainsString('>Wrong Order</p>', $moved, 'The card keeps the name of the half it stands in.');
        self::assertStringContainsString('/ui/title/1/wrong-episodes/hide', $moved);
        $gone = $view([2 => 'needs']);
        self::assertStringContainsString('This series is no longer listed in Media Server: No Match, and it leaves the page when the page is loaded again.', $gone);
        self::assertStringContainsString('/ui/title/1/wrong-episodes/hide', $gone);
    }

    /**
     * Hide on a card of Media Server: No Match hides every file of the series a media server shows
     * wrong and answers with nothing, after which the page draws itself again in place without the card.
     */
    public function testHideOnACardOfMediaServerNoMatchHidesTheSeriesWrongFiles(): void
    {
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->expects(self::once())->method('hide')->with(1)->willReturn(Result::successWithString('Hidden.'));

        $response = $this->controller(null, $wrong)->hideTitle($this->post(['from' => 'review', 'view_group' => 'server-switch']));

        self::assertSame(['', ProviderMatchController::CHANGED_EVENT . ', ' . ProviderMatchesNotifier::REFILL_EVENT, 'none'], [$response->getBody(), $response->getHeaders()['HX-Trigger'] ?? null, $response->getHeaders()['HX-Reswap'] ?? null]);
    }

    /** Unhide on Hidden takes the file's row away there and tells every open page, so Hidden's count and the view the file returns to follow it. */
    public function testAnUnhiddenFileTakesItsRowAwayFromHidden(): void
    {
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->expects(self::once())->method('unhide')->with(1)->willReturn(Result::successWithString('Unhidden.'));

        $response = $this->controller(null, $wrong)->unhideFile($this->post([]));

        self::assertSame(['', ProviderMatchController::CHANGED_EVENT . ', ' . ProviderMatchesNotifier::REFILL_EVENT, 'none'], [$response->getBody(), $response->getHeaders()['HX-Trigger'] ?? null, $response->getHeaders()['HX-Reswap'] ?? null]);
    }

    /** Hiding a series from its group or its wrong files tells every open page, so their counts follow it as the tab that hid it does. */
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
        $controller->hideTitle($this->post([]));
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
     * The Aired columns of the side by side list are days, written as the It Dates It column of the
     * Media Server CSV writes its days, whatever time of the day the source stored with them.
     */
    public function testTheSideBySideListWritesItsAiredDaysAsDays(): void
    {
        $compared = self::compared();
        $compared['rows'] = [new EpisodeCompareRow(5, 'S01E01', 'The Amber Gate', '2024-01-01 00:00:00', 'S01E01', 'The Amber Gate', '2024-01-02T00:00:00Z', EpisodeMatchState::Sure, [], EpisodeOrderFit::Same, [], 'auto')];
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('compare')->willReturn(Result::successWithArray($compared));

        $lines = explode("\n", trim(str_replace(["\r", "\u{FEFF}"], '', $this->controller($orders)->exportCompare($this->get(['service' => 'themoviedb', 'order' => 'aired:']))->getBody())));

        self::assertSame('Series 1,S01E01,The Amber Gate,2024-01-01,S01E01,The Amber Gate,2024-01-02,Sure,,Same Episode Number', $lines[1] ?? '');
    }

    /**
     * A copy's row in the CSV file names the copy by its whole file name, because a CSV file has no
     * tooltip and the title the copy goes by on the page does not tell it from the episode's own file.
     */
    public function testTheSideBySideListNamesACopyByItsWholeFileName(): void
    {
        $compared = self::compared();
        $episode = new EpisodeCompareRow(5, 'S01E01', 'The Amber Gate', '', 'S01E01', 'The Amber Gate', '', EpisodeMatchState::Sure, [], EpisodeOrderFit::Same, [], 'auto');
        $compared['rows'] = [$episode, $episode->asCopy('Series 1 - S01E01 - The Amber Gate [720p].mkv', false)];
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('compare')->willReturn(Result::successWithArray($compared));

        $lines = explode("\n", trim(str_replace(["\r", "\u{FEFF}"], '', $this->controller($orders)->exportCompare($this->get(['service' => 'themoviedb', 'order' => 'aired:']))->getBody())));

        self::assertSame('Series 1,S01E01,The Amber Gate,,S01E01,The Amber Gate,,Sure,,Same Episode Number', $lines[1] ?? '');
        self::assertSame('Series 1,S01E01,Series 1 - S01E01 - The Amber Gate [720p].mkv,,S01E01,The Amber Gate,,Sure,,Same Episode Number', $lines[2] ?? '');
    }

    /**
     * The CSV file of a half of Media Server: No Match holds the wrong files of the series that half
     * lists, of the kinds that are on, and is named after the area, its No Match page, and the half,
     * as the file of a group of Episode Matching is.
     */
    public function testTheWrongEpisodesCsvHoldsTheFilesOfTheSeriesOfItsHalf(): void
    {
        $halves = [];
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverPage')->willReturnCallback(static function (EpisodeOrderGroup $half, array $kinds, int $limit) use (&$halves): Result {
            $halves[] = [$half, $kinds, $limit];

            return Result::successWithArray(['rows' => $half === EpisodeOrderGroup::Switch ? [self::card(group: EpisodeOrderGroup::Fits)] : [], 'total' => 1]);
        });
        $series = [];
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('kinds')->willReturn([ShownEpisodeKind::Another]);
        $wrong->method('page')->willReturnCallback(static function (array $kinds, int $limit, int $offset, ?int $titleId, ?TitleSearch $search, ?ShownEpisodeSeries $only) use (&$series): Result {
            $series[] = $only;

            return Result::successWithArray([]);
        });

        $switch = $this->controller($orders, $wrong)->exportWrong($this->get(['group' => 'switch']));
        $needs = $this->controller($orders, $wrong)->exportWrong($this->get(['group' => 'needs']));

        self::assertSame([[EpisodeOrderGroup::Switch, [ShownEpisodeKind::Another], -1], [EpisodeOrderGroup::Needs, [ShownEpisodeKind::Another], -1]], $halves);
        self::assertEquals([ShownEpisodeSeries::only([1])], $series, 'A half with no series reads no files.');
        self::assertStringContainsString('attachment; filename="media-server-no-match-wrong-order.csv"', $switch->getHeaders()['Content-Disposition'] ?? '');
        self::assertStringContainsString('attachment; filename="media-server-no-match-no-perfect-match.csv"', $needs->getHeaders()['Content-Disposition'] ?? '');
    }

    /**
     * The CSV file of a group of Episode Matching is named after the group as a page outside the
     * Matches list names it, so a half of Episode: No Match is named after the area, the page, and
     * the half, as the file of a half of Media Server: No Match is.
     */
    public function testTheGroupsCsvIsNamedAfterTheAreaAndTheGroup(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('page')->willReturn(Result::successWithArray([]));
        $named = fn(string $group): string => $this->controller($orders)->exportGroup($this->get(['group' => $group]))->getHeaders()['Content-Disposition'] ?? '';

        self::assertStringContainsString('attachment; filename="episode-no-match-wrong-order.csv"', $named('switch'));
        self::assertStringContainsString('attachment; filename="episode-no-match-no-perfect-match.csv"', $named('needs'));
        self::assertStringContainsString('attachment; filename="episode-matched.csv"', $named('fits'));
        self::assertStringContainsString('attachment; filename="episode-no-episode-number.csv"', $named('unnumbered'));
    }

    /**
     * The CSV file of Media Server: No Match says the half of each row in a Group column, worded as
     * the Episode file's Group column is, and writes every day a server dates an episode in one
     * format, `YYYY-MM-DD`, as the Aired columns of Compare Episodes are, though Jellyfin and Emby
     * store the day's midnight and Plex the day alone. When a file was first shown wrong is a moment,
     * written in the time zone of Settings with its offset, as a library list writes its moments.
     */
    public function testTheWrongEpisodesCsvSaysTheHalfAndWritesOneDateFormat(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverPage')->willReturn(Result::successWithArray(['rows' => [self::card(group: EpisodeOrderGroup::Fits)], 'total' => 1]));
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('kinds')->willReturn([ShownEpisodeKind::Another]);
        $shown = static fn(string $server, string $date): ShownEpisodeRow => new ShownEpisodeRow(1, 1, '24', 2001, 'jellyfin', $server, 3, '1', '77', ShownEpisodeKind::Another, 1, 2, '1:00 a.m.', '2:00 a.m.', $date, '2026-12-11 18:50:47');
        $wrong->method('page')->willReturn(Result::successWithArray([['row' => $shown('Lab Jellyfin', '2016-10-17 00:00:00')], ['row' => $shown('Lab Plex', '2020-07-09')]]));

        $lines = explode("\n", trim(str_replace(["\r", "\u{FEFF}"], '', $this->controller($orders, $wrong)->exportWrong($this->get(['group' => 'switch']))->getBody())));

        self::assertSame('Group,Series,Year,File,File Holds,Media Server,Kind,It Shows,It Dates It,Since', $lines[0]);
        self::assertSame('Wrong Order,24,2001,S01E02,1:00 a.m.,Lab Jellyfin,Shows Another Episode,2:00 a.m.,2016-10-17,2026-12-11 18:50:47 +00:00', $lines[1]);
        self::assertSame('Wrong Order,24,2001,S01E02,1:00 a.m.,Lab Plex,Shows Another Episode,2:00 a.m.,2020-07-09,2026-12-11 18:50:47 +00:00', $lines[2]);
    }

    /** The CSV file of a group holds the series the page shows, so it reads the group with the page's search. */
    public function testTheGroupsCsvKeepsTheSearch(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->expects(self::exactly(2))->method('page')
            ->with(EpisodeOrderGroup::Needs, -1, 0, self::callback(static fn(?TitleSearch $search): bool => in_array($search?->text, ['star', null], true)))
            ->willReturnCallback(static fn(EpisodeOrderGroup $group, int $limit, int $offset, ?TitleSearch $search): Result => Result::successWithArray($search === null ? [] : [new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Needs, [1 => 2], [self::line()], '', '', '', true, null)]));

        $found = $this->controller($orders)->exportGroup($this->get(['group' => 'needs', 'q' => ' star ']))->getBody();
        $whole = $this->controller($orders)->exportGroup($this->get(['group' => 'needs', 'q' => '  ']))->getBody();

        self::assertStringContainsString('Star Harbor', $found);
        self::assertCount(1, explode("
", trim(str_replace("
", '', $whole))), 'A blank search narrows nothing, and this stand-in group is empty without one.');
    }

    /**
     * The CSV file of Media Server: No Match holds the series the page shows, so it reads the half
     * with the page's search and its one series.
     */
    public function testTheWrongEpisodesCsvKeepsTheSearchAndTheSeries(): void
    {
        $orders = $this->createMock(EpisodeOrderReview::class);
        $orders->expects(self::once())->method('serverPage')
            ->with(EpisodeOrderGroup::Needs, [ShownEpisodeKind::Another], -1, 0, self::callback(static fn(?TitleSearch $search): bool => $search?->text === 'zzqx'), 7)
            ->willReturn(Result::successWithArray(['rows' => [], 'total' => 0]));
        $wrong = $this->createMock(WrongEpisodeReview::class);
        $wrong->method('kinds')->willReturn([ShownEpisodeKind::Another]);
        $wrong->expects(self::never())->method('page');

        $response = $this->controller($orders, $wrong)->exportWrong($this->get(['group' => 'needs', 'title' => '7', 'q' => 'zzqx']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame("\u{FEFF}Group,Series,Year,File,File Holds,Media Server,Kind,It Shows,It Dates It,Since", trim(str_replace("\r", '', $response->getBody())), 'A search that matches nothing saves the header alone.');
    }

    public function testTheGroupsCsvSaysWhetherTheNewestEpisodeFits(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $row = static fn(int $id, ?bool $fits): EpisodeOrderReviewRow => new EpisodeOrderReviewRow($id, 'Series ' . $id, 2024, '/tv/' . $id, 'continuing', EpisodeOrderGroup::Needs, [1 => 2], [self::line()], '', '', '', true, $fits);
        $orders->method('page')->willReturn(Result::successWithArray([$row(1, true), $row(2, false), $row(3, null)]));

        $lines = explode("
", str_replace("\r", '', trim($this->controller($orders)->exportGroup($this->get(['group' => 'needs']))->getBody())));

        self::assertStringEndsWith(',Newest Episode at the Same Episode Number', $lines[0]);
        self::assertSame(['Yes', 'No', ''], array_map(static fn(string $line): string => substr($line, (int) strrpos($line, ',') + 1), array_slice($lines, 1)));
    }

    /** Set in Tabularr on a series whose last file goes while it works says what it did in a line, in the error tone when its fetch was not queued. */
    public function testAnOrderSavedWithoutItsFetchIsAnError(): void
    {
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('auto'));
        $panel = static fn(bool $error): EpisodeOrderPanel => new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], $error ? 'Saved, but the refetch could not be queued: Busy.' : 'Saved.', $error);
        $choices->method('choose')->willReturnOnConsecutiveCalls(Result::successWithObject($panel(true)), Result::successWithObject($panel(false)));
        $controller = $this->controller(self::ordersOfASeriesWhoseFilesGo(), choices: $choices);

        $failed = $controller->useOrder($this->post(['from' => 'review', 'service' => 'themoviedb', 'order' => 'aired:']))->getBody();
        self::assertStringContainsString('inline-status--error', $failed);
        self::assertStringContainsString('could not be queued: Busy.', $failed);
        self::assertStringContainsString('inline-status--success', $controller->useOrder($this->post(['from' => 'review', 'service' => 'themoviedb', 'order' => 'aired:']))->getBody());
    }

    /**
     * OWNER-ORDER-CARD-STAYS-AFTER-ACTION: Set in Tabularr on a card open on an order draws the card
     * again in its place, open on the same order, with the Undo in the Tabularr panel where the
     * pressed button stood, the toast beside it, and the Undo naming the order chosen before and the
     * first source Set in Tabularr moved.
     */
    public function testSetInTabularrDrawsTheCardAgainOpenOnItsOrderWithTheUndoInTheTabularrPanel(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $choices = $this->createMock(EpisodeOrderChoices::class);
        $choices->expects(self::exactly(2))->method('chosenValue')->with(1)->willReturn(Result::successWithString('aired:'), Result::successWithString('themoviedb|alternate:g1'));
        $choices->expects(self::once())->method('choose')->with(1, 'themoviedb', 'alternate:g1')
            ->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved. TMDB fetches this series\' episodes again in the background.', undo: 'thetvdb')));
        $body = $this->controller($orders, choices: $choices)->useOrder($this->post(['from' => 'review', 'at' => 'panel', 'service' => 'themoviedb', 'order' => 'alternate:g1', 'card_order' => 'themoviedb|alternate:g1']))->getBody();

        self::assertStringContainsString('data-match-title="1" data-episode-card hx-vals="{&quot;card_order&quot;:&quot;themoviedb|alternate:g1&quot;,&quot;view_group&quot;:&quot;&quot;}"', $body, 'The card stays open on its order.');
        self::assertMatchesRegularExpression('~<tr class="is-card-order" data-season-row="best"~', $body);
        self::assertStringContainsString('hx-post="/ui/title/1/episode-orders/undo-use" hx-vals="{&quot;service&quot;:&quot;themoviedb&quot;,&quot;order&quot;:&quot;aired:&quot;,&quot;first_source&quot;:&quot;thetvdb&quot;,&quot;chosen&quot;:&quot;themoviedb|alternate:g1&quot;,&quot;at&quot;:&quot;panel&quot;,&quot;used_service&quot;:&quot;themoviedb&quot;,&quot;used&quot;:&quot;alternate:g1&quot;}"', $body);
        self::assertMatchesRegularExpression('~data-reach="tabularr">.*?<div class="pm-reach__state">.*?<button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use"[^>]*data-done-notice="Saved\. TMDB fetches this series&#039; episodes again in the background\." data-done-tone="success" data-on-mount="review-matches\.done-toast"~s', $body, 'The Undo and its toast stand in the Tabularr panel.');
        self::assertStringNotContainsString('class="pm-done"', $body, 'No line under the header says what Set in Tabularr did.');
        self::assertSame(1, substr_count($body, 'data-row-action="undo-use"'));
        self::assertStringNotContainsString('Undo First Source', $body);
    }

    /**
     * A card whose order now shows right everywhere still stays open on it after Set in Tabularr,
     * with the Undo in the Tabularr panel, which says Tabularr fetches the episodes in the order.
     */
    public function testSetInTabularrOnACardThatNowShowsRightKeepsItOpenWithItsUndo(): void
    {
        $right = new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Fits, [1 => 2], [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), true, EpisodeOrderLine::OFFERED, true),
        ], 'Plex: the library\'s default order', '', '', true, tmdbService: 'themoviedb', tmdbId: '7', usedBy: [
            new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr fetches the episodes of this series in TMDB Seasons (your choice).', 0, EpisodeOrderUser::WAITING),
        ]);
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject($right, EpisodeOrderReviewRow::class, ''));
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('aired:'));
        $choices->method('choose')->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')));

        $body = $this->controller($orders, choices: $choices)->useOrder($this->post(['from' => 'review', 'at' => 'panel', 'service' => 'themoviedb', 'order' => 'alternate:g1', 'card_order' => 'themoviedb|alternate:g1']))->getBody();

        self::assertStringNotContainsString('class="pm-done"', $body);
        self::assertMatchesRegularExpression('~data-reach="tabularr">.*?<span class="badge" data-order-waiting>.*?data-row-action="undo-use"[^>]*data-done-notice="Saved\."~s', $body, 'The panel works while the fetch runs, and the Undo stands beside it.');
        self::assertStringContainsString('Tabularr fetches the episodes of this series in this order.', html_entity_decode($body, ENT_QUOTES));
        self::assertSame(1, substr_count($body, 'data-row-action="undo-use"'));
    }

    /** Undo chooses the order chosen before and puts the first source back, and the card draws itself again, open on its order, with Set in Tabularr back in the Tabularr panel. */
    public function testUndoOnACardChoosesTheOrderBeforeAndDrawsTheCardAgain(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $choices = $this->createMock(EpisodeOrderChoices::class);
        $choices->expects(self::once())->method('undoUse')->with(1, 'themoviedb', 'aired:', 'thetvdb')
            ->willReturn(Result::successWithString('Undone. Tabularr numbers this series as it did before, and TMDB fetches its episodes again in the background.'));
        $body = $this->controller($orders, choices: $choices)->undoUse($this->post(['service' => 'themoviedb', 'order' => 'aired:', 'first_source' => 'thetvdb', 'at' => 'panel', 'used_service' => 'themoviedb', 'used' => 'alternate:g1', 'card_order' => 'themoviedb|alternate:g1']))->getBody();

        self::assertStringContainsString('data-card-panels', $body, 'The card stays open.');
        self::assertStringNotContainsString('episode-orders/undo-use', $body, 'An Undo is not undone again.');
        self::assertMatchesRegularExpression('~data-reach="tabularr">.*?data-row-action="use-order"[^>]*data-done-notice="Undone\. Tabularr numbers this series as it did before~s', $body, 'What the Undo did is a toast beside Set in Tabularr, which is back in its place.');
    }

    /**
     * A-CARD-IN-AN-OLD-TAB-ACTS-FOR-THE-ORDER-IT-SHOWS: an Undo in a tab left open undoes the Set it stands
     * for and nothing chosen since. Where a second tab set another order, the choice stays, and the card
     * is drawn again with one sentence that says so.
     */
    public function testUndoInAnOldTabLeavesAnOrderChosenSinceAlone(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $vals = ['service' => 'themoviedb', 'order' => 'aired:', 'chosen' => 'themoviedb|alternate:g1', 'at' => 'panel', 'card_order' => 'themoviedb|alternate:g1'];
        $choices = $this->createMock(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('thetvdb|dvd:'));
        $choices->expects(self::never())->method('undoUse');

        $answer = $this->controller($orders, choices: $choices)->undoUse($this->post($vals));
        self::assertStringContainsString('data-done-notice="The order was changed in Tabularr after this card was drawn, so nothing was undone." data-done-tone="error"', $answer->getBody());
        self::assertStringContainsString('data-card-panels', $answer->getBody());

        $unread = $this->createMock(EpisodeOrderChoices::class);
        $unread->method('chosenValue')->willReturn(Result::databaseFailure('database is locked'));
        $unread->expects(self::never())->method('undoUse');
        self::assertStringContainsString('data-done-notice="The order of this series could not be read, so nothing was undone." data-done-tone="error"', $this->controller($orders, choices: $unread)->undoUse($this->post($vals))->getBody());

        $same = $this->createMock(EpisodeOrderChoices::class);
        $same->method('chosenValue')->willReturn(Result::successWithString('themoviedb|alternate:g1'));
        $same->expects(self::once())->method('undoUse')->willReturn(Result::successWithString('Undone.'));
        self::assertStringContainsString('data-done-notice="Undone."', $this->controller($orders, choices: $same)->undoUse($this->post($vals))->getBody());
    }

    /**
     * The card of a series that was merged into another title, or whose files were removed, is still on
     * the page of an old tab. A choice kept on it would say Saved and change nothing a person sees.
     */
    public function testASeriesWithoutFilesKeepsNoChoice(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(null, EpisodeOrderReviewRow::class, 'No series with files.'));
        $choices = $this->createMock(EpisodeOrderChoices::class);
        $choices->expects(self::never())->method('choose');
        $choices->expects(self::never())->method('undoUse');
        $controller = $this->controller($orders, choices: $choices);

        foreach (['changed' => $controller->useOrder($this->post(['service' => 'thetvdb', 'order' => 'dvd:', 'at' => 'panel'])), 'undone' => $controller->undoUse($this->post(['service' => 'thetvdb', 'order' => 'dvd:', 'chosen' => 'thetvdb|aired:']))] as $change => $answer) {
            self::assertStringContainsString('This series holds no files any more, so nothing was ' . $change . '.', $answer->getBody());
            self::assertStringContainsString('<article id="episode-card-1"', $answer->getBody(), 'The card is patched in place, so an answer without its id would stand inside it.');
            self::assertSame(['#episode-card-1', 'outerHTML'], [$answer->getHeaders()['HX-Retarget'] ?? null, $answer->getHeaders()['HX-Reswap'] ?? null]);
        }
    }

    /**
     * A use-order posted to the card without its order draws a closed card, which has no Tabularr
     * panel, so the Undo and its toast stand over the card.
     */
    public function testSetInTabularrOnAClosedCardPutsItsUndoOverTheCard(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('aired:'));
        $choices->method('choose')->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')));
        $body = $this->controller($orders, choices: $choices)->useOrder($this->post(['from' => 'review', 'at' => 'panel', 'service' => 'themoviedb', 'order' => 'alternate:g1']))->getBody();

        self::assertStringNotContainsString('data-card-panels', $body);
        self::assertMatchesRegularExpression('~<div class="pm-done">\s*<button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use"[^>]*data-done-notice="Saved\."~', $body);
        self::assertSame(1, substr_count($body, 'data-row-action="undo-use"'));
    }

    /**
     * A place a request names that the card does not know is not the Tabularr panel, so the Undo
     * and its toast stand over the card, and the unknown name is not carried to the Undo.
     */
    public function testUseFromAnUnknownPlacePutsItsUndoOverTheCard(): void
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(), EpisodeOrderReviewRow::class, ''));
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('aired:'));
        $choices->method('choose')->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')));
        $body = $this->controller($orders, choices: $choices)->useOrder($this->post(['from' => 'review', 'at' => 'elsewhere', 'service' => 'themoviedb', 'order' => 'alternate:g1', 'card_order' => 'themoviedb|alternate:g1']))->getBody();

        self::assertMatchesRegularExpression('~<div class="pm-done">\s*<button type="button" class="btn btn--sm btn--holds-press" data-row-action="undo-use"[^>]*data-done-notice="Saved\."~', $body);
        self::assertSame(1, substr_count($body, 'data-row-action="undo-use"'));
        self::assertStringNotContainsString('&quot;at&quot;:&quot;elsewhere&quot;', $body, 'A place the card does not know is not carried to the Undo.');
    }

    /**
     * OWNER-ORDER-CARD-ONE-ORDER: a card opens closed, with the reason under its title, and no
     * washed row. The card drawn for an order's name is open on it:
     * its row is washed, its name's click closes the card again, and the panels stand under a
     * heading that names it. An order the series no longer has draws a closed card. The reason is
     * what the season table cannot show, such as an order Tabularr could not fetch, and never the
     * order that matches every file, which the table shows.
     */
    public function testACardOpensClosedAndAClickOnAnOrdersNameOpensItOnThatOrder(): void
    {
        $failure = 'TMDB did not answer for the Story Arc order, so Tabularr could not count it.';
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturn(Result::successWithNullableObject(self::card(failures: [$failure]), EpisodeOrderReviewRow::class, ''));
        $controller = $this->controller($orders);
        $view = static fn(string $order): string => $controller->cardView(new Request('GET', '/partials/title/1/episode-order-card', ['card_order' => $order], [], [], ['id' => '1']))->getBody();

        $closed = $view('');
        self::assertStringNotContainsString('is-card-order', $closed);
        self::assertStringNotContainsString('data-card-panels', $closed);
        self::assertMatchesRegularExpression('~data-card-reason><i class="fa-solid fa-circle-info"[^>]*></i>\s*<span>' . preg_quote($failure, '~') . '</span>~', $closed, 'The callout under the title says why the order could not be fetched.');
        self::assertSame(1, substr_count($closed, $failure), 'No line under the table repeats it.');
        self::assertStringNotContainsString('files at the same episode number,', str_replace('&nbsp;', ' ', $closed), 'The callout does not say what the table shows.');
        self::assertStringNotContainsString('pm-finding', $closed, 'No line under the table repeats the reason the callout under the title gives.');
        self::assertMatchesRegularExpression('~<button type="button" class="pm-seasons__label pm-seasons__pick pm-seasons__pick--card" aria-pressed="false" hx-get="/partials/title/1/episode-order-card" hx-vals="\{&quot;card_order&quot;:&quot;themoviedb\|aired:&quot;\}"~', $closed, 'TMDB Aired\'s name opens the card on it.');

        $open = $view('themoviedb|aired:');
        self::assertMatchesRegularExpression('~<tr class="is-card-order" data-season-row="tmdb"~', $open);
        self::assertSame(1, substr_count($open, 'is-card-order'), 'One row is washed.');
        self::assertMatchesRegularExpression('~aria-pressed="true" hx-get="/partials/title/1/episode-order-card" hx-vals="\{&quot;card_order&quot;:&quot;&quot;\}"~', $open, 'The washed name closes the card.');
        self::assertStringContainsString('<h3 class="pm-section-head">What <bdi>TMDB Aired</bdi> Would Do</h3>', $open);
        self::assertStringContainsString('compare" hx-get="/partials/title/1/episode-compare"', $open, 'Compare Episodes opens on no order, whichever order the card is open on.');
        self::assertStringContainsString('data-card-reason', $open, 'A card open on an order keeps the reason under its title.');
        self::assertStringNotContainsString('role="menu"', $open, 'No order has a menu.');
        self::assertStringNotContainsString('What Each Media Server Shows', $open);
        self::assertMatchesRegularExpression('~data-reach="tabularr".*?data-reach="files".*?data-reach="provider"~s', $open, 'Tabularr first, the files on disk, then TMDB.');

        self::assertStringNotContainsString('data-card-panels', $view('themoviedb|gone:'), 'An order the series no longer has draws a closed card.');
    }

    /** A series whose last file goes while Use works has no card to draw, so a line says what Use did. */
    public function testUseOnACardWhoseSeriesHasNoCardNowSaysWhatItDidInALine(): void
    {
        $choices = self::createStub(EpisodeOrderChoices::class);
        $choices->method('chosenValue')->willReturn(Result::successWithString('auto'));
        $choices->method('choose')->willReturn(Result::successWithObject(new EpisodeOrderPanel(1, 'themoviedb', 'TMDB', [], 'auto', [], 'Saved.')));
        $body = $this->controller(self::ordersOfASeriesWhoseFilesGo(), choices: $choices)->useOrder($this->post(['from' => 'review', 'service' => 'themoviedb', 'order' => 'alternate:g1']))->getBody();

        self::assertStringContainsString('Saved.', $body);
        self::assertStringContainsString('<article id="episode-card-1"', $body);
        self::assertStringNotContainsString('pm-seasons', $body);
    }

    /** The series has its card when a press begins and none when the press draws it again. */
    private static function ordersOfASeriesWhoseFilesGo(): EpisodeOrderReview
    {
        $reads = 0;
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
        $orders->method('rowFor')->willReturnCallback(static function () use (&$reads): Result {
            return Result::successWithNullableObject($reads++ % 2 === 0 ? self::card() : null, EpisodeOrderReviewRow::class, '');
        });

        return $orders;
    }

    /** A series ready to switch whose best order Plex offers, as a card draws it. */
    /**
     * @param list<EpisodeOrderLine>|null $lines The orders, or null for TMDB Seasons, which fits and Plex shows, TMDB Aired in use, and TheTVDB's Aired.
     * @param list<string> $failures
     * @param list<string> $withoutEpisodeNumber
     * @param list<EpisodeServerShows> $servers
     */
    private static function card(EpisodeOrderGroup $group = EpisodeOrderGroup::Switch, string $tmdbId = '7', string $tvdbId = '', ?array $lines = null, string $serverOrder = 'Plex: the library\'s default order', array $failures = [], bool $canFetchOrders = false, ?NextEpisode $nextEpisode = null, array $withoutEpisodeNumber = [], int $namedOtherwise = 0, string $sonarrUrl = '', array $servers = []): EpisodeOrderReviewRow
    {
        return new EpisodeOrderReviewRow(1, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', $group, [1 => 2], $lines ?? [
            (new EpisodeOrderLine('themoviedb', 'TMDB', 'Seasons <i>', 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true))->withInPlexNow(EpisodeOrderLine::PLEX_CURRENT),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 1, 2 => 1], new EpisodeOrderScore(1, 1, 0, 0, null), true, EpisodeOrderLine::OFFERED, false),
            new EpisodeOrderLine('thetvdb', 'TVDB', 'Aired', 'aired:', [1 => 2], null, true),
        ], $serverOrder, '', '', true, orderFailures: $failures, tmdbService: 'themoviedb', tmdbId: $tmdbId, tvdbId: $tvdbId, orderSource: 'matches Sonarr', canFetchOrders: $canFetchOrders, nextEpisode: $nextEpisode, nextEpisodeServers: ['Plex'], withoutEpisodeNumber: $withoutEpisodeNumber, usedBy: [
            new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by TMDB Aired (matches Sonarr).', 1),
            new EpisodeOrderUser('sonarr', 'Sonarr', 'Sonarr numbers the files of this series in TVDB Aired, the episode order the series has in Sonarr.', 2, typeLabel: 'Sonarr', url: $sonarrUrl, opens: $sonarrUrl === '' ? '' : 'Sonarr'),
            (new EpisodeOrderUser('jellyfin', 'Jellyfin', 'Jellyfin shows this series in its Story Arc order, the display order the series sets, which this table has no row for.', null))->withLink('http://jellyfin.lab.invalid:8096/web/#/details?id=a1&serverId=b2', 'Jellyfin'),
            new EpisodeOrderUser('plex', 'Plex', 'Plex shows this series in TMDB Seasons <i>, the order the series is set to.', 0),
        ], namedOtherwise: $namedOtherwise, toRename: $namedOtherwise, servers: $servers);
    }

    /** @param array<string, mixed> $vars */
    private function render(string $view, array $vars): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, $vars);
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
            $orders->method('serverGroups')->willReturn(Result::successWithArray([]));
            $orders->method('rowFor')->willReturn(Result::successWithNullableObject(null, EpisodeOrderReviewRow::class, ''));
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
            new \App\Web\Services\EpisodeOrderCards(
                $orders,
                $this->keptReads(),
                new \App\Web\Services\EpisodeRenameOnCard(self::createConfiguredStub(\App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner::class, [
                    'plan' => Result::successWithObject(new \App\MetadataProvider\EpisodeRename\SeriesRenamePlan(1, 'Series', '/tv/Series', 'Aired', null)),
                ]), new ResultHandler($logger)),
                $wrong,
                new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
                new ResultHandler($logger),
            ),
        );
    }

    /** The kept reads of Set Episode Order, which hold nothing here, so each card is drawn from its row alone. */
    private function keptReads(): \App\Web\Services\SetEpisodeOrderPreview
    {
        $kept = self::createStub(\App\Web\Services\SetEpisodeOrderPreview::class);
        $kept->method('withKeptReads')->willReturnArgument(0);

        return $kept;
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
            'answered' => false,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Presenters\OrderPreview;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** One series of the Set Episode Order in Plex dialog, and the names its texts send a person to. */
final class SetEpisodeOrderSeriesViewTest extends TestCase
{
    /**
     * When Plex does not offer the order that fits best, the dialog sends the person to the place
     * where Tabularr can still follow that order, under the name that place has on the page, which
     * is the Episode Matching area of Metadata Matches. Episode Orders was the area's name before.
     */
    public function testAnOrderPlexDoesNotOfferPointsAtTheEpisodesAreaOfReviewMatches(): void
    {
        $preview = new OrderPreview(7, 'Show', [], null, '', null, best: 'TMDB DVD Order');

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
            'preview'    => $preview,
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);
        // The callout keeps its first words on one line with no-break spaces, which read as spaces here.
        $text = trim((string) preg_replace('~\s+~u', ' ', str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5))));

        self::assertStringContainsString(
            'TMDB DVD Order has every episode at its own episode number, but Plex does not offer it.',
            $text,
        );
        self::assertStringNotContainsString('Episode Orders', $text);
    }

    /**
     * The callout over a series whose TMDB orders Plex has not listed yet, and the tooltip of Look
     * for New Orders, name the provider TMDB, as Settings and the Episode Orders block of a title
     * do. "The Movie Database" stays only where Plex names one of its orders.
     */
    public function testTheCalloutAndLookForNewOrdersNameTmdb(): void
    {
        $show = new ServerShow('900', 'plex://show/1', 'Show', 2002, '2', 'TV Shows', 'tmdbAiring', [new ShowOrder('tmdbAiring', 'The Movie Database (Aired)')], 'tmdbAiring', null, 4);
        $preview = new OrderPreview(7, 'Show', [$show], null, '', null, groupsMissing: true, readAt: 1_700_000_000);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
            'preview'       => $preview,
            'mode'          => SetEpisodeOrderController::SET,
            'connection'    => 'plex_main',
            'allowed'       => true,
            'now'           => 1_700_000_000,
            'dateFormatter' => null,
        ]);
        $text = trim((string) preg_replace('~\s+~u', ' ', str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5))));

        self::assertStringContainsString('Plex lists only TMDB\'s aired order for this series.', $text);
        self::assertStringContainsString('data-tooltip="Asks Plex for a metadata refresh of this series, which lists TMDB&#039;s other orders."', $html, 'What Refresh in Plex does is its tooltip.');
        self::assertStringContainsString('data-tooltip="Fetches the series\' orders from TMDB and TVDB again and asks Plex for a metadata refresh of the series."', $html);
        preg_match_all('~<div class="callout-body">.*?</div>|data-tooltip="[^"]*"~s', $html, $named);
        self::assertStringNotContainsString('The Movie Database', implode("\n", $named[0]));
    }

    /**
     * Order Now in the strip over one series names the order a show matched to nothing follows by
     * the name a card gives it, with the library's default under it, because Plex lists no order for
     * such a show, and the lab's dialog showed Plex's key `tmdbAiring` there.
     */
    public function testOrderNowNamesAnOrderPlexDoesNotListAsTheCardNamesIt(): void
    {
        $show = new ServerShow('900', 'tv.plex.agents.none://1', 'Some Show', 2015, '2', 'TV Shows', '', [], 'tmdbAiring', null, 47);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
            'preview'    => new OrderPreview(7, 'Some Show', [$show], null, 'Plex no longer lists this order.', null),
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        preg_match('~<div class="so-plan__cell so-plan__now">(.*?)</div>~s', $html, $now);
        self::assertSame('Order Now TMDB Aired The library\'s default', trim(html_entity_decode((string) preg_replace('~\s+~', ' ', strip_tags($now[1] ?? '')), ENT_QUOTES | ENT_HTML5)));
        self::assertStringNotContainsString('tmdbAiring<', $html);
    }

    /**
     * A series in two libraries shows one library's episodes at a time, chosen in the toolbar, so
     * each filter counts the episodes of that library, and carries the count of every library for
     * the switch. Counting both gave "All 46" over a list of 23.
     */
    public function testEachFilterCountsTheEpisodesOfTheLibraryShown(): void
    {
        $series = new ServerShow('900', 'plex://show/5d9c', 'Firefly', 2002, '1', 'TV Shows', '', [new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')], 'tmdbAiring', null, 3);
        $fourK = new ServerShow('901', 'plex://show/5d9c', 'Firefly', 2002, '2', 'TV Shows 4K', '', [new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')], 'tmdbAiring', null, 1);
        $plan = new EpisodeOrderPlan(7, [$series, $fourK], 'tvdbDvd', [
            '900' => [self::episode('1', 'Serenity', 'Serenity'), self::episode('2', 'The Train Job', 'Bushwhacked'), self::episode('3', 'Bushwhacked', 'The Train Job')],
            '901' => [self::episode('11', 'Serenity', 'Serenity')],
        ]);
        $preview = new OrderPreview(7, 'Firefly', $plan->shows, 'tvdbDvd', '', $plan);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
            'preview'    => $preview,
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        self::assertSame(
            ['' => ['3', '{"900":3,"901":1}'], 'change' => ['2', '{"900":2,"901":0}'], 'wrong' => ['2', '{"900":2,"901":0}'], 'mix' => ['0', '{"900":0,"901":0}']],
            self::filterCounts($html),
        );
    }

    /** K2: Emby's Absolute on files of several seasons is warned of before it is set, and Jellyfin's is not. */
    public function testEmbysAbsoluteOnFilesOfSeveralSeasonsIsWarnedOfInTheDialog(): void
    {
        $html = static function (string $server): string {
            $show = new ServerShow('s1', 's1', 'Firefly', 2002, 'lib', 'Series', '', [new ShowOrder('', 'Aired', 'aired', tvdb: 'aired'), new ShowOrder('Absolute', 'Absolute', tvdb: 'absolute')], '', null, 2, numbersByFile: true);
            $second = self::episode('12', 'Bushwhacked', 'Out of Gas');
            $second = new PlannedEpisode(new ServerEpisode('12', 2, 1, $second->now->guid, $second->now->title, null, []), $second->held, $second->then, ['12']);
            $plan = new EpisodeOrderPlan(7, [$show], 'Absolute', ['s1' => [self::episode('1', 'Serenity', 'The Train Job'), $second]]);

            return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
                'preview'    => new OrderPreview(7, 'Firefly', $plan->shows, 'Absolute', '', $plan, server: $server),
                'mode'       => SetEpisodeOrderController::SET,
                'connection' => 'emby_attic',
                'allowed'    => true,
            ]);
        };

        self::assertStringContainsString('In Absolute, Emby moves the watched marks of later seasons to other files', $html('Emby'));
        self::assertStringNotContainsString('keeps a watched mark on the episode number', $html('Jellyfin'));
    }

    /**
     * Jellyfin and Emby number each file by its name, so a file whose number the provider's order
     * lists no episode at is one Tabularr cannot place, and the dialog says so over the list rather
     * than that the file leaves the order (lab guest 1159, 2026-12-11, 19-2 in TVDB's DVD order).
     */
    public function testTheDialogSaysWhereTabularrCannotTellWhereAFileGoes(): void
    {
        $show = new ServerShow('j1', 'j1', '19-2', 2014, 'lib', 'Series', '', [new ShowOrder('', 'Aired', 'aired', tvdb: 'aired'), new ShowOrder('dvd', 'DVD', tvdb: 'dvd')], '', null, 2, numbersByFile: true);
        $listed = self::episode('1', 'Partners', 'Partners');
        $unlisted = new PlannedEpisode(new ServerEpisode('2', 1, 2, 'tvdb://2', 'Swimming', null, ['tvdb' => ['2']]), new HeldEpisode('Swimming', ['Swimming'], ['2014-01-22'], ['tvdb' => ['2']], provedIds: ['tvdb' => ['2']]), null, ['2'], true);
        $plan = new EpisodeOrderPlan(7, [$show], 'dvd', ['j1' => [$listed, $unlisted]], 'TVDB');

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
            'preview'    => new OrderPreview(7, '19-2 (2014)', $plan->shows, 'dvd', '', $plan, server: 'Jellyfin'),
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'jellyfin_den',
            'allowed'    => true,
        ]);

        self::assertStringContainsString("Tabularr cannot tell where 1&nbsp;file goes in TVDB&#039;s DVD order, because TVDB lists no episode for it in that order.", $html);
        self::assertStringNotContainsString('unmatched', $html, 'The file is not said to leave the order.');
    }

    /**
     * Set Episode Order changes an order and does nothing else, so on the order the server shows the
     * series in now it lists nothing, because Set Order has nothing to do there, and it marks no file
     * the server shows wrong. Those files have a dialog of their own, which a card's count opens.
     */
    public function testTheOrderShownNowListsNothingToSet(): void
    {
        $show = new ServerShow('900', 'plex://show/5d9c', 'Firefly', 2002, '1', 'TV Shows', 'tmdbAiring', [new ShowOrder('tmdbAiring', 'The Movie Database (Aired)'), new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')], 'tmdbAiring', null, 4);
        $plan = new EpisodeOrderPlan(7, [$show], 'tmdbAiring', ['900' => [
            self::shown('1', 'Serenity', 'Serenity'),
            self::shown('2', 'Bushwhacked', 'The Train Job'),
            self::shown('3', 'The Train Job', 'Bushwhacked'),
            self::shown('4', 'Shindig', null),
        ]]);

        $html = self::series(new OrderPreview(7, 'Firefly', [$show], 'tmdbAiring', '', $plan), 'plex_main');

        self::assertStringNotContainsString('<table', $html, 'Nothing changes, so no list of episodes stands.');
        self::assertStringNotContainsString('Shown as Wrong', $html);
        self::assertStringNotContainsString('Shown As', $html);
        self::assertStringNotContainsString('is-warning', $html);
        self::assertStringNotContainsString('data-set-order-now', $html);
    }

    /** The New Order menu lists each order by its name alone, with no tag and no note about the files the server shows wrong. */
    public function testTheNewOrderMenuListsTheOrdersByTheirNamesAlone(): void
    {
        $show = new ServerShow('s1', 's1', 'Firefly', 2002, 'lib', 'Series', '', [new ShowOrder('', 'Aired', 'aired', tvdb: 'aired'), new ShowOrder('dvd', 'DVD', 'dvd', tvdb: 'dvd')], '', null, 2, numbersByFile: true);
        $plan = new EpisodeOrderPlan(7, [$show], '', ['s1' => [self::shown('1', 'Serenity', 'Serenity'), self::shown('2', 'Bushwhacked', 'The Train Job')]]);

        $html = self::series(new OrderPreview(7, 'Firefly', [$show], '', '', $plan, server: 'Jellyfin'), 'jellyfin_den');

        self::assertStringNotContainsString('&quot;badge&quot;', $html);
        self::assertStringNotContainsString('&quot;note&quot;', $html);
    }

    /**
     * The dialog starts no Tabularr task and gives no step to take in the server, because a task is
     * started from the panels of a card and what a server shows wrong has a dialog of its own.
     */
    public function testTheDialogOffersNoTaskAndNoStepInTheServer(): void
    {
        $show = new ServerShow('900', 'plex://show/5d9c', 'Firefly', 2002, '1', 'TV Shows', 'tmdbAiring', [new ShowOrder('tmdbAiring', 'The Movie Database (Aired)'), new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')], 'tmdbAiring', null, 2);
        $plan = new EpisodeOrderPlan(7, [$show], 'tvdbDvd', ['900' => [self::shown('2', 'Bushwhacked', 'The Train Job'), self::shown('3', 'The Train Job', 'Bushwhacked')]]);

        $html = self::series(new OrderPreview(7, 'Firefly', [$show], 'tvdbDvd', '', $plan), 'plex_main');

        self::assertStringContainsString('<th>Plex Will Show</th>', $html, 'Another order lists what the change does.');
        self::assertStringNotContainsString('/episode-panels/', $html);
        self::assertStringNotContainsString('data-set-order-task', $html);
        self::assertStringNotContainsString('data-set-order-in-filter', $html);
        self::assertStringNotContainsString('Fix Match', $html);
    }

    /** The series of the Set dialog, drawn on a media server that allows setting orders. */
    private static function series(OrderPreview $preview, string $connection): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
            'preview'    => $preview,
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => $connection,
            'serverName' => 'Server',
            'allowed'    => true,
        ]);
    }

    /** An order chosen that is not the one shown now keeps the list of what the change does, and marks no row. */
    public function testAnotherOrderKeepsTheListOfWhatTheChangeDoes(): void
    {
        $show = new ServerShow('900', 'plex://show/5d9c', 'Firefly', 2002, '1', 'TV Shows', 'tmdbAiring', [new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')], 'tmdbAiring', null, 4);
        $plan = new EpisodeOrderPlan(7, [$show], 'tvdbDvd', ['900' => [self::shown('2', 'Bushwhacked', 'The Train Job')]]);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
            'preview'    => new OrderPreview(7, 'Firefly', [$show], 'tvdbDvd', '', $plan),
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        self::assertStringNotContainsString('data-set-order-now', $html);
        self::assertStringNotContainsString('is-warning', $html);
        self::assertStringContainsString('<th>Plex Will Show</th>', $html);
    }

    /**
     * An order Tabularr stores can list an episode without a name, as the lab's TheTVDB DVD order of
     * 2 Broke Girls does. The episode is still known, so its Will Show cell names it by its number
     * rather than staying blank beside a result that says it becomes right.
     */
    public function testAnEpisodeTheNewOrderListsWithoutANameIsShownByItsNumber(): void
    {
        $show = new ServerShow('900', 'plex://show/5d9c', 'Firefly', 2002, '1', 'TV Shows', 'tmdbAiring', [new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')], 'tmdbAiring', null, 4);
        $nameless = new PlannedEpisode(
            new ServerEpisode('2', 1, 2, 'plex://Bushwhacked', 'Bushwhacked', '2002-09-20', ['tmdb' => ['Bushwhacked']]),
            new HeldEpisode('The Train Job', ['The Train Job'], ['2002-09-20'], ['tmdb' => ['The Train Job']], provedIds: ['tmdb' => ['The Train Job']]),
            new ServerEpisode('', 1, 3, 'tvdb://555', '', '2002-12-20', ['tvdb' => ['555']]),
            ['2'],
        );
        $plan = new EpisodeOrderPlan(7, [$show], 'tvdbDvd', ['900' => [$nameless]]);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
            'preview'    => new OrderPreview(7, 'Firefly', [$show], 'tvdbDvd', '', $plan),
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        self::assertMatchesRegularExpression('~<td data-so-label="Plex Will Show"[^>]*><bdi>S01E03</bdi></td>~', $html);
    }

    /**
     * On Jellyfin or Emby, which number each file by its name, a file whose number the provider's
     * order lists no episode at may still be shown right from another source of the server, so its
     * Will Show cell says "Not known", as its result does, and never "Not matched".
     */
    public function testAFileTheProvidersOrderDoesNotListWillShowNotKnown(): void
    {
        $show = new ServerShow('j1', 'j1', 'Firefly', 2002, 'lib', 'Series', '', [new ShowOrder('', 'Aired'), new ShowOrder('dvd', 'DVD')], '', null, 1, numbersByFile: true);
        $unlisted = new PlannedEpisode(
            new ServerEpisode('j2', 1, 2, 'tmdb://2', 'Bushwhacked', '2002-09-20', ['tmdb' => ['2']]),
            new HeldEpisode('Bushwhacked', ['Bushwhacked'], ['2002-09-20'], ['tmdb' => ['2']], provedIds: ['tmdb' => ['2']]),
            null,
            ['j2'],
            byFile: true,
        );
        $plan = new EpisodeOrderPlan(7, [$show], 'dvd', ['j1' => [$unlisted]]);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/set-episode-order/series.php', [
            'preview'    => new OrderPreview(7, 'Firefly', [$show], 'dvd', '', $plan, server: 'Jellyfin'),
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'jellyfin_den',
            'allowed'    => true,
        ]);

        self::assertMatchesRegularExpression('~<td data-so-label="Jellyfin Will Show"[^>]*><bdi>Not known</bdi></td>~', $html);
        self::assertStringNotContainsString('Not matched', $html);
    }

    /**
     * The count each filter button shows and the counts it carries, by the filter.
     *
     * @return array<string, array{string, string}>
     */
    private static function filterCounts(string $html): array
    {
        preg_match_all('~data-action="set-episode-order\.episodes" data-set-order-filter="([a-z]*)">[^<]*<span class="segmented-control__count" data-set-order-counts="([^"]*)">([^<]*)</span>~', $html, $matches, PREG_SET_ORDER);
        $out = [];
        foreach ($matches as [, $filter, $counts, $shown]) {
            $out[$filter] = [$shown, html_entity_decode($counts, ENT_QUOTES | ENT_HTML5)];
        }

        return $out;
    }

    /**
     * A file at its number in the order the server shows now, holding `$holds`, which the server
     * shows as `$shows`, aired on another day where the two names differ, or as no episode for null.
     */
    private static function shown(string $id, string $holds, ?string $shows): PlannedEpisode
    {
        $number = (int) $id % 10;
        $server = new ServerEpisode($id, 1, $number, $shows === null ? '' : 'plex://' . $shows, $shows ?? '', $shows === $holds ? '2002-09-20' : '2002-12-20', $shows === null ? [] : ['tmdb' => [$shows]]);

        return new PlannedEpisode($server, new HeldEpisode($holds, [$holds], ['2002-09-20'], ['tmdb' => [$holds]], provedIds: ['tmdb' => [$holds]]), $server, [$id]);
    }

    /** A file at its number now, which the new order shows as another episode, aired on another day, where the two names differ. */
    private static function episode(string $id, string $now, string $then): PlannedEpisode
    {
        $number = (int) $id % 10;

        return new PlannedEpisode(
            new ServerEpisode($id, 1, $number, 'plex://' . $now, $now, '2002-09-20', ['tmdb' => [$now]]),
            new HeldEpisode($now, [$now], ['2002-09-20'], ['tmdb' => [$now]], provedIds: ['tmdb' => [$now]]),
            new ServerEpisode('', 1, $number, 'plex://' . $then, $then, $then === $now ? '2002-09-20' : '2002-12-20', ['tmdb' => [$then]]),
            [$id],
        );
    }
}

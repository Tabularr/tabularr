<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Presenters\OrderPreview;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;
use Tests\Support\Web\ComboHosts;

/**
 * The Set Episode Order in Plex dialog for several series in its two steps: step one chooses each
 * series' order, an arrow opens one series' episodes in place of the list, and step two confirms
 * only the checked series.
 */
final class SetEpisodeOrderStepsViewTest extends TestCase
{
    /**
     * Step one heads its columns Series, Order Now, New Order, and Result, with Review's column
     * named for a screen reader only, and the dialog holds the pane of one series' page and the pane
     * of step two beside the list.
     */
    public function testTheListHasItsColumnsAndTheTwoOtherPanes(): void
    {
        $html = self::render('partials/set-episode-order/several.php', [
            'mode'       => SetEpisodeOrderController::SET,
            'targets'    => [new OrderTarget(7, 'Firefly', ['900']), new OrderTarget(8, 'Bleach', ['901'])],
            'wish'       => 'best',
            'kept'       => [],
            'checked'    => [],
            'pageSize'   => 20,
            'page'       => 1,
            'serverType' => 'Plex',
        ]);

        preg_match('~<thead>(.*?)</thead>~s', $html, $head);
        self::assertSame(['Series', 'Order Now', 'New Order', 'Result', 'Review'], array_values(array_filter(array_map(
            static fn(string $cell): string => trim(strip_tags($cell)),
            preg_split('~</th>~', $head[1] ?? '') ?: [],
        ))));
        self::assertStringContainsString('data-set-order-on="choose"', $html);
        self::assertStringContainsString('data-set-order-on="confirm" hidden', $html);
        self::assertStringContainsString('data-set-order-on="detail" data-set-order-detail hidden', $html);
        self::assertStringContainsString('data-set-order-confirm-rows', $html);
        self::assertMatchesRegularExpression('~data-action="set-episode-order\.back"[^>]*>[^<]*All Series~', $html);
    }

    /** The button that reads the page's series again names the server the dialog is for, and its tooltip too. */
    public function testReadAgainNamesTheServerTheDialogIsFor(): void
    {
        $html = self::render('partials/set-episode-order/several.php', [
            'mode'       => SetEpisodeOrderController::SET,
            'targets'    => [new OrderTarget(7, 'Firefly', ['900']), new OrderTarget(8, 'Bleach', ['901'])],
            'wish'       => 'best',
            'kept'       => [],
            'checked'    => [],
            'pageSize'   => 20,
            'page'       => 1,
            'serverType' => 'Emby',
        ]);

        self::assertMatchesRegularExpression('~data-action="set-episode-order\.read-again" data-tooltip="Reads every series on this page from Emby again, whether or not it changed\.">.*?Read Again from Emby</button>~', $html);
        self::assertStringNotContainsString('Plex', $html);
    }

    /**
     * Review stays in its place but is off for a series Plex shows in the new order already, with
     * the reason in its tooltip, because there is nothing to review or set.
     */
    public function testReviewIsOffForASeriesPlexShowsInTheNewOrderAlready(): void
    {
        $series = new ServerShow('900', 'plex://show/5d9c', 'Firefly', 2002, '1', 'TV Shows', 'tmdbProduction', [new ShowOrder('tmdbProduction', 'The Movie Database (Production Seasons)')], '', null, 3);
        $plan = new EpisodeOrderPlan(7, [$series], 'tmdbProduction', ['900' => [self::episode('2', 'The Train Job', 'The Train Job')]]);
        $preview = new OrderPreview(7, 'Firefly', $plan->shows, 'tmdbProduction', '', $plan);

        $html = self::render('partials/set-episode-order/row.php', [
            'preview'    => $preview,
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        self::assertStringContainsString('<button type="button" class="btn btn--sm so-review__btn" data-action="set-episode-order.open-series" disabled data-tooltip="Plex shows this series in this order already.">Review', $html);
    }

    /**
     * The dialog for several starts by choosing one series at a time, with Review hidden until a
     * series' page is open, and Choose Several in the toolbar shows the boxes.
     */
    public function testTheDialogForSeveralStartsWithOneSeriesAtATime(): void
    {
        $html = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/set-episode-order/dialog.php');
        $several = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/set-episode-order/several.php');

        self::assertStringContainsString("<?= \$several ? 'data-set-order-pick=\"one\"' : '' ?>", $html);
        self::assertStringContainsString('data-set-order-review data-set-order-on="choose detail" hidden disabled>Review</button>', $html);
        self::assertStringContainsString("'Choose Several', small: true, extra: 'so-pick'", $several);
        self::assertStringContainsString('data-set-order-on-pick="several"', $several);
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS 3: the dialog's root names the server's type, which every
     * sentence of its script that names a server reads.
     */
    public function testTheDialogsRootNamesTheServerForItsScript(): void
    {
        $html = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/set-episode-order/dialog.php');

        self::assertStringContainsString('data-set-order-server="<?= ViewEscape::escape($serverType) ?>"', $html);
    }

    /**
     * Review at the end of a row opens the series' page in place of the list, so the row carries no
     * hidden row of episodes. What step two shows of the series rides along in a template, and the
     * name of its new order breaks only before its parenthesis.
     */
    public function testARowOpensItsPageByReviewAndCarriesWhatStepTwoShows(): void
    {
        $series = new ServerShow('900', 'plex://show/5d9c', 'Firefly', 2002, '1', 'TV Shows', '', [new ShowOrder('tmdbProduction', 'The Movie Database (Production Seasons)')], 'tmdbAiring', null, 3);
        $plan = new EpisodeOrderPlan(7, [$series], 'tmdbProduction', ['900' => [self::episode('2', 'The Train Job', 'Bushwhacked')]]);
        $preview = new OrderPreview(7, 'Firefly', $plan->shows, 'tmdbProduction', '', $plan);

        $html = self::render('partials/set-episode-order/row.php', [
            'preview'    => $preview,
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        self::assertStringContainsString('<button type="button" class="btn btn--sm so-review__btn" data-action="set-episode-order.open-series" aria-label="Review Firefly">Review <i class="fa-solid fa-arrow-right"', $html);
        self::assertStringNotContainsString('so-expand', $html);
        self::assertStringNotContainsString('so-open', $html);
        self::assertStringContainsString('data-so-label="Result"', $html);
        preg_match('~<template data-set-order-confirm>(.*?)</template>~s', $html, $confirm);
        self::assertStringContainsString('<span class="so-order-name"><bdi>The Movie Database</bdi></span> <span class="so-order-kind">(Production Seasons)</span>', $confirm[1] ?? '');
        self::assertStringContainsString('TV Shows', $confirm[1] ?? '');
    }

    /**
     * 496-PLEX-TVDB-ORDERS-STAY-SETTABLE: an order Plex marks Deprecated keeps Plex's name in Order
     * Now and in the New Order menu, with a note under Order Now that it is no longer updated, and
     * choosing it for a series that goes on puts the same note under New Order, whose tooltip says
     * what it costs.
     */
    public function testOrderNowNamesAnOrderPlexMarksDeprecatedByPlexsNameAndSaysItIsNoLongerUpdated(): void
    {
        $series = new ServerShow('900', 'plex://show/5d9c', 'Firefly', 2002, '1', 'TV Shows', 'tvdbAiring', [ShowOrder::of('tmdbAiring', 'The Movie Database (Aired)', 'aired'), ShowOrder::of('tvdbAiring', 'Deprecated - TheTVDB (Aired)')], 'tmdbAiring', null, 3);
        $preview = new OrderPreview(7, 'Firefly', [$series], null, '', null);

        $html = self::render('partials/set-episode-order/row.php', [
            'preview'    => $preview,
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        preg_match('~<td class="so-now"[^>]*>(.*?)</td>~s', $html, $now);
        self::assertSame('Deprecated - TheTVDB (Aired) Not updated', trim((string) preg_replace('~\s+~', ' ', strip_tags($now[1] ?? ''))));
        $menu = ComboHosts::all($html);
        self::assertCount(1, $menu);
        self::assertSame('Deprecated - TheTVDB (Aired)', ComboHosts::labels($menu[0])['order:tvdbAiring'] ?? null);
        self::assertStringNotContainsString('stopped offering', $html);

        $chosen = self::render('partials/set-episode-order/row.php', [
            'preview'    => new OrderPreview(7, 'Firefly', [$series], 'tvdbAiring', '', null, goesOn: true),
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);
        self::assertStringContainsString('<span class="so-now__note" data-tooltip="This series has not ended, and Plex has gotten no new data from TVDB since ', $chosen);
    }

    /**
     * Order Now in the list of several series names the order a show matched to nothing follows by
     * the name a card gives it, because Plex lists no order for such a show, and the lab's dialog
     * showed Plex's key `tmdbAiring` there.
     */
    public function testOrderNowNamesAnOrderPlexDoesNotListAsTheCardNamesIt(): void
    {
        $series = new ServerShow('900', 'tv.plex.agents.none://1', 'Some Show', 2015, '1', 'TV Shows', '', [], 'tmdbAiring', null, 47);

        $html = self::render('partials/set-episode-order/row.php', [
            'preview'    => new OrderPreview(7, 'Some Show', [$series], null, '', null),
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        preg_match('~<td class="so-now"[^>]*>(.*?)</td>~s', $html, $now);
        self::assertSame('TMDB Aired, the library\'s default', trim(html_entity_decode((string) preg_replace('~\s+~', ' ', strip_tags($now[1] ?? '')), ENT_QUOTES | ENT_HTML5)));
        self::assertStringNotContainsString('tmdbAiring<', $html);
    }

    /**
     * The reason a series cannot be set is a sentence, so it stands in its Result cell as muted text,
     * as Order Now's note does, and not in a chip, which holds a name or a count. It wraps inside the
     * cell, cut to two lines with the whole reason on hover, so a long reason never grows its row
     * past the others in the list.
     */
    public function testAReasonIsMutedTextCutToTwoLinesWithTheWholeReasonOnHover(): void
    {
        $series = new ServerShow('900', 'plex://show/5d9c', 'Firefly', 2002, '1', 'TV Shows', '', [new ShowOrder('tmdbAiring', 'The Movie Database (Aired)', 'aired')], 'tmdbAiring', null, 3);
        $reason = 'Plex holds it as the same show as Serenity (2005) in another library, which is set to another order.';
        $preview = new OrderPreview(7, 'Firefly', [$series], null, $reason, null);

        $html = self::render('partials/set-episode-order/row.php', [
            'preview'    => $preview,
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        preg_match('~<td class="so-episodes"[^>]*>(.*?)</td>~s', $html, $result);
        self::assertMatchesRegularExpression('~^\s*<span class="so-result__note" title="Plex holds it as the same show as Serenity \(2005\) in another library, which is set to another order\." data-title-value>Plex holds it as the same show as Serenity \(2005\) in another library, which is set to another order\.</span>\s*$~', $result[1] ?? '');
        self::assertStringNotContainsString('badge', $result[1] ?? '');
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/set-episode-order.css');
        self::assertMatchesRegularExpression('~\.so-result__note \{[^}]*color: var\(--text-muted\);[^}]*white-space: normal;[^}]*-webkit-line-clamp: 2;~', $css);
    }

    /**
     * The Result column holds its longest pill on one line wherever the columns show. "Plex holds
     * this series as two different shows" and "No TMDB order is counted for this series yet" are
     * the longest reasons a series cannot be set that are not cut to two lines on purpose, and their
     * small warning badges measure 238 and 235 pixels in the browser, which with the cell's 8 pixels
     * on each side need 254 pixels, so Result is given at least 16 rem. Series, Order Now, and New
     * Order share what is left in parts, and those parts leave Result its room at 960 pixels, the
     * narrowest list that shows the columns, so the table never has to squeeze Result back.
     */
    public function testTheResultColumnHoldsTheLongestPillOnOneLine(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/set-episode-order.css');
        preg_match('~\.so-series__episodes\s*\{\s*width:\s*([\d.]+)rem;~', $css, $result);
        self::assertNotEmpty($result, 'The Result column has a width of its own in rem.');
        $resultPixels = (float) ($result[1] ?? 0) * 16;
        self::assertGreaterThanOrEqual(254.0, $resultPixels);

        preg_match('~\.so-series__check\s*\{\s*width:\s*([\d.]+)rem;~', $css, $check);
        preg_match_all('~\.so-series__(?:name|now|new)\s*\{\s*width:\s*([\d.]+)%;~', $css, $parts);
        $sharedPixels = array_sum(array_map('floatval', $parts[1])) / 100 * 960;
        self::assertLessThanOrEqual(960.0, $sharedPixels + (float) ($check[1] ?? 0) * 16 + $resultPixels);
    }

    /** @param array<string, mixed> $values */
    private static function render(string $view, array $values): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, $values);
    }

    /** A file at its number now, which the new order shows as another episode. */
    private static function episode(string $id, string $now, string $then): PlannedEpisode
    {
        $number = (int) $id % 10;

        return new PlannedEpisode(
            new ServerEpisode($id, 1, $number, 'plex://' . $now, $now, '2002-09-20', ['tmdb' => [$now]]),
            new HeldEpisode($now, [$now], ['2002-09-20'], ['tmdb' => [$now]], provedIds: ['tmdb' => [$now]]),
            new ServerEpisode('', 1, $number, 'plex://' . $then, $then, '2002-12-20', ['tmdb' => [$then]]),
            [$id],
        );
    }
}

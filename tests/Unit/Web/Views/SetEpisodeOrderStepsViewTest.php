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

/**
 * The Set Episode Order in Plex dialog for several series in its two steps: step one chooses each
 * series' order, an arrow opens one series' episodes in place of the list, and step two confirms
 * only the checked series.
 */
final class SetEpisodeOrderStepsViewTest extends TestCase
{
    /**
     * Step one heads its columns Series, Order Now, New Order, and Result, and the dialog holds the
     * pane of one series' episodes and the pane of step two beside the list.
     */
    public function testTheListHasItsColumnsAndTheTwoOtherPanes(): void
    {
        $html = self::render('partials/set-episode-order/several.php', [
            'mode'     => SetEpisodeOrderController::SET,
            'targets'  => [new OrderTarget(7, 'Firefly', ['900']), new OrderTarget(8, 'Bleach', ['901'])],
            'wish'     => 'best',
            'kept'     => [],
            'checked'  => [],
            'pageSize' => 20,
            'page'     => 1,
        ]);

        preg_match('~<thead>(.*?)</thead>~s', $html, $head);
        self::assertSame(['Series', 'Order Now', 'New Order', 'Result'], array_values(array_filter(array_map(
            static fn(string $cell): string => trim(strip_tags($cell)),
            preg_split('~</th>~', $head[1] ?? '') ?: [],
        ))));
        self::assertStringContainsString('data-set-order-on="choose"', $html);
        self::assertStringContainsString('data-set-order-on="confirm" hidden', $html);
        self::assertStringContainsString('data-set-order-on="detail" data-set-order-detail hidden', $html);
        self::assertStringContainsString('data-set-order-confirm-rows', $html);
        self::assertMatchesRegularExpression('~data-action="set-episode-order\.back"[^>]*>[^<]*All Series~', $html);
    }

    /**
     * A row's arrow opens the series' episodes in place of the list, so the row carries no hidden
     * row of episodes. What step two shows of the series rides along in a template, and the name of
     * its new order breaks only before its parenthesis.
     */
    public function testARowOpensItsEpisodesByAnArrowAndCarriesWhatStepTwoShows(): void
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

        self::assertMatchesRegularExpression('~<button[^>]*class="[^"]*so-expand[^"]*"[^>]*data-action="set-episode-order\.open-series"[^>]*><i class="[^"]*fa-arrow-right~', $html);
        self::assertStringNotContainsString('so-open', $html);
        self::assertStringContainsString('data-so-label="Result"', $html);
        preg_match('~<template data-set-order-confirm>(.*?)</template>~s', $html, $confirm);
        self::assertStringContainsString('<span class="so-order-name"><bdi>The Movie Database</bdi></span> <span class="so-order-kind">(Production Seasons)</span>', $confirm[1] ?? '');
        self::assertStringContainsString('TV Shows', $confirm[1] ?? '');
    }

    /**
     * An order Plex no longer offers keeps the one name the New Order menu gives it in Order Now,
     * and a note under it says that Plex stopped offering it.
     */
    public function testOrderNowNamesAnOrderPlexStoppedOfferingAsTheMenuDoesAndSaysSo(): void
    {
        $series = new ServerShow('900', 'plex://show/5d9c', 'Firefly', 2002, '1', 'TV Shows', 'tvdbAiring', [new ShowOrder('tmdbAiring', 'The Movie Database (Aired)', 'aired'), new ShowOrder('tvdbAiring', 'TheTVDB (Aired)', stopped: true)], 'tmdbAiring', null, 3);
        $preview = new OrderPreview(7, 'Firefly', [$series], null, '', null);

        $html = self::render('partials/set-episode-order/row.php', [
            'preview'    => $preview,
            'mode'       => SetEpisodeOrderController::SET,
            'connection' => 'plex_main',
            'allowed'    => true,
        ]);

        preg_match('~<td class="so-now"[^>]*>(.*?)</td>~s', $html, $now);
        self::assertSame('TheTVDB (Aired) Plex stopped offering it', trim((string) preg_replace('~\s+~', ' ', strip_tags($now[1] ?? ''))));
        self::assertStringContainsString('<option value="order:tvdbAiring">TheTVDB (Aired)</option>', $html);
        self::assertStringNotContainsString('Deprecated', $html);
    }

    /**
     * The reason a series cannot be set stands in its Result cell cut to two lines, with the whole
     * reason on hover, so a long reason never grows its row past the others in the list.
     */
    public function testALongReasonIsCutToTwoLinesWithTheWholeReasonOnHover(): void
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
        self::assertMatchesRegularExpression('~<span class="badge[^"]*" title="Plex holds it as the same show as Serenity \(2005\) in another library, which is set to another order" data-title-value><span class="so-result__text">Plex holds it~', $result[1] ?? '');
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
            new HeldEpisode($now, [$now], ['2002-09-20'], ['tmdb' => [$now]]),
            new ServerEpisode('', 1, $number, 'plex://' . $then, $then, '2002-12-20', ['tmdb' => [$then]]),
            [$id],
        );
    }
}

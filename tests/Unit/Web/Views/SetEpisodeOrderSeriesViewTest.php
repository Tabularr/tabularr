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
            'TMDB DVD Order has every file at the same episode number, but Plex does not offer it, so it cannot be set. Set in Tabularr in the Episode Matching area of Metadata Matches still has Tabularr follow it.',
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

        self::assertStringContainsString('Plex lists only TMDB\'s aired order for this series. It adds TMDB\'s other orders when it refreshes a series.', $text);
        self::assertStringContainsString('data-tooltip="Fetches the series\' orders from TMDB and TVDB again and asks Plex to refresh the series."', $html);
        preg_match_all('~<div class="callout-body">.*?</div>|data-tooltip="[^"]*"~s', $html, $named);
        self::assertStringNotContainsString('The Movie Database', implode("\n", $named[0]));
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

        self::assertStringContainsString('Emby keeps a watched mark on the episode number, and in Absolute the files of later seasons take the numbers of season one', $html('Emby'));
        self::assertStringNotContainsString('keeps a watched mark on the episode number', $html('Jellyfin'));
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

    /** A file at its number now, which the new order shows as another episode, aired on another day, where the two names differ. */
    private static function episode(string $id, string $now, string $then): PlannedEpisode
    {
        $number = (int) $id % 10;

        return new PlannedEpisode(
            new ServerEpisode($id, 1, $number, 'plex://' . $now, $now, '2002-09-20', ['tmdb' => [$now]]),
            new HeldEpisode($now, [$now], ['2002-09-20'], ['tmdb' => [$now]]),
            new ServerEpisode('', 1, $number, 'plex://' . $then, $then, $then === $now ? '2002-09-20' : '2002-12-20', ['tmdb' => [$then]]),
            [$id],
        );
    }
}
